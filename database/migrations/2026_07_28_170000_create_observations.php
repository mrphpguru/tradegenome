<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Slice 01, step 4a — Observation: the record that a set of facts was received TOGETHER, from one
 * provider, at one instant.
 *
 * Classified honestly in the domain model as an ACQUISITION concern — it exists because we fetch
 * data, not because the market has batches. It earns its place for one reason: simultaneity is a
 * genuine analytical property, and inferring it from timestamp proximity is guesswork.
 *
 * Concretely, for this slice: rollover % is OI(next contract) / OI(front contract). That comparison
 * is only valid if both were observed in the same instant. Without an observation id you cannot
 * distinguish "front and next were quoted together" from "front was quoted, the call failed, and
 * next was quoted ninety seconds later" — and the second produces a rollover number that is quietly
 * wrong rather than visibly missing.
 *
 * `expected_members` vs `observed_members` gives per-batch completeness at LEG level, which the
 * existing capture-level scoring cannot express: today a capture marked `ok` with 476 legs and one
 * marked `ok` with 200 are indistinguishable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('observations', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 24);
            $table->string('scope_kind', 24);               // futures_quote_batch | option_chain | depth_batch
            $table->string('scope_ref', 120)->nullable();   // e.g. the venue segment polled
            $table->dateTime('venue_time')->nullable();     // when it happened in the market, UTC
            $table->dateTime('received_at');                // when we learned of it, UTC
            $table->unsignedInteger('expected_members')->nullable();
            $table->unsignedInteger('observed_members')->nullable();
            $table->string('status', 12);                   // ok | partial | failed
            $table->timestamps();

            $table->index(['scope_kind', 'scope_ref', 'venue_time'], 'observations_scope_idx');
            $table->index('received_at', 'observations_received_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('observations');
    }
};
