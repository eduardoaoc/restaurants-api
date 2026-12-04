<?php

namespace Tests\Feature\Platform;

use App\Models\Organization;
use App\Models\Restaurant;
use App\Models\StaffShift;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\InteractsWithPlatform;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class PlatformInsightsTest extends TestCase
{
    use InteractsWithPlatform, InteractsWithTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedRolesAndPermissions();
        $this->seedPlatformRolesAndPermissions();
        $this->withHeader('Origin', 'http://localhost:5173');
    }

    private function staff(Organization $organization, Restaurant $restaurant, string $role): User
    {
        return $this->createStaff($organization, $restaurant, $role, 'sub-'.uniqid());
    }

    public function test_overview_requires_a_platform_admin(): void
    {
        [, $owner] = $this->createTenant();

        $this->getJson('/api/v1/platform/overview')->assertUnauthorized();
        $this->actingAs($owner, 'web')->getJson('/api/v1/platform/overview')->assertForbidden();
    }

    public function test_restaurant_insights_require_a_platform_admin(): void
    {
        [, $owner, $restaurant] = $this->createTenant();

        $this->actingAs($owner, 'web')->getJson("/api/v1/platform/restaurants/{$restaurant->id}/insights")->assertForbidden();
    }

    public function test_list_with_insights_counts_owner_and_staff_by_role_across_organizations(): void
    {
        $admin = $this->createPlatformAdmin();
        [$org, $owner, $restaurant] = $this->createTenant();
        [$otherOrg, , $other] = $this->createTenant();

        $waiterA = $this->staff($org, $restaurant, 'waiter');
        $this->staff($org, $restaurant, 'waiter');
        $this->staff($org, $restaurant, 'kitchen');
        $this->staff($otherOrg, $other, 'waiter');

        StaffShift::query()->create(['restaurant_id' => $restaurant->id, 'user_id' => $waiterA->id, 'started_at' => now()->subHours(3)]);
        DB::table('sessions')->insert(['id' => 's1', 'user_id' => $owner->id, 'payload' => '', 'last_activity' => now()->subMinutes(5)->timestamp]);

        $response = $this->actingAs($admin, 'web')
            ->getJson('/api/v1/platform/restaurants?include=insights&per_page=50')
            ->assertOk();

        $rows = collect($response->json('data.restaurants'))->keyBy('id');
        $this->assertCount(2, $rows);

        $insights = $rows[$restaurant->id]['insights'];
        $this->assertSame($owner->email, $insights['owner']['email']);
        $this->assertNotNull($insights['owner']['last_seen_at']);
        $this->assertEquals(['waiter' => 2, 'kitchen' => 1], $insights['staff']['by_role']);
        $this->assertSame(3, $insights['staff']['total']);
        $this->assertSame(1, $insights['on_shift_now']);
        $this->assertEqualsWithDelta(3.0, $insights['shift_hours_30d'], 0.1);

        // The other organization's people never leak into this restaurant's numbers.
        $this->assertSame(1, $rows[$other->id]['insights']['staff']['total']);
        $this->assertNull($rows[$other->id]['insights']['owner']['last_seen_at']);
        $this->assertNotSame($insights['owner']['email'], $rows[$other->id]['insights']['owner']['email']);
    }

    public function test_list_without_include_keeps_the_original_shape(): void
    {
        $admin = $this->createPlatformAdmin();
        $this->createTenant();

        $row = $this->actingAs($admin, 'web')->getJson('/api/v1/platform/restaurants')->assertOk()->json('data.restaurants.0');

        $this->assertArrayNotHasKey('insights', $row);
        $this->assertArrayHasKey('organization', $row);
    }

    public function test_unknown_include_is_rejected(): void
    {
        $admin = $this->createPlatformAdmin();

        $this->actingAs($admin, 'web')->getJson('/api/v1/platform/restaurants?include=secrets')->assertUnprocessable();
    }

    public function test_overview_summarises_the_platform_and_flags_attention(): void
    {
        $admin = $this->createPlatformAdmin();
        [$org, , $restaurant] = $this->createTenant();
        $this->staff($org, $restaurant, 'manager');

        $data = $this->actingAs($admin, 'web')->getJson('/api/v1/platform/overview')->assertOk()->json('data');

        $this->assertSame(1, $data['restaurants']['total']);
        $this->assertSame(1, $data['organizations']['total']);
        $this->assertSame(1, $data['staff']['total']);
        $this->assertSame(['manager' => 1], $data['staff']['by_role']);
        $this->assertCount(14, $data['orders']['series_14d']);
        // A brand-new restaurant with no tables and no activity needs attention.
        $reasons = $data['attention'][0]['reasons'];
        $this->assertContains('no_tables', $reasons);
        $this->assertContains('dormant', $reasons);
    }

    public function test_restaurant_detail_lists_the_roster_with_roles(): void
    {
        $admin = $this->createPlatformAdmin();
        [$org, $owner, $restaurant] = $this->createTenant();
        $waiter = $this->staff($org, $restaurant, 'waiter');
        StaffShift::query()->create(['restaurant_id' => $restaurant->id, 'user_id' => $waiter->id, 'started_at' => now()->subHour()]);

        $data = $this->actingAs($admin, 'web')
            ->getJson("/api/v1/platform/restaurants/{$restaurant->id}/insights")
            ->assertOk()
            ->json('data');

        $people = collect($data['people'])->keyBy('id');
        $this->assertSame(['owner'], $people[$owner->id]['roles']);
        $this->assertSame(['waiter'], $people[$waiter->id]['roles']);
        $this->assertNotNull($people[$waiter->id]['on_shift_since']);
        $this->assertSame(User::STATUS_ACTIVE, $people[$waiter->id]['status']);
        $this->assertCount(14, $data['orders_series_14d']);
    }

    public function test_restaurant_detail_returns_404_for_an_unknown_restaurant(): void
    {
        $admin = $this->createPlatformAdmin();

        $this->actingAs($admin, 'web')->getJson('/api/v1/platform/restaurants/999999/insights')->assertNotFound();
    }

    public function test_shift_hours_only_count_the_part_inside_the_30_day_window(): void
    {
        $admin = $this->createPlatformAdmin();
        [$org, , $restaurant] = $this->createTenant();
        $waiter = $this->staff($org, $restaurant, 'waiter');
        // Opened 40 days ago and never closed: only its last 30 days (720 h) belong to the window.
        StaffShift::query()->create(['restaurant_id' => $restaurant->id, 'user_id' => $waiter->id, 'started_at' => now()->subDays(40)]);

        $response = $this->actingAs($admin, 'web')->getJson('/api/v1/platform/restaurants?include=insights')->assertOk();
        $this->assertEqualsWithDelta(720.0, $response->json('data.restaurants.0.insights.shift_hours_30d'), 0.5);

        $detail = $this->actingAs($admin, 'web')->getJson("/api/v1/platform/restaurants/{$restaurant->id}/insights")->assertOk();
        $this->assertEqualsWithDelta(720.0, collect($detail->json('data.people'))->firstWhere('id', $waiter->id)['shift_hours_30d'], 0.5);
    }
}
