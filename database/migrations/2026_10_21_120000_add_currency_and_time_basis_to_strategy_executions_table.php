<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('strategy_executions', function (Blueprint $table) {
            // P&L currency of the instrument (e.g. USDT for CoinDCX USDT-margined futures). Null = legacy rows,
            // which are INR (every surface before this column showed ₹).
            $table->string('currency', 8)->nullable()->after('market');
            // 'utc' = every timestamp of the execution and its legs is a true UTC instant. Null = legacy rows whose
            // basis is unverified (a timestamp audit found manual entries stored as IST wall-clock); they are
            // displayed and used exactly as before until corrections are approved.
            $table->string('time_basis', 8)->nullable()->after('closed_at');
            // 'after_trade' = recorded after the fills (Log a completed trade): planned_at is the first fill's time
            // and the time the stop was set is unknown. Null = planned before the fill, as before.
            $table->string('plan_recorded', 16)->nullable()->after('time_basis');
        });
    }

    public function down(): void
    {
        Schema::table('strategy_executions', function (Blueprint $table) {
            $table->dropColumn(['currency', 'time_basis', 'plan_recorded']);
        });
    }
};
