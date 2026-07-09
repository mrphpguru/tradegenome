<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Price Structure Platform — the fact store (docs/smc-engine-clasic/18). Append-only, immutable
 * facts; the graph edges between them; and the derivation-run ledger. Projections are separate,
 * disposable read models added per-consumer (not here).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('structure_derivation_runs', function (Blueprint $table) {
            $table->id();
            $table->string('symbol');
            $table->string('timeframe');
            $table->unsignedBigInteger('from_index')->nullable();
            $table->unsignedBigInteger('to_index')->nullable();
            $table->json('versions');            // {detector, params, schema} per detector run
            $table->string('status')->default('completed');
            $table->unsignedInteger('fact_count')->default(0);
            $table->timestamps();
            $table->index(['symbol', 'timeframe']);
        });

        Schema::create('structure_facts', function (Blueprint $table) {
            $table->id();
            $table->string('fact_id', 64)->unique();     // deterministic content hash (03 §4)
            $table->string('fact_type');
            $table->string('symbol');
            $table->string('timeframe');
            $table->unsignedBigInteger('formed_at_index');
            $table->timestamp('formed_at_ts')->nullable();
            $table->unsignedBigInteger('confirmed_at_index');
            $table->timestamp('confirmed_at_ts')->nullable();
            $table->string('direction')->nullable();
            $table->json('price_ref');
            $table->json('attributes')->nullable();
            $table->unsignedTinyInteger('layer');
            $table->string('detector');
            $table->string('detector_version');
            $table->string('params_version');
            $table->string('schema_version');
            $table->string('lifecycle_of', 64)->nullable();
            $table->foreignId('derivation_run_id')->nullable()->constrained('structure_derivation_runs')->nullOnDelete();
            $table->timestamps();

            // Hot path: as-of-T reads scoped to an instrument (07 §5, 18).
            $table->index(['symbol', 'timeframe', 'confirmed_at_index'], 'sf_scope_confirmed_idx');
            $table->index(['fact_type', 'symbol', 'timeframe'], 'sf_type_scope_idx');
            $table->index('lifecycle_of');
        });

        Schema::create('structure_fact_edges', function (Blueprint $table) {
            $table->id();
            $table->string('from_fact_id', 64);   // the higher-layer fact
            $table->string('to_fact_id', 64);     // the lower-layer fact it derives from
            $table->string('role');
            $table->timestamps();
            $table->unique(['from_fact_id', 'to_fact_id', 'role'], 'sfe_unique');
            $table->index('to_fact_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('structure_fact_edges');
        Schema::dropIfExists('structure_facts');
        Schema::dropIfExists('structure_derivation_runs');
    }
};
