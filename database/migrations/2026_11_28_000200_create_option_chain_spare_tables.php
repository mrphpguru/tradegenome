<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 18 R2: SPARE option-chain copies from a second broker live in their own tables. option_chain_captures keeps ONE
 * board per (underlying, expiry, minute) — patterns, baselines, notes and trade links hang off it (owner yes 24 Nov 2026,
 * 129 double-broker minutes removed for that reason) — while a second broker's board for the same minute is kept here,
 * never overwriting and never overwritten (owner 27 Nov: "collect from all three, store each separately").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('option_chain_spare_captures', function (Blueprint $table) {
            $table->id();
            $table->string('underlying', 32);
            $table->string('exchange', 16);
            $table->date('expiry_date');
            $table->dateTime('captured_at');
            $table->string('source', 16);
            $table->decimal('future_ref', 20, 4)->nullable();
            $table->decimal('spot_ref', 20, 4)->nullable();
            $table->unsignedBigInteger('future_oi')->nullable();
            $table->decimal('atm_strike', 20, 4)->nullable();
            $table->unsignedInteger('leg_count')->default(0);
            $table->string('status', 16);
            $table->timestamps();
            $table->unique(['underlying', 'expiry_date', 'captured_at', 'source'], 'spare_capture_unique');
            $table->index('captured_at');
        });

        Schema::create('option_chain_spare_strikes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('capture_id');
            $table->decimal('strike', 20, 4);
            foreach (['ce', 'pe'] as $side) {
                $table->unsignedBigInteger("{$side}_oi")->nullable();
                $table->decimal("{$side}_ltp", 20, 4)->nullable();
                $table->unsignedBigInteger("{$side}_volume")->nullable();
                $table->decimal("{$side}_bid", 20, 4)->nullable();
                $table->decimal("{$side}_ask", 20, 4)->nullable();
                $table->unsignedBigInteger("{$side}_bid_qty")->nullable();
                $table->unsignedBigInteger("{$side}_ask_qty")->nullable();
            }
            $table->index(['capture_id', 'strike']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('option_chain_spare_strikes');
        Schema::dropIfExists('option_chain_spare_captures');
    }
};
