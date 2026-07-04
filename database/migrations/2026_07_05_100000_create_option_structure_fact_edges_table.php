<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Option Structure Graph edges (docs/option-structure-engine/03) — a Layer-2 Dynamics fact → the
 * Primary Facts it was derived from. This is the evidence of Rule 20 (Derived Facts Only): every
 * dynamics fact traces to the immutable primary facts it read, never to the raw chain or
 * PrimitiveBuilder. Same shape as the price-structure edges; a sibling table (Rule 18).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('option_structure_fact_edges', function (Blueprint $table) {
            $table->id();
            $table->string('from_fact_id', 64);   // the derived (Dynamics) fact
            $table->string('to_fact_id', 64);     // the primary fact it derives from
            $table->string('role');
            $table->timestamps();
            $table->unique(['from_fact_id', 'to_fact_id', 'role'], 'osfe_unique');
            $table->index('to_fact_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('option_structure_fact_edges');
    }
};
