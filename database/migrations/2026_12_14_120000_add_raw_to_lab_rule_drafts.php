<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The AI's reply as it came back, before it was read into blocks: the owner can see it beside the draft (14 Dec 2026).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lab_rule_drafts', function (Blueprint $table) {
            $table->longText('raw')->nullable()->after('summary');
        });
    }

    public function down(): void
    {
        Schema::table('lab_rule_drafts', function (Blueprint $table) {
            $table->dropColumn('raw');
        });
    }
};
