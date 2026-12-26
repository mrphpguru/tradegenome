<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// One strategy, all its versions (mockup 128, owner 26 Dec 2026). Add-only: a draft remembers the one it was changed
// from, and a test run can be the check of one single change (kind 'change').
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lab_rule_drafts', function (Blueprint $table) {
            $table->foreignId('parent_id')->nullable()->constrained('lab_rule_drafts')->nullOnDelete();
        });
        Schema::table('strategy_test_runs', function (Blueprint $table) {
            $table->json('change')->nullable();
        });

        // until today only the order was kept: each version came from the one before it on the same market
        $last = [];
        $rows = DB::table('lab_rule_drafts as d')->join('strategy_versions as v', 'v.id', '=', 'd.strategy_version_id')
            ->orderBy('v.version_number')->orderBy('d.id')->get(['d.id', 'd.ir', 'd.strategy_version_id', 'v.strategy_id']);
        foreach ($rows as $r) {
            $of = $r->strategy_id.'|'.(json_decode((string) $r->ir, true)['market'] ?? '');
            if (isset($last[$of]) && $last[$of]['version'] !== $r->strategy_version_id) {
                DB::table('lab_rule_drafts')->where('id', $r->id)->update(['parent_id' => $last[$of]['id']]);
            }
            $last[$of] = ['id' => $r->id, 'version' => $r->strategy_version_id];
        }
    }

    public function down(): void
    {
        DB::table('strategy_test_runs')->where('kind', 'change')->delete();
        Schema::table('strategy_test_runs', fn (Blueprint $table) => $table->dropColumn('change'));
        Schema::table('lab_rule_drafts', fn (Blueprint $table) => $table->dropConstrainedForeignId('parent_id'));
    }
};
