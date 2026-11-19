<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// ACC-1: every money movement of a trading account, as the broker reported it (or typed in by the trader later).
// amount is signed in the account's currency (+ in, − out) at the broker's full precision, so the sum of an account's
// rows reconciles to the broker's balance exactly. Rows from a broker are never edited; dedup_key makes a re-sent row
// a no-op.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('trading_account_id')->constrained()->cascadeOnDelete();
            $table->dateTime('occurred_at', 3);                 // UTC
            $table->string('kind', 16);                         // TransactionKind: deposit, withdrawal, trading, other
            $table->decimal('amount', 28, 12);                  // signed, broker precision (wider than 20,8 on purpose)
            $table->string('source', 16);                       // TransactionSource: broker, manual
            $table->string('broker_reason', 64)->nullable();    // the broker's own label, kept as given
            $table->string('dedup_key', 80);
            $table->string('note', 500)->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'dedup_key'], 'at_user_dedup_unique');
            $table->index(['trading_account_id', 'occurred_at'], 'at_account_time_idx');
            $table->index(['user_id', 'kind', 'occurred_at'], 'at_user_kind_time_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_transactions');
    }
};
