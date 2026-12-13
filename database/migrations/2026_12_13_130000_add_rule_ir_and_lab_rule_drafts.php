<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// SB-3 (13 Dec 2026): a strategy version can carry its rule as blocks (contracts/strategy_ir.schema.json), never changed
// once stored; lab_rule_drafts holds the AI's drafts of a visitor's request until the owner approves one.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('strategy_versions', function (Blueprint $table) {
            $table->json('ir')->nullable()->after('notes');
            $table->char('ir_hash', 64)->nullable()->after('ir')->index();
        });

        Schema::create('lab_rule_drafts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('request_id')->nullable()->index();  // lab_test_requests.id on the public host
            $table->string('source_url', 500)->nullable();
            $table->string('model', 80)->nullable();
            $table->char('file_hash', 64)->unique();
            $table->text('summary')->nullable();
            $table->json('ir')->nullable();
            $table->json('choices')->nullable();
            $table->json('marks')->nullable();
            $table->json('not_fitting')->nullable();
            $table->json('errors')->nullable();
            $table->string('status', 16)->default('pending')->index();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('note')->nullable();
            $table->foreignId('strategy_version_id')->nullable()->constrained('strategy_versions')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_rule_drafts');
        Schema::table('strategy_versions', function (Blueprint $table) {
            $table->dropIndex(['ir_hash']);
            $table->dropColumn(['ir', 'ir_hash']);
        });
    }
};
