<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Onboard catalogue search (docs/api-work/MARKET_ONBOARD_PAGE.md).
 *
 * The onboard typeahead runs against a 500k+ row scrip master on every keystroke. Without a
 * left-anchored index the only available plan is a full scan (measured: 2.5s per keystroke),
 * which is why the search felt broken rather than merely slow.
 *
 * `name` is already the leftmost column of `instrument_option_lookup`, so symbol is the gap:
 * `exchange_symbol` cannot serve a symbol-prefix predicate because exchange leads it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('instrument_master', function (Blueprint $table) {
            $table->index('symbol', 'instrument_master_symbol_index');
        });
    }

    public function down(): void
    {
        Schema::table('instrument_master', function (Blueprint $table) {
            $table->dropIndex('instrument_master_symbol_index');
        });
    }
};
