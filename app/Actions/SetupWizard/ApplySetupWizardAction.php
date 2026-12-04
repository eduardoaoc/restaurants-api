<?php

namespace App\Actions\SetupWizard;

use App\Actions\FloorLayout\ReplaceRestaurantFloorLayoutAction;
use App\Exceptions\FloorLayoutRevisionConflictException;
use App\Exceptions\SetupWizard\SetupWizardException;
use App\Http\Requests\Api\V1\FloorLayout\ReplaceRestaurantFloorLayoutRequest;
use App\Models\AuditLog;
use App\Models\Floor;
use App\Models\Restaurant;
use App\Models\RestaurantFloorLayout;
use App\Models\RestaurantSetupWizard;
use App\Models\Table;
use App\Models\User;
use App\Models\Zone;
use App\Support\Audit\AuditLogger;
use App\Support\Restaurants\RestaurantOperationalLock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Applies the owner's confirmed plan: the zones, the REAL operational tables (with their QR token) and the 3D layout
 * entries that link to them, in ONE transaction (all or nothing).
 *
 * - Idempotent: the wizard row is locked; replaying the same plan (double click, retry, reconnect) returns the stored
 *   result and creates nothing; a different plan after it was applied is refused.
 * - Never destructive: `initial` needs an empty restaurant; `add` only ever adds (zones reused by name, tables appended,
 *   the stored layout kept and extended under its revision check). Nothing is deleted or replaced.
 * - Table numbers are the smallest free positive integers (like the editor's suggestion), never MAX+1, and they match
 *   in the table row and its layout entry. No session is opened, no table is marked occupied.
 */
class ApplySetupWizardAction
{
    public function __construct(
        private readonly ReplaceRestaurantFloorLayoutAction $replaceLayout,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * @param  array<string, mixed>  $plan  a validated ApplySetupWizardRequest
     * @return array{wizard: RestaurantSetupWizard, replayed: bool}
     */
    public function execute(Restaurant $restaurant, User $actor, array $plan): array
    {
        $hash = $this->planHash($plan);

        try {
            return DB::transaction(fn () => $this->apply($restaurant, $actor, $plan, $hash));
        } catch (UniqueConstraintViolationException) {
            // The first request created the wizard row between our read and insert: this one is the replay (or loser).
            return DB::transaction(fn () => $this->apply($restaurant, $actor, $plan, $hash));
        }
    }

    /** @param array<string, mixed> $plan */
    private function planHash(array $plan): string
    {
        $normalized = [
            'mode' => $plan['mode'],
            'spaces' => collect($plan['spaces'])->map(fn ($s) => ['key' => $s['key'], 'name' => $s['name']])->sortBy('key')->values()->all(),
            'tables' => collect($plan['tables'])->map(fn ($t) => [
                'space' => $t['space'], 'seats' => (int) $t['seats'], 'shape' => $t['shape'],
                'rotation' => (float) $t['rotation'],
                'position' => isset($t['position']) ? ['x' => (float) $t['position']['x'], 'z' => (float) $t['position']['z']] : null,
            ])->all(),
        ];

        return hash('sha256', json_encode($normalized, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array{wizard: RestaurantSetupWizard, replayed: bool}
     */
    private function apply(Restaurant $restaurant, User $actor, array $plan, string $hash): array
    {
        RestaurantOperationalLock::shared($restaurant->id);

        // Claim the wizard row FIRST. `ON CONFLICT DO NOTHING` waits for a concurrent, still-uncommitted insert of the same
        // restaurant, so two simultaneous first applies serialize here: the second one resumes after the first committed
        // and sees an applied row (a replay), instead of building a plan of its own and failing late. A failed apply rolls
        // the claim back with everything else.
        RestaurantSetupWizard::query()->insertOrIgnore([
            'restaurant_id' => $restaurant->id,
            'status' => RestaurantSetupWizard::STATUS_DRAFT,
            'step' => 'preview',
            'revision' => 0,
            'answers' => json_encode(RestaurantSetupWizard::emptyAnswers(), JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $wizard = RestaurantSetupWizard::query()->where('restaurant_id', $restaurant->id)->lockForUpdate()->firstOrFail();

        if ($wizard->status !== RestaurantSetupWizard::STATUS_DRAFT) {
            if ($wizard->applied_plan_hash === $hash) {
                return ['wizard' => $wizard, 'replayed' => true];
            }
            throw SetupWizardException::alreadyApplied();
        }

        $layout = RestaurantFloorLayout::query()->where('restaurant_id', $restaurant->id)->lockForUpdate()->first();
        $layoutTables = $layout ? array_values((array) ($layout->layout['tables'] ?? [])) : [];

        if ($plan['mode'] === 'initial') {
            $existing = ['zones' => $restaurant->zones()->count(), 'tables' => $restaurant->tables()->count(), 'layout_tables' => count($layoutTables)];
            if ($existing['zones'] + $existing['tables'] + $existing['layout_tables'] > 0) {
                throw SetupWizardException::existingConfiguration($existing);
            }
        }

        $placed = array_values(array_filter($plan['tables'], fn ($t) => isset($t['position'])));
        if (count($layoutTables) + count($placed) > ReplaceRestaurantFloorLayoutRequest::MAX_TABLES) {
            throw SetupWizardException::layoutDoesNotFit();
        }

        $floor = $restaurant->floors()->orderBy('sort_order')->orderBy('id')->first()
            ?? Floor::query()->create(['restaurant_id' => $restaurant->id, 'name' => 'Salón', 'sort_order' => 0, 'is_active' => true]);

        $zonesByKey = [];
        $zoneResult = [];
        foreach (array_values($plan['spaces']) as $order => $space) {
            $zone = $restaurant->zones()->whereRaw('lower(name) = ?', [mb_strtolower($space['name'])])->first()
                ?? Zone::query()->create(['restaurant_id' => $restaurant->id, 'floor_id' => $floor->id, 'name' => $space['name'], 'sort_order' => $order, 'is_active' => true]);
            $zonesByKey[$space['key']] = $zone;
            $zoneResult[] = ['key' => $space['key'], 'id' => $zone->id, 'name' => $zone->name];
        }

        $used = $restaurant->tables()->whereNotNull('number')->pluck('number')->map(fn ($n) => (int) $n)->all();
        foreach ($layoutTables as $t) {
            $used[] = (int) $t['number'];
        }
        $used = array_flip($used);
        $next = 1;

        $tableResult = [];
        $newLayoutTables = [];
        foreach ($plan['tables'] as $planned) {
            while (isset($used[$next])) {
                $next++;
            }
            $number = $next;
            $used[$number] = true;

            $table = $restaurant->tables()->create([
                'name' => 'Mesa '.$number,
                'number' => $number,
                'capacity' => (int) $planned['seats'],
                'zone_id' => $zonesByKey[$planned['space']]->id,
                'public_token' => Table::generateUniquePublicToken(),
                'status' => 'active',
            ]);

            $layoutId = null;
            if (isset($planned['position'])) {
                $layoutId = (string) Str::uuid();
                $newLayoutTables[] = [
                    'id' => $layoutId,
                    'backendTableId' => $table->id,
                    'number' => $number,
                    'shape' => $planned['shape'],
                    'seats' => (int) $planned['seats'],
                    'position' => ['x' => (float) $planned['position']['x'], 'z' => (float) $planned['position']['z']],
                    'rotation' => (float) $planned['rotation'],
                ];
            }
            $tableResult[] = ['id' => $table->id, 'number' => $number, 'space' => $planned['space'], 'seats' => (int) $planned['seats'], 'layout_table_id' => $layoutId];
        }

        $layoutRevision = $layout ? (int) $layout->revision : 0;
        if ($newLayoutTables !== []) {
            $floorSpec = $layout ? (array) $layout->layout['floor'] : $plan['floor'];
            $document = [
                'version' => RestaurantFloorLayout::SCHEMA_VERSION,
                'floor' => $floorSpec,
                'entrance' => $layout ? ($layout->layout['entrance'] ?? null) : null,
                'tables' => [...$layoutTables, ...$newLayoutTables],
            ];
            try {
                $saved = $this->replaceLayout->execute($restaurant, $document, $actor, (int) $plan['expected_layout_revision']);
            } catch (FloorLayoutRevisionConflictException $conflict) {
                throw SetupWizardException::layoutRevisionConflict($conflict->currentRevision);
            }
            $layoutRevision = (int) $saved->revision;
        }

        $wizard->status = RestaurantSetupWizard::STATUS_APPLIED;
        $wizard->step = 'team';
        $wizard->revision = (int) $wizard->revision + 1;
        $wizard->applied_plan_hash = $hash;
        $wizard->applied_result = ['zones' => $zoneResult, 'tables' => $tableResult, 'layout_revision' => $layoutRevision, 'mode' => $plan['mode']];
        $wizard->applied_at = now();
        $wizard->updated_by_user_id = $actor->id;
        $wizard->save();

        $this->auditLogger->log(
            organizationId: $restaurant->organization_id,
            restaurantId: $restaurant->id,
            actorType: AuditLog::ACTOR_USER,
            actor: $actor,
            event: AuditLog::EVENT_SETUP_WIZARD_APPLIED,
            resourceType: AuditLog::RESOURCE_RESTAURANT,
            resourceId: $restaurant->id,
            metadata: ['mode' => $plan['mode'], 'zones' => count($zoneResult), 'tables' => count($tableResult), 'layout_tables' => count($newLayoutTables), 'layout_revision' => $layoutRevision],
        );

        return ['wizard' => $wizard, 'replayed' => false];
    }
}
