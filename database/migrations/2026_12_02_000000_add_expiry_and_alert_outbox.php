<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('alerts', function (Blueprint $table) {
            $table->timestamp('expires_at', 6)->nullable();
            $table->dropIndex(['direction', 'target_price']);
            $table->index(['direction', 'target_price', 'expires_at']);
        });

        Schema::create('alert_outbox', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('email');
            $table->decimal('target_price', 12, 2);
            $table->decimal('trigger_price', 12, 2);
            $table->timestamp('dispatched_at', 6)->nullable();
            $table->timestamp('sent_at', 6)->nullable();
            $table->timestamps(6);
            $table->index(['dispatched_at', 'id']);
            $table->index('sent_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alert_outbox');
        Schema::table('alerts', function (Blueprint $table) {
            $table->dropIndex(['direction', 'target_price', 'expires_at']);
            $table->dropColumn('expires_at');
            $table->index(['direction', 'target_price']);
        });
    }
};
