<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('strategy_executions', function (Blueprint $table) {
            $table->uuid('import_batch_id')->nullable()->after('backtest_run_id');
            $table->string('imported_from', 32)->nullable()->after('import_batch_id');

            $table->index('import_batch_id');
        });
    }

    public function down(): void
    {
        Schema::table('strategy_executions', function (Blueprint $table) {
            $table->dropIndex(['import_batch_id']);
            $table->dropColumn(['import_batch_id', 'imported_from']);
        });
    }
};
