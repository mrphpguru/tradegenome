<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rules open to correction (doc 111 §10.16, owner 13 Dec 2026): an accepted rule flag records the version that fixed
 * it and the owner's note; a creator can claim the page of a strategy taken from their video or post.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lab_rule_flags', function (Blueprint $table) {
            $table->string('fixed_in_version', 20)->nullable()->after('status');
            $table->string('owner_note', 300)->nullable()->after('fixed_in_version');
        });

        Schema::create('lab_creator_claims', function (Blueprint $table) {
            $table->id();
            $table->string('strategy_key', 130)->index();
            $table->string('name', 80);
            $table->string('profile_url', 300);
            $table->string('email', 160);
            $table->string('message', 1000)->nullable();
            $table->char('visitor', 64);
            $table->string('status', 12)->default('new')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_creator_claims');
        Schema::table('lab_rule_flags', function (Blueprint $table) {
            $table->dropColumn(['fixed_in_version', 'owner_note']);
        });
    }
};
