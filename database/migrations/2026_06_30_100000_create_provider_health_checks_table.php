<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Zero-Data-Loss · provider_health_checks — a timestamped log of provider health, derived from the
 * platform's own operational telemetry (sync_runs): error rate, latency, last success, and
 * rate-limit detection. The rolled-up status also lands on `providers.status` / `last_health_at`.
 * This is how the platform notices a provider is failing — the trigger for failover (Increment 4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_health_checks', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 32);
            $table->string('status', 16);              // healthy|degraded|down|rate_limited|unknown
            $table->boolean('healthy')->default(true);
            $table->decimal('error_rate', 5, 2)->nullable(); // % of recent runs that failed
            $table->unsignedInteger('avg_latency_ms')->nullable();
            $table->unsignedInteger('recent_runs')->default(0);
            $table->boolean('rate_limited')->default(false);
            $table->timestamp('last_ok_at')->nullable();
            $table->string('detail', 255)->nullable();
            $table->timestamp('checked_at');
            $table->timestamps();

            $table->index(['provider', 'checked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_health_checks');
    }
};
