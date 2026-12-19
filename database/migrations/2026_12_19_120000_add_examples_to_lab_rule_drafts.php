<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lab_rule_drafts', function (Blueprint $table) {
            // the video's example trades as the AI read them (SB-4 P4 fidelity): at, symbol, tf, date, time, side, prices
            $table->json('examples')->nullable()->after('transcript');
        });
    }

    public function down(): void
    {
        Schema::table('lab_rule_drafts', function (Blueprint $table) {
            $table->dropColumn('examples');
        });
    }
};
