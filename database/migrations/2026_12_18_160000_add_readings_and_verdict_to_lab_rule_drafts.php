<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lab_rule_drafts', function (Blueprint $table) {
            $table->string('family', 40)->nullable()->after('summary');  // the strategy family the AI named (SB-4 P3)
            $table->json('readings')->nullable()->after('ir');  // [{key, label, changes, ir, errors}] the reading set
            $table->json('verdict')->nullable()->after('readings');  // the factory's verdict, written by Sentinel via lab:draft-verdict
        });
    }

    public function down(): void
    {
        Schema::table('lab_rule_drafts', function (Blueprint $table) {
            $table->dropColumn(['family', 'readings', 'verdict']);
        });
    }
};
