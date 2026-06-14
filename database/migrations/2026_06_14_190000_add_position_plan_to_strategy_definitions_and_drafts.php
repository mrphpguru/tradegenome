<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P3-M1 Position Management. A PositionPlan describes how a strategy's size is entered and
 * unwound (entry allocation / exit allocation / overlays) — distinct from risk sizing, which is
 * a deliberate future extension point. Nullable: null = today's single-unit, single-exit
 * accounting, so every existing locked strategy is unchanged. Frozen at lock alongside the
 * ruleset. Carried on the draft so it survives Draft → Lock.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('strategy_definitions', fn (Blueprint $t) => $t->json('position_plan')->nullable()->after('ruleset'));
        Schema::table('strategy_drafts', fn (Blueprint $t) => $t->json('position_plan')->nullable()->after('rules'));
    }

    public function down(): void
    {
        Schema::table('strategy_definitions', fn (Blueprint $t) => $t->dropColumn('position_plan'));
        Schema::table('strategy_drafts', fn (Blueprint $t) => $t->dropColumn('position_plan'));
    }
};
