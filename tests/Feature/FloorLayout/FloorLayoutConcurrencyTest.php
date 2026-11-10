<?php

namespace Tests\Feature\FloorLayout;

use App\Events\Realtime\FloorPlanUpdated;
use App\Models\AuditLog;
use App\Models\Restaurant;
use App\Models\RestaurantFloorLayout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Optimistic concurrency + realtime broadcast of the 3D floor layout (Phase 3.1H-D).
 */
class FloorLayoutConcurrencyTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedRolesAndPermissions();
        $this->withHeader('Origin', 'http://localhost:5173');
    }

    private function as(\App\Models\User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'web');
    }

    /** @return array<string, mixed> */
    private function document(int $expectedRevision, int $tableNumber = 1, array $extra = []): array
    {
        return array_replace_recursive([
            'expected_revision' => $expectedRevision,
            'version' => 1,
            'floor' => ['width' => 20, 'depth' => 16, 'gridStep' => 0.25],
            'tables' => [
                ['id' => '11111111-1111-4111-8111-111111111111', 'number' => $tableNumber, 'shape' => 'round', 'seats' => 2, 'position' => ['x' => 1, 'z' => 1], 'rotation' => 0],
            ],
        ], $extra);
    }

    private function url(Restaurant $restaurant): string
    {
        return "/api/v1/restaurants/{$restaurant->id}/floor-layout";
    }

    public function test_initial_save_creates_revision_one_and_get_exposes_it(): void
    {
        [, $owner, $restaurant] = $this->createTenant();

        $this->as($owner)->getJson($this->url($restaurant))->assertJsonPath('data.floor_layout', null);
        $this->as($owner)->putJson($this->url($restaurant), $this->document(0))
            ->assertOk()->assertJsonPath('data.floor_layout.revision', 1);
        $this->as($owner)->getJson($this->url($restaurant))->assertJsonPath('data.floor_layout.revision', 1);
    }

    public function test_each_changing_save_increments_the_revision(): void
    {
        [, $owner, $restaurant] = $this->createTenant();
        $this->as($owner)->putJson($this->url($restaurant), $this->document(0))->assertOk();
        $this->as($owner)->putJson($this->url($restaurant), $this->document(1, 2))
            ->assertOk()->assertJsonPath('data.floor_layout.revision', 2);
        $this->as($owner)->putJson($this->url($restaurant), $this->document(2, 3))
            ->assertOk()->assertJsonPath('data.floor_layout.revision', 3);
    }

    public function test_stale_revision_returns_409_and_writes_nothing(): void
    {
        [, $owner, $restaurant] = $this->createTenant();
        $this->as($owner)->putJson($this->url($restaurant), $this->document(0, 1))->assertOk();
        $this->as($owner)->putJson($this->url($restaurant), $this->document(1, 2))->assertOk(); // now revision 2
        $audits = AuditLog::query()->count();
        Event::fake([FloorPlanUpdated::class]);

        $this->as($owner)->putJson($this->url($restaurant), $this->document(1, 9))
            ->assertStatus(409)
            ->assertJsonPath('code', 'floor_layout_revision_conflict')
            ->assertJsonPath('data.current_revision', 2);

        $this->as($owner)->getJson($this->url($restaurant))
            ->assertJsonPath('data.floor_layout.revision', 2)
            ->assertJsonPath('data.floor_layout.tables.0.number', 2);
        $this->assertSame($audits, AuditLog::query()->count(), 'a rejected save is not audited');
        Event::assertNotDispatched(FloorPlanUpdated::class);
    }

    public function test_two_editors_from_the_same_revision_only_the_first_wins(): void
    {
        [, $owner, $restaurant] = $this->createTenant();
        $this->as($owner)->putJson($this->url($restaurant), $this->document(0, 1))->assertOk();

        // Editor B saved on top of revision 1 while editor A was still working from it.
        $layout = RestaurantFloorLayout::query()->where('restaurant_id', $restaurant->id)->firstOrFail();
        $layout->forceFill(['revision' => 2, 'layout' => ['floor' => $layout->layout['floor'], 'tables' => [
            ['id' => '22222222-2222-4222-8222-222222222222', 'number' => 7, 'shape' => 'square', 'seats' => 4, 'position' => ['x' => 0, 'z' => 0], 'rotation' => 0],
        ]]])->save();

        $this->as($owner)->putJson($this->url($restaurant), $this->document(1, 3))
            ->assertStatus(409)->assertJsonPath('data.current_revision', 2);

        $this->as($owner)->getJson($this->url($restaurant))
            ->assertJsonPath('data.floor_layout.revision', 2)
            ->assertJsonPath('data.floor_layout.tables.0.number', 7);
    }

    public function test_first_save_must_expect_revision_zero(): void
    {
        [, $owner, $restaurant] = $this->createTenant();

        $this->as($owner)->putJson($this->url($restaurant), $this->document(1))
            ->assertStatus(409)->assertJsonPath('data.current_revision', 0);
        $this->assertDatabaseCount('restaurant_floor_layouts', 0);
    }

    public function test_missing_or_invalid_expected_revision_is_a_validation_error(): void
    {
        [, $owner, $restaurant] = $this->createTenant();

        $doc = $this->document(0);
        unset($doc['expected_revision']);
        $this->as($owner)->putJson($this->url($restaurant), $doc)->assertUnprocessable()->assertJsonValidationErrors(['expected_revision']);
        $this->as($owner)->putJson($this->url($restaurant), $this->document(-1))->assertUnprocessable()->assertJsonValidationErrors(['expected_revision']);
        $this->as($owner)->putJson($this->url($restaurant), $this->document(0, 1, ['expected_revision' => 'x']))->assertUnprocessable();
        $this->assertDatabaseCount('restaurant_floor_layouts', 0);
    }

    public function test_identical_save_is_a_no_op_without_revision_bump_audit_or_event(): void
    {
        [, $owner, $restaurant] = $this->createTenant();
        $this->as($owner)->putJson($this->url($restaurant), $this->document(0))->assertOk();
        $audits = AuditLog::query()->count();
        Event::fake([FloorPlanUpdated::class]);

        $this->as($owner)->putJson($this->url($restaurant), $this->document(1))
            ->assertOk()->assertJsonPath('data.floor_layout.revision', 1);
        // Same content, stale revision: nothing can be overwritten, so it is not a conflict either.
        $this->as($owner)->putJson($this->url($restaurant), $this->document(0))
            ->assertOk()->assertJsonPath('data.floor_layout.revision', 1);

        $this->assertSame($audits, AuditLog::query()->count());
        Event::assertNotDispatched(FloorPlanUpdated::class);
    }

    public function test_a_real_change_dispatches_floor_plan_updated_once_for_that_restaurant(): void
    {
        [, $owner, $restaurant] = $this->createTenant();
        Event::fake([FloorPlanUpdated::class]);

        $this->as($owner)->putJson($this->url($restaurant), $this->document(0))->assertOk();

        Event::assertDispatchedTimes(FloorPlanUpdated::class, 1);
        Event::assertDispatched(FloorPlanUpdated::class, fn (FloorPlanUpdated $e) => $e->restaurantId === $restaurant->id
            && $e->broadcastAs() === 'floor_plan.updated'
            && $e->broadcastOn()[0]->name === "private-restaurant.{$restaurant->id}");
    }

    public function test_validation_failure_dispatches_nothing_and_does_not_bump_the_revision(): void
    {
        [, $owner, $restaurant] = $this->createTenant();
        $this->as($owner)->putJson($this->url($restaurant), $this->document(0))->assertOk();
        Event::fake([FloorPlanUpdated::class]);

        $this->as($owner)->putJson($this->url($restaurant), $this->document(1, 5, ['floor' => ['width' => 1]]))->assertUnprocessable();

        Event::assertNotDispatched(FloorPlanUpdated::class);
        $this->assertSame(1, (int) RestaurantFloorLayout::query()->where('restaurant_id', $restaurant->id)->value('revision'));
    }

    public function test_legacy_layout_without_a_revision_starts_at_one(): void
    {
        [, $owner, $restaurant] = $this->createTenant();
        // A row written before the revision column existed: the column default applies.
        \Illuminate\Support\Facades\DB::table('restaurant_floor_layouts')->insert([
            'restaurant_id' => $restaurant->id,
            'schema_version' => 1,
            'layout' => json_encode(['floor' => ['width' => 20, 'depth' => 16, 'gridStep' => 0.25], 'tables' => []]),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->as($owner)->getJson($this->url($restaurant))->assertJsonPath('data.floor_layout.revision', 1);
        $this->as($owner)->putJson($this->url($restaurant), $this->document(0, 4))->assertStatus(409)->assertJsonPath('data.current_revision', 1);
        $this->as($owner)->putJson($this->url($restaurant), $this->document(1, 4))->assertOk()->assertJsonPath('data.floor_layout.revision', 2);
    }

    public function test_a_read_only_role_is_refused_before_the_revision_is_looked_at(): void
    {
        [$organization, , $restaurant] = $this->createTenant();
        $waiter = $this->createStaff($organization, $restaurant, 'waiter', 'W-1');
        Event::fake([FloorPlanUpdated::class]);

        // Nothing exists yet, so revision 0 would be perfectly valid for an allowed role.
        $this->as($waiter)->putJson($this->url($restaurant), $this->document(0))->assertForbidden();

        $this->assertDatabaseCount('restaurant_floor_layouts', 0);
        Event::assertNotDispatched(FloorPlanUpdated::class);
    }

    public function test_revisions_and_events_are_tenant_scoped(): void
    {
        [, $owner, $restaurant] = $this->createTenant();
        [, $otherOwner, $otherRestaurant] = $this->createTenant();
        $this->as($owner)->putJson($this->url($restaurant), $this->document(0))->assertOk();
        Event::fake([FloorPlanUpdated::class]);

        // A foreign owner never learns the revision of another organization's layout, stale or not.
        $this->as($otherOwner)->putJson($this->url($restaurant), $this->document(0, 8))->assertNotFound()
            ->assertJsonMissingPath('data.current_revision');
        // The other restaurant's revision counter is independent of the first one's.
        $this->as($otherOwner)->putJson($this->url($otherRestaurant), $this->document(0, 8))
            ->assertOk()->assertJsonPath('data.floor_layout.revision', 1);

        Event::assertDispatchedTimes(FloorPlanUpdated::class, 1);
        Event::assertDispatched(FloorPlanUpdated::class, fn (FloorPlanUpdated $e) => $e->restaurantId === $otherRestaurant->id);
    }
}
