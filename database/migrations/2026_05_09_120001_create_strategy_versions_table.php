<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('strategy_versions', function (Blueprint $table) {
            $table->id();

            $table->foreignId('strategy_id')
                ->constrained('strategies')
                ->cascadeOnDelete();

            $table->unsignedTinyInteger('version_number');

            $table->text('entry_rules')->nullable();
            $table->text('exit_rules')->nullable();
            $table->text('risk_rules')->nullable();

            $table->string('timeframe', 8)->nullable();
            $table->json('markets')->nullable();
            $table->text('notes')->nullable();

            $table->boolean('is_active')->default(false);
            $table->timestamp('effective_from')->nullable();

            $table->timestamps();

            $table->unique(['strategy_id', 'version_number']);
            $table->index(['strategy_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('strategy_versions');
    }
};
