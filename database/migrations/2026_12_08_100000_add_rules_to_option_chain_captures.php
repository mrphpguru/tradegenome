<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which collection rule(s) asked for a captured expiry (owner, 8 Dec 2026: "Also store quarterly" beside the rolling
 * nearest-N — one row per minute and expiry either way, tagged nearest · pinned · quarterly). Null = before the tag.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('option_chain_captures', function (Blueprint $table) {
            $table->string('rules', 40)->nullable()->after('source');
        });
    }

    public function down(): void
    {
        Schema::table('option_chain_captures', function (Blueprint $table) {
            $table->dropColumn('rules');
        });
    }
};
