<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Funding rates of perpetual futures, one row per pair per reading (crypto plan C2, owner 23 Dec 2026). Market data,
 * not a user's record: written by `market:funding-rates`, read by the bench to charge funding on test trades.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('market_funding_rates', function (Blueprint $t) {
            $t->id();
            $t->string('venue', 16);
            $t->string('pair', 40);
            $t->decimal('rate', 18, 10)->comment('funding rate now, a fraction per funding interval (0.0001 = 0.01 %)');
            $t->decimal('estimated_rate', 18, 10)->nullable()->comment('the venue\'s estimate for the next funding');
            $t->decimal('mark_price', 24, 10)->nullable();
            $t->timestamp('captured_at')->comment('UTC, to the minute');
            $t->timestamps();
            $t->unique(['venue', 'pair', 'captured_at']);
            $t->index(['pair', 'captured_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('market_funding_rates');
    }
};
