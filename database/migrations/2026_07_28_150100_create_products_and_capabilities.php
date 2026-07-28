<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Slice 01, step 1b — the genuinely NEW pieces of the frozen domain model:
 * Product (contract specification), the capability model, and instrument→asset roles.
 *
 * PRODUCT is the level most models omit and the level exchanges actually publish at. CME publishes
 * specs for `ES` and lists `ESZ6`; NSE publishes NIFTY option specs and lists ~1,900 strikes. Tick
 * size, contract size, settlement method, exercise style and expiry rule are identical across a
 * family and change per family — so without Product they get copied onto ~1,900 instrument rows and
 * drift. Classified as Reference Data, not Core Domain: no engine reasons ABOUT a product, it reads
 * specs THROUGH an instrument (final sign-off D4).
 *
 * CAPABILITY exists because `kind` alone does not scale. A `kind` switch is a closed set — adding
 * `bond` touches every switch in the platform. A capability check is open — adding `has_coupon`
 * touches only the consumers that care. Both are kept: `kind` carries MEANING (it selects the
 * pricing model — Black-76 for options on futures vs Black-Scholes with a forward for index
 * options), capability carries ACCESS. Engines branch on capability, never on kind (CAP-1).
 *
 * Capability is DECLARED, never discovered. A consumer that infers "no depth" from an empty query
 * cannot distinguish "this instrument never has depth" from "we don't collect it" from "the feed is
 * down" — three situations needing three different responses. Declared capability answers the first;
 * collection policy answers the second; fact presence answers the third.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Product — the contract specification, one row per contract family.
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('exchange_id');                 // ≈ Venue
            $table->unsignedBigInteger('underlying_id')->nullable();   // ≈ Asset; NULL only for spreads
            $table->unsignedBigInteger('exchange_segment_id');         // ≈ SessionSchedule
            $table->string('code', 48);                                // NIFTY_FUT · CRUDEOIL_FUT · ES
            $table->string('name', 160);
            $table->string('kind', 16);          // cash|future|option|perpetual|spread|index|rate|fund
            $table->string('quote_currency', 8)->default('INR');
            $table->decimal('tick_size', 18, 8)->nullable();
            $table->decimal('contract_size', 18, 8)->nullable();       // lot size / multiplier
            $table->string('settlement', 16)->nullable();              // cash | physical
            $table->string('exercise_style', 16)->nullable();          // european | american
            $table->string('expiry_rule', 48)->nullable();             // monthly_last_thursday | none
            $table->unsignedBigInteger('settles_against_product_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->json('metadata_json')->nullable();
            $table->timestamps();

            $table->unique(['exchange_id', 'code'], 'products_venue_code_uq');
            $table->index('kind', 'products_kind_idx');
            $table->index('underlying_id', 'products_underlying_idx');
        });

        // Declared capability, at the family level.
        Schema::create('product_capabilities', function (Blueprint $table) {
            $table->unsignedBigInteger('product_id');
            $table->string('capability', 32);
            $table->primary(['product_id', 'capability']);
        });

        // Resolved capability, per instrument — regenerated from kind + product + venue.
        // Indexed on capability ALONE so "every instrument with depth" is a direct scan for screeners.
        Schema::create('instrument_capabilities', function (Blueprint $table) {
            $table->unsignedBigInteger('instrument_id');
            $table->string('capability', 32);
            $table->primary(['instrument_id', 'capability']);
            $table->index('capability', 'instrument_capabilities_cap_idx');
        });

        // Instrument → Asset, WITH A ROLE, and plural: a single underlying_id cannot express
        // EUR/USD (base EUR, quote USD) or BTC/USDT. Futures/options carry `base` only.
        Schema::create('instrument_assets', function (Blueprint $table) {
            $table->unsignedBigInteger('instrument_id');
            $table->unsignedBigInteger('underlying_id');               // ≈ Asset
            $table->string('role', 8);                                 // base | quote | leg
            $table->unsignedTinyInteger('ordinal')->default(0);
            $table->primary(['instrument_id', 'role', 'ordinal'], 'instrument_assets_pk');
            $table->index('underlying_id', 'instrument_assets_asset_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('instrument_assets');
        Schema::dropIfExists('instrument_capabilities');
        Schema::dropIfExists('product_capabilities');
        Schema::dropIfExists('products');
    }
};
