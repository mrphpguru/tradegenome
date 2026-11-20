<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The market ticker (every page) and the Markets / market-data pages ask for the latest capture of each underlying:
 * MAX(id) GROUP BY underlying. With (underlying, id) MySQL reads one index entry per underlying instead of scanning
 * every capture (313k rows, 0.4–0.7 s on the T40's disk). docs/DESIGN_SYSTEM.md F51.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('option_chain_captures', function (Blueprint $table) {
            $table->index(['underlying', 'id'], 'option_chain_captures_underlying_id_index');
        });
    }

    public function down(): void
    {
        Schema::table('option_chain_captures', function (Blueprint $table) {
            $table->dropIndex('option_chain_captures_underlying_id_index');
        });
    }
};
