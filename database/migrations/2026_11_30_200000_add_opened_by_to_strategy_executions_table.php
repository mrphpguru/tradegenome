<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Who opened a broker trade (99_AUTO_TRADE_EXECUTION.md §15): 'sentinel_auto' when Sentinel placed it (One-click ▶ Place
// with the owner's PIN); null = the trader's own hand (or not known). Set once by the setup tag / the account sync.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('strategy_executions', function (Blueprint $table) {
            $table->string('opened_by', 24)->nullable()->after('sentinel_setup_key');
        });
    }

    public function down(): void
    {
        Schema::table('strategy_executions', function (Blueprint $table) {
            $table->dropColumn('opened_by');
        });
    }
};
