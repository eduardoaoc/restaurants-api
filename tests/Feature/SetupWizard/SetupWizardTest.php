<?php

namespace Tests\Feature\SetupWizard;

use App\Models\AuditLog;
use App\Models\Restaurant;
use App\Models\RestaurantFloorLayout;
use App\Models\RestaurantSetupWizard;
use App\Models\Table;
use App\Models\TableSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class SetupWizardTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedRolesAndPermissions();
        $this->withHeader('Origin', 'http://localhost:5173');
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'web');
    }

    private function url(Restaurant $restaurant, string $suffix = ''): string
    {
        return "/api/v1/restaurants/{$restaurant->id}/setup-wizard{$suffix}";
    }

    /** A saved 3D layout at a given revision (`revision` is not mass-assignable on purpose). */
    private function storedLayout(Restaurant $restaurant, int $revision, array $document): void
    {
        $layout = new RestaurantFloorLayout(['restaurant_id' => $restaurant->id, 'schema_version' => 1, 'layout' => $document]);
        $layout->revision = $revision;
        $layout->save();
    }

    /** The example of the brief: 5x4 + 2x8 inside, 3x2 on the terrace = 10 tables, 42 seats. */
    private function plan(array $overrides = []): array
    {
        $tables = [];
        $x = -8;
        foreach ([[5, 4], [2, 8]] as [$count, $seats]) {
            for ($i = 0; $i < $count; $i++) {
                $tables[] = ['space' => 'interior', 'seats' => $seats, 'shape' => $seats <= 4 ? 'square' : 'rectangular', 'rotation' => 0, 'position' => ['x' => $x, 'z' => -4 + 4 * ($i % 3)]];
                $x += 1.75;
            }
        }
        for ($i = 0; $i < 3; $i++) {
            $tables[] = ['space' => 'terrace', 'seats' => 2, 'shape' => 'round', 'rotation' => 0, 'position' => null];
        }

        return array_replace([
            'mode' => 'initial',
            'expected_layout_revision' => 0,
            'floor' => ['width' => 20, 'depth' => 16, 'gridStep' => 0.25],
            'spaces' => [['key' => 'interior', 'name' => 'Interior'], ['key' => 'terrace', 'name' => 'Terraza']],
            'tables' => $tables,
        ], $overrides);
    }

    private function draft(int $revision = 0, array $overrides = []): array
    {
        return array_replace_recursive([
            'expected_revision' => $revision,
            'step' => 'tables',
            'answers' => [
                'spaces' => ['interior' => ['enabled' => true, 'name' => 'Interior'], 'terrace' => ['enabled' => true, 'name' => 'Terraza']],
                'groups' => [['space' => 'interior', 'count' => 5, 'seats' => 4], ['space' => 'terrace', 'count' => 3, 'seats' => 2]],
                'staff' => [],
            ],
        ], $overrides);
    }

    public function test_show_returns_an_empty_virtual_draft_without_creating_anything(): void
    {
        [, $owner, $restaurant] = $this->createTenant();

        $this->as($owner)->getJson($this->url($restaurant))
            ->assertOk()
            ->assertJsonPath('data.wizard.status', 'draft')
            ->assertJsonPath('data.wizard.step', 'welcome')
            ->assertJsonPath('data.wizard.revision', 0)
            ->assertJsonPath('data.existing.tables', 0);

        $this->assertSame(0, RestaurantSetupWizard::query()->count());
    }

    public function test_draft_save_creates_nothing_operational_and_resumes(): void
    {
        [, $owner, $restaurant] = $this->createTenant();

        $this->as($owner)->putJson($this->url($restaurant), $this->draft())->assertOk()->assertJsonPath('data.wizard.revision', 1);

        $this->assertSame(0, Table::query()->count());
        $this->assertSame(0, $restaurant->zones()->count());
        $this->assertNull($restaurant->floorLayout()->first());

        $this->as($owner)->getJson($this->url($restaurant))
            ->assertJsonPath('data.wizard.step', 'tables')
            ->assertJsonPath('data.wizard.answers.groups.0.count', 5);
    }

    public function test_a_stale_draft_revision_is_a_conflict_and_writes_nothing(): void
    {
        [, $owner, $restaurant] = $this->createTenant();
        $this->as($owner)->putJson($this->url($restaurant), $this->draft())->assertOk();

        $this->as($owner)->putJson($this->url($restaurant), $this->draft(0, ['step' => 'preview']))
            ->assertStatus(409)->assertJsonPath('error.code', 'SETUP_WIZARD_REVISION_CONFLICT')->assertJsonPath('error.current_revision', 1);

        $this->assertSame('tables', RestaurantSetupWizard::query()->first()->step);
    }

    public function test_draft_validation_rejects_bad_numbers_and_disabled_spaces(): void
    {
        [, $owner, $restaurant] = $this->createTenant();

        $this->as($owner)->putJson($this->url($restaurant), $this->draft(0, ['answers' => ['groups' => [['space' => 'interior', 'count' => 0, 'seats' => 4]]]]))
            ->assertStatus(422)->assertJsonValidationErrors(['answers.groups.0.count']);
        $this->as($owner)->putJson($this->url($restaurant), $this->draft(0, ['answers' => ['groups' => [['space' => 'interior', 'count' => 2, 'seats' => 21]]]]))
            ->assertStatus(422)->assertJsonValidationErrors(['answers.groups.0.seats']);
        $this->as($owner)->putJson($this->url($restaurant), $this->draft(0, ['answers' => ['spaces' => ['terrace' => ['enabled' => false]]]]))
            ->assertStatus(422)->assertJsonValidationErrors(['answers.groups.1.space']);
    }

    public function test_apply_creates_zones_real_tables_with_qr_tokens_and_linked_layout(): void
    {
        [, $owner, $restaurant] = $this->createTenant();

        $response = $this->as($owner)->postJson($this->url($restaurant, '/apply'), $this->plan())->assertCreated()->assertJsonPath('data.replayed', false);

        $this->assertSame(2, $restaurant->zones()->count());
        $this->assertSame(10, $restaurant->tables()->count());
        $this->assertSame(42, (int) $restaurant->tables()->sum('capacity'));
        $this->assertSame(10, $restaurant->tables()->whereNotNull('public_token')->distinct('public_token')->count('public_token'));
        $this->assertSame(range(1, 10), $restaurant->tables()->orderBy('number')->pluck('number')->all());
        $this->assertSame(0, TableSession::query()->count());
        $this->assertSame(7, $restaurant->tables()->whereHas('zone', fn ($q) => $q->where('name', 'Interior'))->count());

        $layout = $restaurant->floorLayout()->first();
        $this->assertSame(1, (int) $layout->revision);
        $this->assertCount(7, $layout->layout['tables']);
        foreach ($layout->layout['tables'] as $entry) {
            $table = Table::query()->findOrFail($entry['backendTableId']);
            $this->assertSame($restaurant->id, $table->restaurant_id);
            $this->assertSame($entry['number'], (int) $table->number);
            $this->assertSame($entry['seats'], (int) $table->capacity);
        }
        $response->assertJsonPath('data.wizard.status', 'applied')->assertJsonPath('data.existing.layout_tables', 7);
        $this->assertSame(1, AuditLog::query()->where('event', AuditLog::EVENT_SETUP_WIZARD_APPLIED)->count());
    }

    public function test_replaying_the_same_plan_creates_nothing_and_returns_the_stored_result(): void
    {
        [, $owner, $restaurant] = $this->createTenant();
        $first = $this->as($owner)->postJson($this->url($restaurant, '/apply'), $this->plan())->assertCreated();

        $replay = $this->as($owner)->postJson($this->url($restaurant, '/apply'), $this->plan())->assertOk()->assertJsonPath('data.replayed', true);

        $this->assertSame(10, $restaurant->tables()->count());
        $this->assertSame(2, $restaurant->zones()->count());
        $this->assertSame(1, (int) $restaurant->floorLayout()->first()->revision);
        $this->assertSame($first->json('data.wizard.applied_result'), $replay->json('data.wizard.applied_result'));
        $this->assertSame(1, AuditLog::query()->where('event', AuditLog::EVENT_SETUP_WIZARD_APPLIED)->count());
    }

    public function test_a_different_plan_after_apply_is_refused_and_changes_nothing(): void
    {
        [, $owner, $restaurant] = $this->createTenant();
        $this->as($owner)->postJson($this->url($restaurant, '/apply'), $this->plan())->assertCreated();

        $other = $this->plan();
        $other['tables'][0]['seats'] = 6;
        $this->as($owner)->postJson($this->url($restaurant, '/apply'), $other)->assertStatus(409)->assertJsonPath('error.code', 'SETUP_WIZARD_ALREADY_APPLIED');

        $this->assertSame(10, $restaurant->tables()->count());
    }

    public function test_initial_mode_never_touches_a_restaurant_that_already_has_a_setup(): void
    {
        [, $owner, $restaurant] = $this->createTenant();
        $existing = $this->createTable($restaurant, 'Mesa 1', 1);

        $this->as($owner)->postJson($this->url($restaurant, '/apply'), $this->plan())
            ->assertStatus(409)->assertJsonPath('error.code', 'SETUP_EXISTING_CONFIGURATION')->assertJsonPath('error.existing.tables', 1);

        $this->assertSame(1, $restaurant->tables()->count());
        $this->assertNotNull(Table::query()->find($existing->id));
        $this->assertSame(0, $restaurant->zones()->count());
    }

    public function test_add_mode_preserves_existing_tables_layout_and_numbers(): void
    {
        [, $owner, $restaurant] = $this->createTenant();
        $a = $this->createTable($restaurant, 'Mesa 1', 1);
        $b = $this->createTable($restaurant, 'Mesa 3', 3);
        $this->storedLayout($restaurant, 4, [
            'floor' => ['width' => 20, 'depth' => 16, 'gridStep' => 0.25],
            'tables' => [['id' => (string) Str::uuid(), 'backendTableId' => $a->id, 'number' => 1, 'shape' => 'square', 'seats' => 4, 'position' => ['x' => 0, 'z' => 0], 'rotation' => 0]],
        ]);

        $plan = $this->plan(['mode' => 'add', 'expected_layout_revision' => 4, 'tables' => [
            ['space' => 'interior', 'seats' => 4, 'shape' => 'square', 'rotation' => 0, 'position' => ['x' => 5, 'z' => 5]],
            ['space' => 'interior', 'seats' => 2, 'shape' => 'round', 'rotation' => 0, 'position' => ['x' => -5, 'z' => 5]],
        ], 'spaces' => [['key' => 'interior', 'name' => 'Interior']]]);

        $this->as($owner)->postJson($this->url($restaurant, '/apply'), $plan)->assertCreated();

        $this->assertSame([1, 2, 3, 4], $restaurant->tables()->orderBy('number')->pluck('number')->map(fn ($n) => (int) $n)->all());
        $layout = $restaurant->floorLayout()->first();
        $this->assertSame(5, (int) $layout->revision);
        $this->assertCount(3, $layout->layout['tables']);
        $this->assertSame($a->id, $layout->layout['tables'][0]['backendTableId']);
        $this->assertNotNull(Table::query()->find($b->id));
    }

    public function test_layout_revision_conflict_rolls_everything_back(): void
    {
        [, $owner, $restaurant] = $this->createTenant();
        $this->storedLayout($restaurant, 2, ['floor' => ['width' => 20, 'depth' => 16, 'gridStep' => 0.25], 'tables' => []]);

        $this->as($owner)->postJson($this->url($restaurant, '/apply'), $this->plan(['mode' => 'add', 'expected_layout_revision' => 1]))
            ->assertStatus(409)->assertJsonPath('error.code', 'SETUP_LAYOUT_REVISION_CONFLICT');

        $this->assertSame(0, $restaurant->tables()->count());
        $this->assertSame(0, $restaurant->zones()->count());
        $this->assertSame(0, RestaurantSetupWizard::query()->count());
    }

    public function test_plan_validation_blocks_overlap_of_rules_not_silently_dropping_tables(): void
    {
        [, $owner, $restaurant] = $this->createTenant();

        $outside = $this->plan();
        $outside['tables'][0]['position'] = ['x' => 40, 'z' => 0];
        $this->as($owner)->postJson($this->url($restaurant, '/apply'), $outside)->assertStatus(422)->assertJsonValidationErrors(['tables.0.position']);

        $terraceWithPosition = $this->plan();
        $terraceWithPosition['tables'][7]['position'] = ['x' => 0, 'z' => 0];
        $this->as($owner)->postJson($this->url($restaurant, '/apply'), $terraceWithPosition)->assertStatus(422)->assertJsonValidationErrors(['tables.7.position']);

        $dupNames = $this->plan(['spaces' => [['key' => 'interior', 'name' => 'Sala'], ['key' => 'terrace', 'name' => 'sala']]]);
        $this->as($owner)->postJson($this->url($restaurant, '/apply'), $dupNames)->assertStatus(422)->assertJsonValidationErrors(['spaces']);

        $this->assertSame(0, $restaurant->tables()->count());
    }

    public function test_restaurant_without_a_terrace_creates_only_the_interior(): void
    {
        [, $owner, $restaurant] = $this->createTenant();
        $plan = $this->plan(['spaces' => [['key' => 'interior', 'name' => 'Interior']]]);
        $plan['tables'] = array_values(array_filter($plan['tables'], fn ($t) => $t['space'] === 'interior'));

        $this->as($owner)->postJson($this->url($restaurant, '/apply'), $plan)->assertCreated();

        $this->assertSame(1, $restaurant->zones()->count());
        $this->assertSame(7, $restaurant->tables()->count());
    }

    public function test_complete_requires_an_applied_plan_or_existing_tables_and_is_idempotent(): void
    {
        [, $owner, $restaurant] = $this->createTenant();

        $this->as($owner)->postJson($this->url($restaurant, '/complete'))->assertStatus(409)->assertJsonPath('error.code', 'SETUP_NOT_READY_TO_COMPLETE');

        $this->as($owner)->postJson($this->url($restaurant, '/apply'), $this->plan())->assertCreated();
        $this->as($owner)->postJson($this->url($restaurant, '/complete'))->assertOk()->assertJsonPath('data.wizard.status', 'completed');
        $this->as($owner)->postJson($this->url($restaurant, '/complete'))->assertOk()->assertJsonPath('data.wizard.status', 'completed');

        $this->assertSame(1, AuditLog::query()->where('event', AuditLog::EVENT_SETUP_WIZARD_COMPLETED)->count());
        $this->assertNull($restaurant->openDailyOperation()->first());
    }

    public function test_complete_with_existing_tables_lets_the_owner_continue_with_them(): void
    {
        [, $owner, $restaurant] = $this->createTenant();
        $this->createTable($restaurant, 'Mesa 1', 1);

        $this->as($owner)->postJson($this->url($restaurant, '/complete'))->assertOk()->assertJsonPath('data.wizard.status', 'completed');
        $this->assertSame(1, $restaurant->tables()->count());
    }

    public function test_after_apply_only_the_step_and_staff_can_change(): void
    {
        [, $owner, $restaurant] = $this->createTenant();
        $this->as($owner)->putJson($this->url($restaurant), $this->draft())->assertOk();
        $this->as($owner)->postJson($this->url($restaurant, '/apply'), $this->plan())->assertCreated();
        $revision = RestaurantSetupWizard::query()->first()->revision;

        $changed = $this->draft($revision);
        $changed['answers']['groups'][0]['count'] = 9;
        $this->as($owner)->putJson($this->url($restaurant), $changed)->assertStatus(409)->assertJsonPath('error.code', 'SETUP_WIZARD_ALREADY_APPLIED');

        $staffOnly = $this->draft($revision, ['step' => 'team', 'answers' => ['staff' => [['key' => 'manager', 'role' => 'manager', 'name' => 'Ana', 'email' => 'ana@example.com', 'invitation_id' => null]]]]);
        $this->as($owner)->putJson($this->url($restaurant), $staffOnly)->assertOk();
    }

    /** @return array<int, array{string, string}> */
    private function endpoints(): array
    {
        return [['getJson', ''], ['putJson', ''], ['postJson', '/apply'], ['postJson', '/complete']];
    }

    private function payloadFor(string $method, string $suffix): array
    {
        return $suffix === '/apply' ? $this->plan() : ($method === 'putJson' ? $this->draft() : []);
    }

    public function test_users_without_floor_plan_permission_are_forbidden(): void
    {
        [$organization, , $restaurant] = $this->createTenant();
        $waiter = $this->createStaff($organization, $restaurant, 'waiter', 'W-1');

        foreach ($this->endpoints() as [$method, $suffix]) {
            $this->as($waiter)->{$method}($this->url($restaurant, $suffix), $this->payloadFor($method, $suffix))->assertForbidden();
        }

        $this->assertSame(0, $restaurant->tables()->count());
        $this->assertSame(0, RestaurantSetupWizard::query()->count());
    }

    public function test_another_organizations_owner_gets_404_everywhere(): void
    {
        [, , $restaurant] = $this->createTenant();
        [, $strangerOwner] = $this->createTenant();

        foreach ($this->endpoints() as [$method, $suffix]) {
            $this->as($strangerOwner)->{$method}($this->url($restaurant, $suffix), $this->payloadFor($method, $suffix))->assertNotFound();
        }

        $this->assertSame(0, $restaurant->tables()->count());
    }

    public function test_staff_scoped_to_another_restaurant_of_the_same_organization_gets_404(): void
    {
        [$organization, , $restaurant] = $this->createTenant();
        $other = Restaurant::factory()->create(['organization_id' => $organization->id]);
        $manager = $this->createStaff($organization, $other, 'manager', 'M-1');

        $this->as($manager)->getJson($this->url($restaurant))->assertNotFound();
        $this->as($manager)->postJson($this->url($restaurant, '/apply'), $this->plan())->assertNotFound();
        $this->assertSame(0, $restaurant->tables()->count());
    }

    public function test_requires_authentication(): void
    {
        [, , $restaurant] = $this->createTenant();

        $this->getJson($this->url($restaurant))->assertUnauthorized();
    }
}
