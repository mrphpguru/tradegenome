<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Archive / delete any rule draft (mockup 124, owner 26 Dec 2026). Add-only: a deleted draft leaves one line here.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lab_rule_drafts', function (Blueprint $table) {
            $table->timestamp('archived_at')->nullable()->index();
        });

        Schema::create('lab_rule_draft_deletions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('draft_id')->unique();
            $table->string('name', 200);
            $table->string('market', 32)->nullable();
            $table->string('source_url', 500)->nullable();
            $table->char('file_hash', 64)->index();
            $table->char('ir_hash', 64)->nullable();
            $table->json('result')->nullable();
            $table->unsignedInteger('paper_trades')->default(0);
            $table->unsignedInteger('real_trades')->default(0);
            $table->foreignId('strategy_version_id')->nullable()->constrained('strategy_versions')->nullOnDelete();  // kept for the journal
            $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_rule_draft_deletions');
        Schema::table('lab_rule_drafts', function (Blueprint $table) {
            $table->dropIndex(['archived_at']);
            $table->dropColumn('archived_at');
        });
    }
};
