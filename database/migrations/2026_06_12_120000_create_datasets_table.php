<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dataset Explorer — Phase 2. The catalog registry: one row per dataset
 * (kind, instrument, source, granularity) indexing the real MD-2/3 storage.
 * Rows are DERIVED artifacts written only by the DatasetRegistrar from a scan —
 * never hand-edited; storage remains the source of truth. `dataset_coverage_segments`
 * is deliberately NOT created in Phase 2 (gaps live in metadata_json).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('datasets', function (Blueprint $table) {
            $table->id();
            // Lengths are capped so the 4-column unique index stays within MySQL's
            // 3072-byte key limit (utf8mb4 = 4 bytes/char).
            $table->string('kind', 32);
            $table->string('instrument', 32);
            $table->string('source', 32);
            $table->string('granularity', 32);
            $table->string('segment', 16)->nullable();
            $table->timestamp('coverage_start')->nullable();
            $table->timestamp('coverage_end')->nullable();
            $table->unsignedInteger('point_count')->default(0);
            $table->unsignedInteger('expected_points')->default(0);
            $table->decimal('completeness', 5, 2)->default(0);
            $table->unsignedInteger('gap_count')->default(0);
            $table->string('health', 16)->default('empty');
            $table->string('storage_ref', 64)->nullable();
            $table->unsignedInteger('schema_version')->default(1);
            $table->json('metadata_json')->nullable();
            $table->timestamp('last_refreshed_at')->nullable();
            $table->timestamps();

            $table->unique(['kind', 'instrument', 'source', 'granularity']);
            $table->index(['instrument', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('datasets');
    }
};
