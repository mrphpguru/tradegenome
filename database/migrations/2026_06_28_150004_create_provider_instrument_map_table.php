<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Market Data Platform · P1 (Provider context). The ONE place broker tokens live — the
 * Amazon-catalogue insight: one canonical instrument, many provider "sellers". Maps
 * instruments.id ⇄ (provider, provider_token). Adapters translate here and nowhere else,
 * so Identity/Storage/Quality/Consumption never depend on any broker.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_instrument_map', function (Blueprint $table) {
            $table->id();
            $table->foreignId('instrument_id')->index();
            $table->string('provider', 32);               // smartapi | kotak | bhavcopy | vendor | ...
            $table->string('provider_token', 48);         // the broker's instrument token / scrip id
            $table->string('provider_symbol', 96)->nullable();
            $table->string('provider_segment', 24)->nullable(); // raw exch_seg as the provider expects
            $table->json('raw_meta_json')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_verified_at')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'provider_token']);
            $table->unique(['provider', 'instrument_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_instrument_map');
    }
};
