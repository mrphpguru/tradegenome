<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Durable record of what actually happened to each provider request.
 *
 * The router already produced this record; it only ever reached the log, where a fallback is
 * indistinguishable from noise and cannot be counted. Persisting it is what turns "SmartAPI was
 * rate-limited at 09:14" from a line someone might notice into a number the Provider Master shows.
 *
 * Deliberately thin: one row per routing attempt, no aggregation, no rollups. Health is DERIVED on
 * read from recent rows, so there is no second state to keep in step with reality.
 *
 * This is observed runtime behaviour, kept separate from the DECLARED limits in
 * config/provider_limits.php — conflating the two is how a provider's stated capacity silently
 * becomes whatever it last did.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_health_events', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 32);
            $table->string('capability', 32);
            $table->string('outcome', 24);              // RoutingOutcome value
            $table->unsignedBigInteger('instrument_id')->nullable();
            $table->string('detail', 255)->nullable();
            $table->timestamp('occurred_at');

            // The dominant read is "this provider's recent outcomes", so lead with it.
            $table->index(['provider', 'occurred_at'], 'phe_provider_time_idx');
            $table->index('occurred_at', 'phe_time_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_health_events');
    }
};
