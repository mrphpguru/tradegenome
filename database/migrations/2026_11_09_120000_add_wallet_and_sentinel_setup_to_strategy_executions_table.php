<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Two wallets and the setup behind a real trade (docs/AiBot/TradeGenomeSentinel/65_TWO_WALLETS.md, 66_TRADE_SETUP_TAG.md).
// funding_wallet: the CoinDCX futures wallet that holds the position (INR / USDT); any strategy can use either.
// sentinel_setup / sentinel_setup_key: which Sentinel setup (or the trader's own idea) the trader says the trade came
// from, tagged from Telegram, and the alert it links to. All nullable: an untagged trade is never guessed.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('strategy_executions', function (Blueprint $table) {
            $table->string('funding_wallet', 8)->nullable()->after('imported_from');
            $table->string('sentinel_setup', 32)->nullable()->after('funding_wallet');
            $table->string('sentinel_setup_key', 64)->nullable()->after('sentinel_setup');
            $table->index(['user_id', 'sentinel_setup'], 'se_user_sentinel_setup_idx');
        });
        // Every CoinDCX trade synced before 2026-11-09 was in the INR wallet (USDT was first used that day; the
        // account-sync job sends the wallet of every open trade, so the one USDT trade of that day is corrected).
        DB::table('strategy_executions')->where('imported_from', 'coindcx_futures')->whereNull('funding_wallet')
            ->update(['funding_wallet' => 'INR']);
    }

    public function down(): void
    {
        Schema::table('strategy_executions', function (Blueprint $table) {
            $table->dropIndex('se_user_sentinel_setup_idx');
            $table->dropColumn(['funding_wallet', 'sentinel_setup', 'sentinel_setup_key']);
        });
    }
};
