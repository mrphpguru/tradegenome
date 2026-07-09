<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Strategy Library · Clone Bridge (docs/strategy-lab/strategy-factory/03 + 10 §2). Provenance link
 * from a user's cloned strategy back to the house library entry it was cloned from. Additive,
 * nullable; retiring a house entry nulls the link rather than orphaning the clone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('strategy_definitions', function (Blueprint $table) {
            $table->foreignId('cloned_from_id')
                ->nullable()
                ->after('created_by')
                ->constrained('strategy_definitions')
                ->nullOnDelete();
            $table->index('cloned_from_id');
        });
    }

    public function down(): void
    {
        Schema::table('strategy_definitions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cloned_from_id');
        });
    }
};
