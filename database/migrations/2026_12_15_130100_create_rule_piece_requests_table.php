<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rule_piece_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_rule_draft_id')->nullable()->constrained('lab_rule_drafts')->nullOnDelete();
            $table->text('text');
            $table->string('video_at', 8)->nullable();
            $table->string('status', 16)->default('asked')->index();  // asked | added
            $table->string('block', 40)->nullable();  // the vocabulary block that answered it
            $table->foreignId('asked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rule_piece_requests');
    }
};
