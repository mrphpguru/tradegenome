<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// ACC-1 (docs/ACC-1_ACCOUNT_LEDGER.md): one row per place the trader keeps trading money — today a CoinDCX futures
// wallet per currency (INR, USDT); later other brokers or a manual account. Amounts live in account_transactions.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trading_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('broker', 32);              // coindcx, manual, ...
            $table->string('product', 32);             // futures, spot, ...
            $table->string('currency', 8);             // the account's own currency: no conversion is stored
            $table->string('name', 64);
            $table->string('external_id', 64)->nullable();  // the broker's wallet id
            $table->timestamps();
            $table->unique(['user_id', 'broker', 'product', 'currency'], 'ta_user_broker_product_currency_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trading_accounts');
    }
};
