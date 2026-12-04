<?php

namespace Tests\Feature;

use App\Contracts\GoldPriceProvider;
use App\Contracts\PriceAlertMailer;
use App\Jobs\SendPriceAlertEmail;
use App\Models\Alert;
use App\Services\AlertMatchingService;
use App\Support\MockUser;
use Carbon\CarbonImmutable;
use Database\Seeders\GoldDemoSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AlertFlowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (! in_array(DB::connection()->getDriverName(), ['pgsql', 'mysql'], true)
            || ! str_ends_with(DB::connection()->getDatabaseName(), '_test')) {
            $this->markTestSkipped('Requires a disposable PostgreSQL or MySQL 8+ database ending in _test.');
        }
        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
        $this->seed(GoldDemoSeeder::class);
    }

    public function test_creation_uses_direction_rule_and_normalizes_expiry(): void
    {
        $this->mock(GoldPriceProvider::class)->shouldReceive('current')->andReturn(25_000_000);
        $this->postJson('/api/alerts', ['target_price' => 25_050_000, 'expires_at' => now()->addHour()->toIso8601String()])
            ->assertCreated()->assertJsonPath('data.direction', 'up')->assertJsonStructure(['data' => ['id', 'target_price', 'direction', 'expires_at', 'created_at']]);
        $this->postJson('/api/alerts', ['target_price' => 24_950_000])->assertCreated()->assertJsonPath('data.direction', 'down');
        $this->postJson('/api/alerts', ['target_price' => 25_000_000])->assertCreated()->assertJsonPath('data.direction', 'down');
        $this->assertDatabaseCount('alerts', 3);
        $this->assertDatabaseHas('alerts', ['user_id' => 1, 'target_price' => 25_050_000]);
    }

    public function test_expiry_keeps_its_utc_instant_and_microseconds(): void
    {
        $originalTimezone = date_default_timezone_get();
        date_default_timezone_set('Asia/Tehran');

        try {
            $start = CarbonImmutable::parse('2030-01-02T06:30:00.100000Z');
            $expiry = $start->addMicroseconds(800_000);
            $this->travelTo($start);
            $this->mock(GoldPriceProvider::class)->shouldReceive('current')->andReturn(25_000_000);
            $this->postJson('/api/alerts', [
                'target_price' => 25_100_000,
                'expires_at' => $start->format('Y-m-d\TH:i:s.uP'),
            ])->assertUnprocessable()->assertJsonValidationErrors('expires_at');

            $payload = ['target_price' => 25_100_000, 'expires_at' => '2030-01-02T10:00:00.900000+03:30'];
            $expectedExpiry = '2030-01-02T06:30:00.900000+00:00';
            $this->postJson('/api/alerts', $payload)
                ->assertCreated()->assertJsonPath('data.expires_at', $expectedExpiry);
            $this->getJson('/api/alerts')->assertOk()->assertJsonPath('data.0.expires_at', $expectedExpiry);
            $this->artisan('alerts:cleanup-expired')->assertSuccessful();

            $matcher = app(AlertMatchingService::class);
            $this->assertSame(1, $matcher->process(25_100_000));
            $this->postJson('/api/alerts', $payload)->assertCreated();

            $this->travelTo($expiry);
            $this->getJson('/api/alerts')->assertOk()->assertJsonCount(0, 'data');
            $this->assertSame(0, $matcher->process(25_100_000));
            $this->artisan('alerts:cleanup-expired')->assertSuccessful();
            $this->assertDatabaseCount('alerts', 0);
            $this->assertDatabaseCount('alert_outbox', 1);
        } finally {
            $this->travelBack();
            date_default_timezone_set($originalTimezone);
        }
    }

    public function test_whole_tomans_survive_creation_listing_and_matching_exactly(): void
    {
        foreach ([25_763_252, 9_007_199_254_740_993] as $target) {
            $this->postJson('/api/alerts', ['target_price' => (string) $target])
                ->assertCreated()->assertJsonPath('data.target_price', $target);
            $this->getJson('/api/alerts')->assertOk()->assertJsonPath('data.0.target_price', $target);

            $matcher = app(AlertMatchingService::class);
            $this->assertSame(0, $matcher->process($target - 1));
            $this->assertSame(1, $matcher->process($target));
            $row = DB::table('alert_outbox')->orderByDesc('id')->first();
            $this->assertSame($target, $row->target_price);
            $this->assertSame($target, $row->trigger_price);
        }
    }

    public function test_fractional_and_out_of_range_targets_are_rejected(): void
    {
        foreach ([0.001, 25_763_252.5, '25763252.50', '1e6', true, '9223372036854775808'] as $target) {
            $this->postJson('/api/alerts', ['target_price' => $target])
                ->assertUnprocessable()->assertJsonValidationErrors('target_price');
        }
        $this->assertDatabaseCount('alerts', 0);
    }

    public function test_invalid_targets_and_past_expiry_are_rejected(): void
    {
        foreach ([[], ['target_price' => 'no'], ['target_price' => 0], ['target_price' => -1]] as $input) {
            $this->postJson('/api/alerts', $input)->assertUnprocessable()->assertJsonValidationErrors('target_price');
        }
        $this->postJson('/api/alerts', ['target_price' => 25_000_000, 'expires_at' => now()->subSecond()->toIso8601String()])
            ->assertUnprocessable()->assertJsonValidationErrors('expires_at');
        $this->assertDatabaseCount('alerts', 0);
    }

    public function test_crossings_and_repeated_ticks_create_one_outbox_row_each(): void
    {
        Queue::fake();
        Alert::create(['user_id' => 1, 'target_price' => 25_000_000, 'direction' => 'up']);
        $matcher = app(AlertMatchingService::class);
        $this->assertSame(1, $matcher->process(25_020_000));
        $this->assertSame(0, $matcher->process(25_020_000));
        Alert::create(['user_id' => 1, 'target_price' => 24_900_000, 'direction' => 'down']);
        $this->assertSame(1, $matcher->process(24_890_000));
        $this->assertSame(0, $matcher->process(24_890_000));
        $this->assertDatabaseCount('alerts', 0);
        $this->assertDatabaseCount('alert_outbox', 2);
        $this->assertDatabaseHas('alert_outbox', ['target_price' => 25_000_000, 'trigger_price' => 25_020_000, 'email' => MockUser::EMAIL]);
        Queue::assertNothingPushed();
    }

    public function test_unreached_targets_stay_active(): void
    {
        Alert::create(['user_id' => 1, 'target_price' => 25_100_000, 'direction' => 'up']);
        Alert::create(['user_id' => 1, 'target_price' => 24_900_000, 'direction' => 'down']);
        $this->assertSame(0, app(AlertMatchingService::class)->process(25_000_000));
        $this->assertDatabaseCount('alerts', 2);
        $this->assertDatabaseCount('alert_outbox', 0);
    }

    public function test_expired_alerts_are_hidden_and_not_matched_and_cleanup_is_batched(): void
    {
        config(['alerts.batch_size' => 2]);
        $now = CarbonImmutable::now('UTC');
        $this->travelTo($now);
        foreach (range(1, 3) as $ignored) {
            Alert::create(['user_id' => 1, 'target_price' => 25_000_000, 'direction' => 'up', 'expires_at' => $now]);
        }
        $this->getJson('/api/alerts')->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame(0, app(AlertMatchingService::class)->process(25_100_000));
        $this->assertDatabaseCount('alerts', 3);
        $this->artisan('alerts:cleanup-expired')->assertSuccessful();
        $this->assertDatabaseCount('alerts', 0);
        $this->assertDatabaseCount('alert_outbox', 0);
    }

    public function test_user_can_only_list_and_delete_own_alerts_and_deleted_alert_never_fires(): void
    {
        $own = Alert::create(['user_id' => 1, 'target_price' => 25_000_000, 'direction' => 'up']);
        $foreign = Alert::create(['user_id' => 2, 'target_price' => 25_000_000, 'direction' => 'up']);
        $this->getJson('/api/alerts')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own->id);
        $this->deleteJson('/api/alerts/'.$foreign->id)->assertNotFound();
        $this->deleteJson('/api/alerts/99999')->assertNotFound();
        $this->deleteJson('/api/alerts/'.$own->id)->assertNoContent();
        app(AlertMatchingService::class)->process(25_100_000);
        $this->assertDatabaseMissing('alert_outbox', ['user_id' => 1]);
    }

    public function test_provider_failure_skips_tick_without_removing_alerts(): void
    {
        Alert::create(['user_id' => 1, 'target_price' => 25_000_000, 'direction' => 'up']);
        $this->mock(GoldPriceProvider::class)->shouldReceive('current')->andThrow(new \RuntimeException('Provider unavailable'));
        $this->artisan('alerts:watch')->assertSuccessful();
        $this->assertDatabaseCount('alerts', 1);
        $this->assertDatabaseCount('alert_outbox', 0);
    }

    public function test_two_demo_users_receive_only_their_own_alerts(): void
    {
        Queue::fake();
        $this->mock(GoldPriceProvider::class)->shouldReceive('current')->andReturn(25_000_000);
        $target = 25_100_000;
        $trigger = 25_200_000;
        $secondUser = ['X-Demo-User' => 'second'];

        $firstId = $this->postJson('/api/alerts', ['target_price' => $target])
            ->assertCreated()->json('data.id');
        $secondId = $this->postJson('/api/alerts', ['target_price' => $target], $secondUser)
            ->assertCreated()->json('data.id');
        $this->getJson('/api/alerts')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $firstId);
        $this->getJson('/api/alerts', $secondUser)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $secondId);
        $this->deleteJson('/api/alerts/'.$firstId, headers: $secondUser)->assertNotFound();

        $this->assertSame(2, app(AlertMatchingService::class)->process($trigger));
        $this->assertDatabaseCount('alerts', 0);
        $outboxIds = DB::table('alert_outbox')->pluck('id', 'user_id');
        $mailer = $this->mock(PriceAlertMailer::class);
        $mailer->shouldReceive('send')->once()
            ->with(MockUser::EMAIL, $target, $trigger, $outboxIds[1], 1);
        $mailer->shouldReceive('send')->once()
            ->with(MockUser::SECOND_EMAIL, $target, $trigger, $outboxIds[2], 2);

        $this->artisan('alerts:dispatch')->assertSuccessful();
        Queue::assertPushed(SendPriceAlertEmail::class, 2);
        foreach (Queue::pushed(SendPriceAlertEmail::class) as $job) {
            app()->call([$job, 'handle']);
        }
        $this->assertSame(2, DB::table('alert_outbox')->whereNotNull('sent_at')->count());
    }
}
