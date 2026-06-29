<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Market Data Platform · P1 (Provider context). The provider registry. For P1 it records
 * identity + priority + health; capabilities and rate-limits are JSON here for now and get
 * promoted to their own tables at P4 when multi-provider ROUTING actually consumes them
 * (CTO refinement: context boundary now, table sprawl when earned). See P1_PLAN.md §A.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('providers', function (Blueprint $table) {
            $table->id();
            $table->string('key', 32)->unique();          // smartapi | kotak | bhavcopy | ...
            $table->string('name', 64);
            $table->json('capabilities_json')->nullable(); // {historical_candle:[NSE,MCX], quote:..., stream:...}
            $table->unsignedInteger('priority')->default(100); // lower = preferred
            $table->json('rate_limit_json')->nullable();
            $table->boolean('enabled')->default(true);
            $table->string('status', 24)->nullable();      // healthy | degraded | down
            $table->timestamp('last_health_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('providers');
    }
};
