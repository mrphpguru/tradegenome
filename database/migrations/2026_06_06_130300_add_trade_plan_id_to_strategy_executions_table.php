<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('strategy_executions', function (Blueprint $table) {
            // Links an execution back to the pre-trade plan it was taken
            // against, so the cockpit can show plan-vs-outcome. Nullable:
            // most legacy + imported executions have no plan.
            $table->foreignId('trade_plan_id')->nullable()->after('execution_group_id')
                ->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('strategy_executions', function (Blueprint $table) {
            $table->dropForeign(['trade_plan_id']);
            $table->dropColumn('trade_plan_id');
        });
    }
};
