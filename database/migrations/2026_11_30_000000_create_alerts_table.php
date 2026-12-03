<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('alerts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->decimal('target_price', 12, 2);
            $table->string('direction', 4); // up | down
            $table->timestamps();

            $table->index(['direction', 'target_price']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alerts');
    }
};
