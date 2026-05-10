<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trade_legs', function (Blueprint $table) {
            $table->id();

            $table->foreignId('strategy_execution_id')
                ->constrained('strategy_executions')
                ->cascadeOnDelete();

            $table->string('kind', 16);
            $table->string('side',  8);

            $table->decimal('quantity', 20, 8);
            $table->decimal('price',    20, 8);
            $table->decimal('fees',     20, 8)->nullable();

            $table->timestamp('executed_at');

            $table->string('broker_order_id', 64)->nullable();
            $table->string('notes', 255)->nullable();

            $table->timestamps();

            $table->index(['strategy_execution_id', 'executed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trade_legs');
    }
};
