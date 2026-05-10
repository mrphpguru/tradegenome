<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('strategy_executions', function (Blueprint $table) {
            $table->foreignId('execution_group_id')
                ->nullable()
                ->after('strategy_version_id')
                ->constrained('execution_groups')
                ->nullOnDelete();    // group is metadata; NEVER delete real trades when a group is removed

            $table->index('execution_group_id');
        });
    }

    public function down(): void
    {
        Schema::table('strategy_executions', function (Blueprint $table) {
            $table->dropIndex(['execution_group_id']);
            $table->dropForeign(['execution_group_id']);
            $table->dropColumn('execution_group_id');
        });
    }
};
