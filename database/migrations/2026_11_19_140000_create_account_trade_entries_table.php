<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// ACC-1 §6: the broker's own breakdown of what trading did to an account, one row per fill or funding payment
// (CoinDCX futures positions/transactions). pnl is the realized P&L of a fill (or the funding paid / received, stage
// 'funding'), fee the fee charged on it, both in the account's currency. Σ(pnl − fee) equals the account's trading
// entries in account_transactions. broker_ref is CoinDCX's fill_id: unique, so a re-sent row is a no-op.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_trade_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('trading_account_id')->constrained()->cascadeOnDelete();
            $table->dateTime('occurred_at', 3);                  // UTC
            $table->string('pair', 32);
            $table->string('stage', 24);                         // the broker's stage: default, exit, tpsl_exit, liquidate, funding
            $table->decimal('pnl', 28, 12);                      // signed
            $table->decimal('fee', 28, 12)->default(0);          // charged, as a positive number
            $table->string('position_id', 64)->nullable();
            $table->string('broker_ref', 64);
            $table->timestamps();
            $table->unique(['user_id', 'broker_ref'], 'ate_user_ref_unique');
            $table->index(['trading_account_id', 'occurred_at'], 'ate_account_time_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_trade_entries');
    }
};
