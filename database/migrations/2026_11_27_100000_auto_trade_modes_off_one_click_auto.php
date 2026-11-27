<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Auto trade modes are now Off / One-click / Auto (owner 27 Nov 2026: "remove Off, Paper, Alert, it creates
 * confusion"; Auto with veto dropped). A stored Paper, Alert or Auto-with-veto mode means "not automated" = Off, which
 * is the default, so those rows go. The change history (auto_trade_changes) is kept as it was.
 */
return new class extends Migration
{
    public function up(): void
    {
        $old = ['paper', 'alert', 'auto_veto'];
        $ids = DB::table('auto_trade_settings')->where('scope', 'mode')->get(['id', 'value'])
            ->filter(fn ($r) => in_array(json_decode((string) $r->value, true), $old, true))->pluck('id');
        if ($ids->isNotEmpty()) {
            DB::table('auto_trade_settings')->whereIn('id', $ids)->delete();
        }
    }

    public function down(): void
    {
        // Off (no row) is the safe reading of every removed mode; nothing to restore.
    }
};
