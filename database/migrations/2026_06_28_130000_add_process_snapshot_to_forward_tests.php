<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Forward tests can now be deployed for Strategy-Builder (Process) strategies, whose logic lives
 * in `process_json` rather than a flat `ruleset`. We freeze that process at deploy time alongside
 * `ruleset_snapshot`, so the advancer runs the same state-machine evaluator the backtest uses.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('forward_tests', function (Blueprint $table) {
            $table->json('process_snapshot')->nullable()->after('ruleset_snapshot');
        });
    }

    public function down(): void
    {
        Schema::table('forward_tests', function (Blueprint $table) {
            $table->dropColumn('process_snapshot');
        });
    }
};
