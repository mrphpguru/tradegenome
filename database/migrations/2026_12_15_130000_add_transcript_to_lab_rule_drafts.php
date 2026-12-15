<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lab_rule_drafts', function (Blueprint $table) {
            $table->json('transcript')->nullable()->after('raw');  // [{at: "m:ss", text}] every rule sentence the AI heard
        });
    }

    public function down(): void
    {
        Schema::table('lab_rule_drafts', function (Blueprint $table) {
            $table->dropColumn('transcript');
        });
    }
};
