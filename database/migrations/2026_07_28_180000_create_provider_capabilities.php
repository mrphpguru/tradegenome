<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Control Center gap #1 (docs/api-work/MARKET_DATA_CONTROL_CENTER.md §11) — which provider can
 * serve which fact, at which venue.
 *
 * Provider capability is DATA, not code. Today "Kotak has no historical candles" and "SmartAPI's
 * historical key is a different entitlement from its market key" live in people's heads, in
 * scattered `if ($provider === 'smartapi')` branches, and in commit messages. That is why the
 * control centre could otherwise offer an operator a configuration that cannot possibly work —
 * priority list "1 Kotak" for bars would look valid and silently collect nothing.
 *
 * With this table the UI derives its choices: a provider that cannot serve a fact type is simply
 * not offered for it. `notes` carries the operational reason, which is what an operator actually
 * needs when a provider is unavailable ("no historical endpoint", "403 from this host").
 *
 * `venue_code` uses '*' for venue-agnostic capability rather than NULL, so the unique key works
 * without a nullable column in it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_capabilities', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 24);                  // smartapi | kotak | fyers | bhavcopy
            $table->string('venue_code', 16)->default('*');  // NSE | BSE | MCX | '*' = any
            $table->string('fact_type', 24);                 // bars | quotes | depth | open_interest | settlement
            $table->boolean('is_supported')->default(true);
            $table->unsignedInteger('max_history_days')->nullable();  // null = live-only or unbounded
            $table->string('notes', 255)->nullable();         // the operational reason, for the UI
            $table->boolean('is_verified')->default(false);   // confirmed against a live call
            $table->timestamps();

            $table->unique(['provider', 'venue_code', 'fact_type'], 'provider_capabilities_uq');
            $table->index(['fact_type', 'is_supported'], 'provider_capabilities_fact_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_capabilities');
    }
};
