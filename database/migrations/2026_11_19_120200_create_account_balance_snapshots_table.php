<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// ACC-1: the balance the broker itself reported, the last read of each day (in the trader's timezone). It is the check
// on account_transactions (their sum must equal it) and the start of a daily balance history.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_balance_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('trading_account_id')->constrained()->cascadeOnDelete();
            $table->date('as_of_date');
            $table->decimal('balance', 28, 12);    // cash, without open P&L
            $table->decimal('locked', 28, 12)->default(0);
            $table->decimal('available', 28, 12)->default(0);
            $table->dateTime('read_at', 3);        // UTC
            $table->timestamps();
            $table->unique(['trading_account_id', 'as_of_date'], 'abs_account_date_unique');
            $table->index(['user_id', 'as_of_date'], 'abs_user_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_balance_snapshots');
    }
};
