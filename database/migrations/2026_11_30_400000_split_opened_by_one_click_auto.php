<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Doc 101 §3 (owner 30 Nov 2026): who opened a trade is hand (null) · one_click · auto. The first value written the
// same day, 'sentinel_auto', was only ever used for One-click trades (Auto is locked): renamed to 'one_click'.
return new class extends Migration
{
    public function up(): void
    {
        DB::table('strategy_executions')->where('opened_by', 'sentinel_auto')->update(['opened_by' => 'one_click']);
    }

    public function down(): void
    {
        DB::table('strategy_executions')->where('opened_by', 'one_click')->update(['opened_by' => 'sentinel_auto']);
    }
};
