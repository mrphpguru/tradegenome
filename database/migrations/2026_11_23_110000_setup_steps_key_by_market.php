<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A setup id is unique within its market only (gold and silver can form `ema5|short|<ms>` in the same minute):
 *  a setup is read by market + setup_key, so the index leads with market. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('strategy_setup_steps', function (Blueprint $t) {
            $t->index(['market', 'setup_key', 'recorded_at']);
            $t->dropIndex(['setup_key', 'recorded_at']);
        });
    }

    public function down(): void
    {
        Schema::table('strategy_setup_steps', function (Blueprint $t) {
            $t->index(['setup_key', 'recorded_at']);
            $t->dropIndex(['market', 'setup_key', 'recorded_at']);
        });
    }
};
