<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MSC-0 Workstream 1 — persisted daily completeness rollup for the forward option-chain
 * capture (Gate 0). One row per (trade_date, underlying), idempotently upserted by the
 * `capture:completeness` job. Live health stays derive-on-read via CaptureHealth; this
 * table exists only for the trend / continuity-soak evidence. Global market data — no user_id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('capture_completeness_daily', function (Blueprint $table) {
            $table->id();
            $table->date('trade_date');
            $table->string('underlying', 32);
            $table->string('session', 8);
            $table->unsignedSmallInteger('expected_slots');
            $table->unsignedSmallInteger('actual_slots');
            $table->decimal('score', 6, 4);
            $table->unsignedSmallInteger('status_ok')->default(0);
            $table->unsignedSmallInteger('status_partial')->default(0);
            $table->unsignedSmallInteger('status_failed')->default(0);
            $table->unsignedInteger('leg_count_min')->nullable();
            $table->boolean('baseline_present')->default(false);
            $table->boolean('healthy')->default(false);
            $table->timestamps();

            $table->unique(['trade_date', 'underlying']);
            $table->index(['underlying', 'trade_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('capture_completeness_daily');
    }
};
