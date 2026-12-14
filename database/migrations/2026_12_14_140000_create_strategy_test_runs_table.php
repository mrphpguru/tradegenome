<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Strategy control panel (mockup 115, owner 14 Dec 2026): every "Test now" of a stored rule version, queued here by the
// owner, run by Sentinel's bench on the T40 and written back through `strategy:test-runs` (Sentinel never writes tables).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('strategy_test_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('strategy_version_id')->constrained('strategy_versions')->cascadeOnDelete();
            $table->string('market', 16);
            $table->string('second_market', 16)->nullable();
            $table->string('period', 16);                 // all | 3m | 6m | custom
            $table->string('kind', 16);                   // official (all data, once per version × market) | explore
            $table->date('from_date')->nullable();        // explore only; official runs use the bench's whole window
            $table->date('to_date')->nullable();
            $table->string('status', 16)->default('queued')->index();
            $table->json('result')->nullable();
            $table->text('error')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['strategy_version_id', 'market', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('strategy_test_runs');
    }
};
