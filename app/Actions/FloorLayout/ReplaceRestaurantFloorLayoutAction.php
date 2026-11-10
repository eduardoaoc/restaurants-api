<?php

namespace App\Actions\FloorLayout;

use App\Events\Realtime\FloorPlanUpdated;
use App\Exceptions\FloorLayoutRevisionConflictException;
use App\Models\AuditLog;
use App\Models\Restaurant;
use App\Models\RestaurantFloorLayout;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Replaces a restaurant's whole 3D floor layout with an already-validated
 * document, atomically (single upsert + one audit row in one transaction),
 * guarded by optimistic concurrency.
 *
 * Revision contract: a restaurant with no stored layout is at revision 0; the first save creates revision 1;
 * every save that actually changes the document increments it. The caller states the revision it based its
 * edit on (`expectedRevision`); the check runs under a row lock, in the same transaction as the write, so a
 * stale save can never overwrite anything (it throws FloorLayoutRevisionConflictException and writes nothing).
 * Two concurrent first saves race on the unique restaurant_id: the loser is reported as a conflict as well.
 *
 * A save whose document equals the stored one is a no-op: no write, no revision bump, no audit row, no event.
 * `floor_plan.updated` is dispatched only for real changes (after commit, like every realtime event).
 */
class ReplaceRestaurantFloorLayoutAction
{
    public function __construct(private readonly AuditLogger $auditLogger) {}

    /**
     * @param  array{version: int, floor: array<string, mixed>, tables: array<int, array<string, mixed>>}  $document
     *
     * @throws FloorLayoutRevisionConflictException
     */
    public function execute(Restaurant $restaurant, array $document, User $actor, int $expectedRevision): RestaurantFloorLayout
    {
        try {
            return DB::transaction(fn () => $this->replace($restaurant, $document, $actor, $expectedRevision));
        } catch (UniqueConstraintViolationException) {
            // Another request created the first layout between our read and our insert.
            throw new FloorLayoutRevisionConflictException($this->currentRevision($restaurant));
        }
    }

    /**
     * @param  array<string, mixed>  $document
     */
    private function replace(Restaurant $restaurant, array $document, User $actor, int $expectedRevision): RestaurantFloorLayout
    {
        $layout = RestaurantFloorLayout::query()
            ->where('restaurant_id', $restaurant->id)
            ->lockForUpdate()
            ->first();

        $currentRevision = $layout ? (int) $layout->revision : 0;

        $canonical = array_filter([
            'floor' => $document['floor'],
            'entrance' => $document['entrance'] ?? null,
            'tables' => array_values($document['tables']),
        ], static fn ($value) => $value !== null);

        // Identical content: nothing can be overwritten, so it is harmless even for a stale revision.
        if ($layout && $layout->schema_version === $document['version'] && $layout->layout == $canonical) {
            return $layout;
        }

        if ($expectedRevision !== $currentRevision) {
            throw new FloorLayoutRevisionConflictException($currentRevision);
        }

        $layout ??= new RestaurantFloorLayout(['restaurant_id' => $restaurant->id]);
        $layout->schema_version = $document['version'];
        $layout->layout = $canonical;
        $layout->revision = $currentRevision + 1;
        $layout->save();

        $this->auditLogger->log(
            organizationId: $restaurant->organization_id,
            restaurantId: $restaurant->id,
            actorType: AuditLog::ACTOR_USER,
            actor: $actor,
            event: AuditLog::EVENT_FLOOR_LAYOUT_REPLACED,
            resourceType: AuditLog::RESOURCE_RESTAURANT,
            resourceId: $restaurant->id,
            metadata: ['tables_count' => count($document['tables']), 'revision' => $layout->revision],
        );

        // Same envelope/event the 2D bulk update uses. The 3D document's tables are UUIDs, not backend ids, so only
        // the count is meaningful; clients treat the event as "refetch" and compare revisions.
        FloorPlanUpdated::dispatch($restaurant->id, count($document['tables']), []);

        return $layout;
    }

    private function currentRevision(Restaurant $restaurant): int
    {
        return (int) (RestaurantFloorLayout::query()->where('restaurant_id', $restaurant->id)->value('revision') ?? 0);
    }
}
