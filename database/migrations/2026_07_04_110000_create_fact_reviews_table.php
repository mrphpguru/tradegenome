<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Validation Lab's human-review substrate (docs/smc-engine-clasic/37). Deliberately generic —
 * keyed on `fact_id` (the universal content-hash every engine's facts carry, doc 24) with `engine`
 * for grouping — so the same table validates Price Structure today and Option Structure / Behavior /
 * Opportunity / Market State / Risk tomorrow. Denormalized detector/scope columns keep the accuracy
 * dashboards join-free. One canonical review per fact (latest wins); multi-reviewer is future.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fact_reviews', function (Blueprint $table) {
            $table->id();
            $table->string('fact_id', 64)->unique();
            $table->string('engine')->default('price_structure');
            $table->string('fact_type');
            $table->string('detector');
            $table->string('detector_version');
            $table->string('params_version');
            $table->string('symbol');
            $table->string('timeframe');
            $table->string('verdict'); // correct | incorrect | borderline
            $table->text('comment')->nullable();
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at');
            $table->timestamps();

            $table->index(['engine', 'fact_type', 'detector_version']);
            $table->index(['symbol', 'timeframe']);
            $table->index('verdict');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fact_reviews');
    }
};
