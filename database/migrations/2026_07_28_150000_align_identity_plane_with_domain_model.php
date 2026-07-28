<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Slice 01, step 1a — reconcile the existing (empty, never-populated) identity plane with the frozen
 * domain model. See docs/api-work/MARKET_DOMAIN_MODEL.md and SLICE-01_PER_EXPIRY_FUTURES.md.
 *
 * The plane built earlier is ~70% of the frozen model and is kept: `provider_instrument_map` is
 * already the right shape, `exchange_segments` is effectively a session schedule, and `instruments`
 * already carries canonical_key / kind / expiry / strike / option_type. Two structural conflicts are
 * fixed here — both were explicitly rejected by the domain-model reviews, and both are free to fix
 * because every one of these tables holds ZERO rows (verified on prod and local, 2026-07-28).
 *
 * 1. `underlyings.exchange_segment_id` made an asset VENUE-LOCAL. Under the frozen model an Asset is
 *    a global economic concept; only Instruments are venue-bound (review §3.1). While nested, MCX
 *    GOLD and COMEX GC would be two unrelated assets and cross-venue correlation degrades to string
 *    matching — the failure this model exists to prevent. The column is dropped.
 *
 * 2. `instruments` gains `product_id` (the contract-specification level, where exchanges actually
 *    publish tick/lot/settlement/expiry rules) and `settles_against_instrument_id` — the explicit,
 *    NON-polymorphic settlement reference. Non-polymorphic only because collapsing Reference Series
 *    into Instrument made it so: an NSE index option points at the NIFTY 50 instrument, an MCX
 *    option points at its futures contract, and both are plain instrument references.
 *
 * NAMING: table names are left alone deliberately. `underlyings`≈Asset, `exchanges`≈Venue,
 * `exchange_segments`≈SessionSchedule, `provider_instrument_map`≈ProviderInstrument. Renaming is
 * mechanical, touches ~8 classes, and is a separate discrete change — the STRUCTURE is what has to
 * be right first. The mapping is recorded in SLICE-01_PER_EXPIRY_FUTURES.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        // 1 · Asset becomes global — the D3.1 fix, applied as a CONSTRAINT change rather than a
        // column drop.
        //
        // The old shape carried UNIQUE (exchange_segment_id, symbol): an asset symbol was unique only
        // WITHIN a venue segment, so MCX GOLD and COMEX GOLD were necessarily two unrelated assets.
        // That unique key IS the venue-local flaw, so it is what gets replaced — by
        // UNIQUE (symbol, asset_class), i.e. one global GOLD referenced by instruments at both venues.
        //
        // `exchange_segment_id` itself is left in place, nullable and DEPRECATED, rather than dropped:
        // ~12 call sites in the earlier (never-run) acquisition backbone still read it, and breaking
        // them is not this slice's job. The segment linkage that matters already lives on
        // `instruments`, so nothing new should ever write this column. It is removed in a dedicated
        // cleanup once those call sites are retired — the same strangler approach the whole migration
        // uses: make the new shape correct, let the old one die of irrelevance.
        Schema::table('underlyings', function (Blueprint $table) {
            $table->dropUnique('underlyings_exchange_segment_id_symbol_unique');
            $table->unsignedBigInteger('exchange_segment_id')->nullable()->change();
        });

        Schema::table('underlyings', function (Blueprint $table) {
            $table->unique(['symbol', 'asset_class'], 'underlyings_symbol_class_uq');
        });

        // 2 · Venue kind — an OTC forex "venue" is a first-class value, not a null exchange.
        Schema::table('exchanges', function (Blueprint $table) {
            $table->string('kind', 16)->default('exchange')->after('code'); // exchange | otc | vendor
        });

        // 3 · Crypto trades continuously: one schedule row instead of 365 trading-day rows a year.
        Schema::table('exchange_segments', function (Blueprint $table) {
            $table->boolean('is_continuous')->default(false)->after('kind');
        });

        // 4 · Instrument gains its product and its settlement reference.
        Schema::table('instruments', function (Blueprint $table) {
            $table->unsignedBigInteger('product_id')->nullable()->after('underlying_id');
            $table->unsignedBigInteger('settles_against_instrument_id')->nullable()->after('option_type');

            $table->index('product_id', 'instruments_product_idx');
            // The index the OptionChain read model runs on: product + expiry + strike + side.
            $table->index(['product_id', 'expiry_date', 'strike', 'option_type'], 'instruments_chain_idx');
        });
    }

    public function down(): void
    {
        Schema::table('instruments', function (Blueprint $table) {
            $table->dropIndex('instruments_chain_idx');
            $table->dropIndex('instruments_product_idx');
            $table->dropColumn(['product_id', 'settles_against_instrument_id']);
        });

        Schema::table('exchange_segments', fn (Blueprint $table) => $table->dropColumn('is_continuous'));
        Schema::table('exchanges', fn (Blueprint $table) => $table->dropColumn('kind'));

        Schema::table('underlyings', function (Blueprint $table) {
            $table->dropUnique('underlyings_symbol_class_uq');
        });

        Schema::table('underlyings', function (Blueprint $table) {
            $table->unique(['exchange_segment_id', 'symbol'], 'underlyings_exchange_segment_id_symbol_unique');
        });
    }
};
