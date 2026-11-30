<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The single-runner lease (99_AUTO_TRADE_EXECUTION.md §4): at most one row; only the machine named in `holder` may
// send auto trade orders, and only while its heartbeat is fresh. Set or moved ONLY by `php artisan auto-trade:lease`
// on the machine — never from the panel or Telegram. No row = no machine may send.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auto_trade_lease', function (Blueprint $table) {
            $table->id();
            $table->string('holder', 64);
            $table->timestamp('since');
            $table->timestamp('heartbeat_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auto_trade_lease');
    }
};
