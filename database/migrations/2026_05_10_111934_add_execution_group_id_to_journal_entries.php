<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->foreignId('execution_group_id')
                ->nullable()
                ->after('strategy_execution_id')
                ->constrained('execution_groups')
                ->cascadeOnDelete();
                
            $table->unsignedBigInteger('strategy_execution_id')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->dropForeign(['execution_group_id']);
            $table->dropColumn('execution_group_id');
            $table->unsignedBigInteger('strategy_execution_id')->nullable(false)->change();
        });
    }
};
