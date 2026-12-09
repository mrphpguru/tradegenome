<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The liquidity picture when a setup's card went out (owner 9 Dec 2026: "liquidity is important … analyse, record and
 * display"; context/liquidity_context.py): the flow (with / against the trade), the target side (before / beyond the
 * TP), the stop side (near / clear / inside) and the last level taken with what followed (e.g. buy-sweep).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('setup_biases', function (Blueprint $table) {
            $table->string('liq_flow', 8)->nullable()->after('grade');
            $table->string('liq_tp', 8)->nullable()->after('liq_flow');
            $table->string('liq_sl', 8)->nullable()->after('liq_tp');
            $table->string('liq_last', 12)->nullable()->after('liq_sl');
        });
    }

    public function down(): void
    {
        Schema::table('setup_biases', function (Blueprint $table) {
            $table->dropColumn(['liq_flow', 'liq_tp', 'liq_sl', 'liq_last']);
        });
    }
};
