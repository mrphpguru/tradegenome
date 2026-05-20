<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seed_provenance', function (Blueprint $table) {
            $table->id();

            $table->string('entity_type', 64);
            $table->unsignedBigInteger('entity_id');

            $table->string('seed_source', 64);
            $table->string('seed_persona', 64)->nullable();
            $table->string('seed_scenario', 96);
            $table->string('seed_version', 16);

            $table->json('payload')->nullable();

            $table->timestamp('seeded_at');
            $table->timestamps();

            $table->unique(['entity_type', 'entity_id']);
            $table->index(['seed_persona', 'seed_scenario']);
            $table->index('seed_scenario');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seed_provenance');
    }
};
