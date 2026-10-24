<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trade_legs', function (Blueprint $table) {
            // A fill captured while trading (Sentinel trade ticket) before the broker showed its fee: fees stays null
            // and P&L is before fees until the trader enters the actual fee (33_JOURNAL_TRADE_REVIEW.md §8).
            $table->boolean('fees_pending')->default(false)->after('fees');
        });
    }

    public function down(): void
    {
        Schema::table('trade_legs', function (Blueprint $table) {
            $table->dropColumn('fees_pending');
        });
    }
};
