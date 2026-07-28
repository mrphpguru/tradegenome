<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Slice 01, step 3a — Collection Policy: WHAT we collect, at what cadence, from which provider.
 *
 * Named honestly in the domain model as an OPERATIONAL concern, not a market one — the market does
 * not care what we collect. It is the plane with no domain consumer, which is exactly why it lives
 * outside the Core.
 *
 * It exists because of one hard constraint: identity is cheap, collection is not. NIFTY alone lists
 * ~1,900 option contracts; Indian F&O across a reasonable watch set is >100,000 instruments. Every
 * instrument should have an identity. Almost none should have a tick-by-tick fact stream. This table
 * is where that line is drawn — and drawing it in DATA rather than in code is the difference between
 * "adding an instrument is a policy row" and "adding an instrument is a code edit" (which is what
 * SyncLiveCandlesCommand's hardcoded map requires today).
 *
 * Scope is PRODUCT or INSTRUMENT. Product scope is strongly preferred for derivatives: "every
 * NIFTY_FUT contract gets m1 bars" is one durable row, where instrument scope would be three rows
 * that churn every month as contracts roll.
 *
 * NOT reusing `watch_set` (empty, from the pre-freeze model): it is instrument-scoped only, has no
 * fact_type, no retention, and a single provider rather than a precedence list. Contorting it would
 * be a rewrite; it is left to be retired.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('collection_policies', function (Blueprint $table) {
            $table->id();
            $table->string('scope_type', 16);                    // product | instrument
            $table->unsignedBigInteger('scope_id');
            $table->string('fact_type', 24);                     // bars | quotes | depth | settlement
            $table->string('granularity', 8)->nullable();        // bars only
            $table->unsignedInteger('cadence_seconds')->nullable();
            $table->unsignedInteger('history_depth_days')->nullable();   // NULL = forward-only
            $table->unsignedInteger('retention_days')->nullable();       // NULL = permanent
            $table->json('provider_precedence');                 // ["smartapi","fyers"]

            // The most important column here. Intraday open interest, market depth, and per-contract
            // history for expired derivatives cannot be acquired retroactively at any price — broker
            // scrip masters drop expired tokens and no historical endpoint exists. For those, NOT
            // collecting today is a permanent loss; for bars it is merely a backfill. A platform that
            // cannot tell those two apart cannot prioritise correctly — and this one could not, which
            // is how a week was spent treating recoverable spot as an emergency.
            $table->boolean('is_prospective_only')->default(false);

            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['scope_type', 'scope_id', 'fact_type', 'granularity'], 'collection_policies_uq');
            $table->index(['fact_type', 'is_active'], 'collection_policies_active_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('collection_policies');
    }
};
