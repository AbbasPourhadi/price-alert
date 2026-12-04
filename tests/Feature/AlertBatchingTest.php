<?php

namespace Tests\Feature;

use App\Services\AlertMatchingService;
use Database\Seeders\GoldDemoSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AlertBatchingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql'
            || ! str_ends_with(DB::connection()->getDatabaseName(), '_test')) {
            $this->markTestSkipped('Requires a disposable PostgreSQL database ending in _test.');
        }

        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
        $this->seed(GoldDemoSeeder::class);
    }

    public function test_large_crossing_creates_one_outbox_row_per_alert_across_batches(): void
    {
        $this->insertAlerts(1001, 'up', 25_000_000);
        $this->insertAlerts(1001, 'down', 25_100_000);
        $this->insertAlerts(1, 'up', 25_200_000);

        $this->assertSame(2002, app(AlertMatchingService::class)->process(25_050_000));
        $this->assertDatabaseCount('alert_outbox', 2002);
        $this->assertDatabaseCount('alerts', 1);
        $this->assertSame(0, app(AlertMatchingService::class)->process(25_050_000));
        $this->assertDatabaseCount('alert_outbox', 2002);

    }

    public function test_failure_in_second_batch_preserves_first_commit_and_rolls_back_current_batch(): void
    {
        $this->insertAlerts(1002, 'up', 25_000_000);
        DB::statement('ALTER TABLE alert_outbox ADD CONSTRAINT reject_outbox_row CHECK (id <> 1002)');

        try {
            app(AlertMatchingService::class)->process(25_050_000);
            $this->fail('The second batch should fail during outbox insertion.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('reject_outbox_row', $exception->getMessage());
        }

        $this->assertDatabaseCount('alert_outbox', 1000);
        $this->assertDatabaseCount('alerts', 2);
        DB::statement('ALTER TABLE alert_outbox DROP CONSTRAINT reject_outbox_row');
        $this->assertSame(2, app(AlertMatchingService::class)->process(25_050_000));
        $this->assertDatabaseCount('alert_outbox', 1002);
        $this->assertDatabaseCount('alerts', 0);
    }

    public function test_rows_locked_by_another_connection_are_skipped(): void
    {
        $this->insertAlerts(3, 'up', 25_000_000);
        config(['database.connections.locker' => config('database.connections.'.DB::getDefaultConnection())]);
        $locker = DB::connection('locker');
        $locker->beginTransaction();
        $locker->table('alerts')->orderBy('id')->limit(1)->lockForUpdate()->get();

        try {
            $this->assertSame(2, app(AlertMatchingService::class)->process(25_050_000));
            $this->assertDatabaseCount('alerts', 1);
            $this->assertDatabaseCount('alert_outbox', 2);
        } finally {
            $locker->rollBack();
            DB::purge('locker');
        }

        $this->assertSame(1, app(AlertMatchingService::class)->process(25_050_000));
        $this->assertDatabaseCount('alert_outbox', 3);
    }

    private function insertAlerts(int $count, string $direction, int $target): void
    {
        DB::table('alerts')->insert(array_fill(0, $count, [
            'user_id' => 1, 'target_price' => $target, 'direction' => $direction,
            'created_at' => now(), 'updated_at' => now(),
        ]));
    }
}
