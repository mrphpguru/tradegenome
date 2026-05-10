<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('execution_groups', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->foreignId('strategy_version_id')
                ->constrained('strategy_versions')
                ->cascadeOnDelete();

            $table->string('label', 120)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('decided_at');

            $table->timestamps();

            $table->index(['user_id', 'decided_at']);
            $table->index('strategy_version_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('execution_groups');
    }
};
