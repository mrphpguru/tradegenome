<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('behavioral_signals', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->foreignId('strategy_execution_id')
                ->nullable()
                ->constrained('strategy_executions')
                ->cascadeOnDelete();

            $table->foreignId('execution_group_id')
                ->nullable()
                ->constrained('execution_groups')
                ->nullOnDelete();

            $table->foreignId('strategy_version_id')
                ->nullable()
                ->constrained('strategy_versions')
                ->nullOnDelete();

            $table->foreignId('journal_entry_id')
                ->nullable()
                ->constrained('journal_entries')
                ->nullOnDelete();

            $table->string('type', 64);
            $table->string('tier', 32);
            $table->string('category', 32);
            $table->string('source', 32);
            $table->string('detection_mode', 32);
            $table->string('status', 32);

            $table->decimal('confidence', 5, 2);
            $table->string('severity', 16)->nullable();

            $table->json('evidence');
            $table->string('artifact_hash', 64)->nullable();
            $table->string('rule_key', 96)->nullable();
            $table->string('rule_version', 16)->nullable();

            $table->timestamp('detected_at');
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->timestamp('superseded_at')->nullable();

            $table->timestamps();

            $table->index(['user_id', 'type', 'detected_at']);
            $table->index(['strategy_execution_id', 'type']);
            $table->index(['strategy_version_id', 'type']);
            $table->index(['status', 'detected_at']);
            $table->index(['strategy_execution_id', 'rule_key', 'rule_version'], 'behavioral_signals_exec_rule_version_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('behavioral_signals');
    }
};
