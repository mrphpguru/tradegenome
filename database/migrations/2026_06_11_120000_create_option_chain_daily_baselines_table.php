<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MD-3 daily baseline — the immutable opening reference for OI-migration analysis.
 * Recorded once per instrument per trade date from the first OK capture of the
 * session; never updated. Migration calculations reference this (not a re-derived
 * "first available capture"), so analysis survives a later intraday capture failing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('option_chain_daily_baselines', function (Blueprint $table) {
            $table->id();
            $table->string('instrument', 32);
            $table->date('trade_date');
            $table->foreignId('capture_id')->nullable()->constrained('option_chain_captures')->nullOnDelete();
            $table->decimal('opening_spot', 16, 4)->nullable();
            $table->decimal('opening_atm', 16, 4)->nullable();
            $table->decimal('opening_pcr', 8, 2)->nullable();
            $table->dateTime('captured_at');
            $table->timestamps();

            $table->unique(['instrument', 'trade_date']); // one immutable baseline per day
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('option_chain_daily_baselines');
    }
};
