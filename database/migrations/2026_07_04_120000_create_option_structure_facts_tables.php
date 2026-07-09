<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Option Structure fact store (docs/option-structure-engine/03_STORE.md) — the `option.*` partition on
 * the shared substrate, as a sibling table so Price Structure's store is untouched (Platform Stability
 * Rule 18). Same universal envelope as `structure_facts` plus the option-specific `series` (expiry)
 * scope dimension. Phase 1 emits primary per-capture facts only; edges/lifecycle land in later phases.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('option_structure_derivation_runs', function (Blueprint $table) {
            $table->id();
            $table->string('underlying');
            $table->string('series')->nullable();
            $table->string('cadence');
            $table->json('versions');
            $table->string('status')->default('completed');
            $table->unsignedInteger('fact_count')->default(0);
            $table->timestamps();
            $table->index(['underlying', 'series', 'cadence']);
        });

        Schema::create('option_structure_facts', function (Blueprint $table) {
            $table->id();
            $table->string('fact_id', 64)->unique();
            $table->string('fact_type');
            $table->string('underlying');            // = symbol
            $table->string('series')->nullable();     // expiry / weekly-monthly
            $table->string('cadence');                // = timeframe slot
            $table->unsignedBigInteger('formed_at_index');   // capture ordinal
            $table->timestamp('formed_at_ts')->nullable();
            $table->unsignedBigInteger('confirmed_at_index');
            $table->timestamp('confirmed_at_ts')->nullable();
            $table->string('direction')->nullable();
            $table->json('price_ref')->nullable();     // null for scalar primitives (pcr, dte, gap, concentration)
            $table->json('attributes')->nullable();
            $table->unsignedTinyInteger('layer');
            $table->string('detector');
            $table->string('primitives_version');
            $table->string('band_config_version');
            $table->string('schema_version');
            $table->string('lifecycle_of', 64)->nullable();
            $table->foreignId('derivation_run_id')->nullable()->constrained('option_structure_derivation_runs')->nullOnDelete();
            $table->timestamps();

            $table->index(['underlying', 'series', 'cadence', 'confirmed_at_index'], 'osf_scope_confirmed_idx');
            $table->index(['fact_type', 'underlying', 'cadence'], 'osf_type_scope_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('option_structure_facts');
        Schema::dropIfExists('option_structure_derivation_runs');
    }
};
