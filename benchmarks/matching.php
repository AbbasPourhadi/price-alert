<?php

// php benchmarks/matching.php | Run alone against a migrated pricealert_benchmark DB.
// Each scenario reloads the fixture. Keep the scheduler and queue workers stopped.
use App\Services\AlertMatchingService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (DB::getDriverName() !== 'pgsql' || DB::scalar('SELECT current_database()') !== 'pricealert_benchmark') {
    throw new RuntimeException('Use the dedicated pricealert_benchmark PostgreSQL database.');
}

$seed = file_get_contents(__DIR__.'/seed.sql');
$matcher = app(AlertMatchingService::class);
DB::disableQueryLog();

printf("Batch size: %d\n", config('alerts.batch_size'));
echo "Price (Toman) | Matches | Time (ms) | Alerts/s | PHP peak (MiB) | Within 15s\n";

// The fixture has five active alerts per Toman on either side of 25 million.
foreach ([25_000_000 => 0, 25_000_200 => 1000, 24_998_000 => 10000,
          25_020_000 => 100000, 24_900_000 => 500000] as $price => $expected) {
    DB::unprepared($seed);

    memory_reset_peak_usage();
    $start = hrtime(true);
    $matched = $matcher->process($price);
    $seconds = (hrtime(true) - $start) / 1e9;
    $peak = memory_get_peak_usage(true) / 1048576;

    // Each (user_id, target_price) pair in the fixture is unique.
    $outbox = DB::selectOne('SELECT count(*) AS total,
        count(DISTINCT (user_id, target_price)) FILTER (WHERE trigger_price = ?) AS unique_matches
        FROM alert_outbox', [$price]);

    if ($matched !== $expected || $outbox->total !== $expected || $outbox->unique_matches !== $expected
        || DB::table('alerts')->count() !== 2_000_000 - $expected || $matcher->process($price) !== 0) {
        throw new RuntimeException("Incorrect match, outbox or repeat count at $price Tomans.");
    }

    printf("%13d | %7d | %9.2f | %8.0f | %14.1f | %s\n",
        $price, $matched, $seconds * 1000, $matched / $seconds, $peak, $seconds < 15 ? 'yes' : 'no');
}
