<?php

namespace Tests\Feature\SetupWizard;

use App\Actions\SetupWizard\ApplySetupWizardAction;
use App\Models\AuditLog;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Real overlap between independent PHP processes (each its own PostgreSQL connection): a double click, a retry and a
 * reconnect must never create a second set of zones, tables or layout entries.
 */
class SetupWizardConcurrencyTest extends TestCase
{
    use DatabaseTruncation, InteractsWithTenants;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRolesAndPermissions();
        $this->beforeApplicationDestroyed(fn () => $this->truncateTablesForAllConnections());
    }

    /** @return array<string, mixed> */
    private function plan(): array
    {
        $tables = [];
        foreach ([[-6, -2], [-2, -2], [2, -2], [6, -2]] as [$x, $z]) {
            $tables[] = ['space' => 'interior', 'seats' => 4, 'shape' => 'square', 'rotation' => 0, 'position' => ['x' => $x, 'z' => $z]];
        }
        $tables[] = ['space' => 'terrace', 'seats' => 2, 'shape' => 'round', 'rotation' => 0, 'position' => null];

        return [
            'mode' => 'initial', 'expected_layout_revision' => 0,
            'floor' => ['width' => 20, 'depth' => 16, 'gridStep' => 0.25],
            'spaces' => [['key' => 'interior', 'name' => 'Interior'], ['key' => 'terrace', 'name' => 'Terraza']],
            'tables' => $tables,
        ];
    }

    private function worker(int $restaurantId, int $userId): array
    {
        $process = proc_open([PHP_BINARY, base_path('tests/Support/setup-wizard-apply-worker.php'), (string) $restaurantId, (string) $userId, json_encode($this->plan())], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
        $this->assertIsResource($process);

        return [$process, $pipes];
    }

    private function assertWorkerWaiting(): void
    {
        $deadline = microtime(true) + 10;
        do {
            DB::select('SELECT pg_stat_clear_snapshot()');
            $waiting = DB::table('pg_stat_activity')->where('datname', DB::connection()->getDatabaseName())->where('wait_event_type', 'Lock')->count();
            if ($waiting > 0) {
                break;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        $this->assertGreaterThan(0, $waiting, 'Independent worker must actually wait on PostgreSQL');
    }

    private function workerResult(array $worker): array
    {
        [$process, $pipes] = $worker;
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $err);

        return json_decode($out, true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_two_simultaneous_applies_create_one_set_of_zones_tables_and_layout(): void
    {
        [, $owner, $restaurant] = $this->createTenant();

        DB::beginTransaction();
        try {
            $mine = app(ApplySetupWizardAction::class)->execute($restaurant, $owner, $this->plan());
            $other = $this->worker($restaurant->id, $owner->id);
            $this->assertWorkerWaiting();
        } finally {
            DB::commit();
        }

        $this->assertFalse($mine['replayed']);
        // The second request waited for the first to commit, then found the applied plan: a replay, not a second creation.
        $this->assertSame(['replayed' => true, 'status' => 'applied'], $this->workerResult($other));
        $this->assertSame(5, $restaurant->tables()->count());
        $this->assertSame(2, $restaurant->zones()->count());
        $this->assertSame(1, $restaurant->floors()->count());
        $this->assertSame(range(1, 5), $restaurant->tables()->orderBy('number')->pluck('number')->map(fn ($n) => (int) $n)->all());
        $this->assertCount(4, $restaurant->floorLayout()->firstOrFail()->layout['tables']);
        $this->assertSame(1, (int) $restaurant->floorLayout()->value('revision'));
        $this->assertSame(1, AuditLog::query()->where('event', AuditLog::EVENT_SETUP_WIZARD_APPLIED)->count());
    }
}
