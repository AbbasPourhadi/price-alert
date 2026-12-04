<?php

namespace Tests\Feature;

use App\Contracts\PriceAlertMailer;
use App\Jobs\SendPriceAlertEmail;
use App\Services\AlertService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AlertOutboxTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array(DB::connection()->getDriverName(), ['pgsql', 'mysql'], true)
            || ! str_ends_with(DB::connection()->getDatabaseName(), '_test')) {
            $this->markTestSkipped('Requires a disposable PostgreSQL or MySQL 8+ database ending in _test.');
        }
        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
    }

    public function test_relay_dispatches_each_pending_row_once_in_batches(): void
    {
        config(['alerts.batch_size' => 2]);
        Queue::fake();
        $ids = [$this->outbox(), $this->outbox(), $this->outbox()];
        $this->outbox(['sent_at' => now()]);
        $dispatched = $this->outbox(['dispatched_at' => now()]);
        $this->artisan('alerts:dispatch')->assertSuccessful();
        $this->artisan('alerts:dispatch')->assertSuccessful();
        Queue::assertPushed(SendPriceAlertEmail::class, 3);
        foreach ($ids as $id) {
            Queue::assertPushed(SendPriceAlertEmail::class, fn ($job) => $job->outboxId === $id && $job->connection === 'redis' && $job->queue === 'alerts');
            $this->assertNotNull(DB::table('alert_outbox')->where('id', $id)->value('dispatched_at'));
        }
        Queue::assertNotPushed(SendPriceAlertEmail::class, fn ($job) => $job->outboxId === $dispatched);
    }

    public function test_partial_push_failure_leaves_the_batch_pending_for_retry(): void
    {
        config(['alerts.batch_size' => 2]);
        $first = $this->outbox();
        $second = $this->outbox();
        $service = app(AlertService::class);
        Bus::shouldReceive('dispatch')
            ->with(\Mockery::on(fn (SendPriceAlertEmail $job) => $job->outboxId === $first))
            ->once()->ordered()->andReturn('first job');
        Bus::shouldReceive('dispatch')
            ->with(\Mockery::on(fn (SendPriceAlertEmail $job) => $job->outboxId === $second))
            ->once()->ordered()->andThrow(new \RuntimeException('Queue unavailable'));
        Bus::shouldReceive('dispatch')
            ->with(\Mockery::on(fn (SendPriceAlertEmail $job) => $job->outboxId === $first))
            ->once()->ordered()->andReturn('first job retried');
        Bus::shouldReceive('dispatch')
            ->with(\Mockery::on(fn (SendPriceAlertEmail $job) => $job->outboxId === $second))
            ->once()->ordered()->andReturn('second job');

        try {
            $service->dispatchPending();
            $this->fail('The relay must report the failed push.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Queue unavailable', $exception->getMessage());
        }

        $this->assertDatabaseHas('alert_outbox', ['id' => $first, 'dispatched_at' => null]);
        $this->assertDatabaseHas('alert_outbox', ['id' => $second, 'dispatched_at' => null]);
        $this->assertSame(2, $service->dispatchPending());
        $this->assertNotNull(DB::table('alert_outbox')->where('id', $first)->value('dispatched_at'));
        $this->assertNotNull(DB::table('alert_outbox')->where('id', $second)->value('dispatched_at'));
    }

    public function test_duplicate_dispatches_send_once_and_preserve_the_sent_time(): void
    {
        $this->freezeSecond();
        Queue::fake();
        $id = $this->outbox(['dispatched_at' => now()]);
        $this->mock(PriceAlertMailer::class)->shouldReceive('send')->once()
            ->with('ali@example.com', 25_000_000, 25_020_000, $id, 1);

        SendPriceAlertEmail::dispatch($id);
        SendPriceAlertEmail::dispatch($id);
        Queue::assertPushed(SendPriceAlertEmail::class, 2);
        [$first, $duplicate] = Queue::pushed(SendPriceAlertEmail::class)->all();

        app()->call([$first, 'handle']);
        $sentAt = DB::table('alert_outbox')->where('id', $id)->value('sent_at');
        $this->assertNotNull($sentAt);

        $this->travel(1)->minute();
        app()->call([$duplicate, 'handle']);
        $this->assertSame($sentAt, DB::table('alert_outbox')->where('id', $id)->value('sent_at'));
    }

    public function test_mailer_logs_the_notification(): void
    {
        $id = $this->outbox(['dispatched_at' => now()]);
        Log::shouldReceive('info')->once()->with('Price alert email simulated', [
            'outbox_id' => $id,
            'user_id' => 1,
            'email' => 'ali@example.com',
            'target_price' => 25_000_000,
            'trigger_price' => 25_020_000,
        ]);

        SendPriceAlertEmail::dispatchSync($id);
    }

    public function test_concurrent_job_exits_without_releasing_while_mailer_runs_outside_a_transaction(): void
    {
        $id = $this->outbox(['dispatched_at' => now()]);
        $other = (new SendPriceAlertEmail($id))->withFakeQueueInteractions();
        $this->mock(PriceAlertMailer::class)->shouldReceive('send')->once()
            ->andReturnUsing(function () use ($other) {
                $this->assertSame(0, DB::transactionLevel());
                app()->call([$other, 'handle']);
                $other->assertNotReleased();
                $this->assertDatabaseHas('alert_outbox', ['id' => $other->outboxId, 'sent_at' => null]);
            });

        SendPriceAlertEmail::dispatchSync($id);
        $this->assertNotNull(DB::table('alert_outbox')->where('id', $id)->value('sent_at'));
    }

    public function test_send_lock_does_not_block_another_outbox_row_for_the_same_user(): void
    {
        $first = $this->outbox(['dispatched_at' => now()]);
        $second = $this->outbox(['dispatched_at' => now()]);
        $lock = Cache::lock("price-alert:send:{$first}", 60);
        $this->assertTrue($lock->get());
        $this->mock(PriceAlertMailer::class)->shouldReceive('send')->once()
            ->with('ali@example.com', 25_000_000, 25_020_000, $second, 1);

        try {
            SendPriceAlertEmail::dispatchSync($second);
            $this->assertDatabaseHas('alert_outbox', ['id' => $first, 'sent_at' => null]);
            $this->assertNotNull(DB::table('alert_outbox')->where('id', $second)->value('sent_at'));
        } finally {
            $lock->release();
        }
    }

    public function test_abandoned_send_lock_expires_before_redelivery(): void
    {
        $this->freezeSecond();
        $id = $this->outbox(['dispatched_at' => now()]);
        $this->assertTrue(Cache::lock("price-alert:send:{$id}", 60)->get());
        $this->mock(PriceAlertMailer::class)->shouldReceive('send')->once();

        $blocked = (new SendPriceAlertEmail($id))->withFakeQueueInteractions();
        app()->call([$blocked, 'handle']);
        $blocked->assertNotReleased();
        $this->assertDatabaseHas('alert_outbox', ['id' => $id, 'sent_at' => null]);

        $this->travel(90)->seconds();
        SendPriceAlertEmail::dispatchSync($id);
        $this->assertNotNull(DB::table('alert_outbox')->where('id', $id)->value('sent_at'));
    }

    public function test_missing_outbox_row_is_ignored(): void
    {
        $this->mock(PriceAlertMailer::class)->shouldNotReceive('send');
        SendPriceAlertEmail::dispatchSync(99999);
        $this->assertDatabaseCount('alert_outbox', 0);
    }

    public function test_mailer_failure_leaves_the_row_available_for_retry(): void
    {
        $id = $this->outbox(['dispatched_at' => now()]);
        $mailer = $this->mock(PriceAlertMailer::class);
        $mailer->shouldReceive('send')->once()
            ->with('ali@example.com', 25_000_000, 25_020_000, $id, 1)
            ->andThrow(new \RuntimeException('Mailer failed'));
        $mailer->shouldReceive('send')->once()
            ->with('ali@example.com', 25_000_000, 25_020_000, $id, 1);

        try {
            SendPriceAlertEmail::dispatchSync($id);
            $this->fail('The worker must see the failure.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Mailer failed', $exception->getMessage());
        }

        $this->assertDatabaseHas('alert_outbox', ['id' => $id, 'sent_at' => null]);
        SendPriceAlertEmail::dispatchSync($id);
        $this->assertNotNull(DB::table('alert_outbox')->where('id', $id)->value('sent_at'));
    }

    public function test_cleanup_only_deletes_old_sent_rows_in_batches(): void
    {
        $this->freezeSecond();
        config(['alerts.batch_size' => 2]);
        foreach (range(1, 3) as $ignored) {
            $this->outbox(['sent_at' => now()->subDays(8)]);
        }
        $keep = [
            $this->outbox(['sent_at' => now()->subDays(7)]),
            $this->outbox(['sent_at' => now()->subDays(6)]),
            $this->outbox(['created_at' => now()->subDays(9)]),
            $this->outbox(['dispatched_at' => now()->subDays(9)]),
        ];

        $this->artisan('alerts:cleanup-outbox')->assertSuccessful();
        $this->assertSame($keep, DB::table('alert_outbox')->orderBy('id')->pluck('id')->all());
    }

    public function test_horizon_dashboard_is_only_available_locally(): void
    {
        $this->app['env'] = 'local';
        $this->get('/horizon')->assertOk();
        $this->app['env'] = 'production';
        $this->get('/horizon')->assertForbidden();
    }

    private function outbox(array $attributes = []): int
    {
        return DB::table('alert_outbox')->insertGetId(array_merge([
            'user_id' => 1, 'email' => 'ali@example.com', 'target_price' => 25_000_000,
            'trigger_price' => 25_020_000, 'created_at' => now(), 'updated_at' => now(),
        ], $attributes));
    }
}
