<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PRICES = [
        'alerts' => ['target_price'],
        'alert_outbox' => ['target_price', 'trigger_price'],
    ];

    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('LOCK TABLE alerts, alert_outbox IN ACCESS EXCLUSIVE MODE');
        }

        // Check every column before altering either table. Never round existing prices.
        foreach (self::PRICES as $table => $columns) {
            foreach ($columns as $column) {
                if (DB::table($table)->whereRaw("$column <> ROUND($column, 0)")->exists()) {
                    throw new RuntimeException("Resolve fractional prices in $table.$column before migrating to whole Tomans.");
                }
            }
        }

        foreach (self::PRICES as $table => $columns) {
            Schema::table($table, function (Blueprint $blueprint) use ($columns) {
                foreach ($columns as $column) {
                    $blueprint->bigInteger($column)->change();
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::PRICES as $table => $columns) {
            Schema::table($table, function (Blueprint $blueprint) use ($columns) {
                foreach ($columns as $column) {
                    $blueprint->decimal($column, 12, 2)->change();
                }
            });
        }
    }
};
