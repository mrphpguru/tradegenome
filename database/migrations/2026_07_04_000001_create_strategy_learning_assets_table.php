<?php

use App\Domain\Validation\Models\StrategyDefinition;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Strategy Learning Assets (Strategy Library V2 — "Learn this strategy"). Admin-authored
 * educational media attached to a house catalog entry: TradingView screenshots, winning/losing
 * trade examples, video walkthroughs, downloadable files. Its own aggregate, never metadata_json.
 * Files live on a Storage disk (S3-ready via the `disk` column); the row stores only metadata.
 * Separate from Evidence (user-owned private trade proof) — different ownership + policy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('strategy_learning_assets', function (Blueprint $table) {
            $table->id();
            $table->foreignIdFor(StrategyDefinition::class)->constrained()->cascadeOnDelete();

            $table->string('type');       // MediaType — how it renders (image / video / youtube / file)
            $table->string('section');    // LearningSection — where it teaches (setup / winning_trades / …)

            // Uploaded file (null for an embed) — disk makes S3 migration a config change.
            $table->string('disk')->nullable();
            $table->string('path')->nullable();
            $table->string('original_name')->nullable();
            $table->string('mime_type')->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();

            // Embed / external resource (null for an uploaded file).
            $table->string('url', 1024)->nullable();

            $table->string('title')->nullable();
            $table->text('caption')->nullable();
            $table->string('alt')->nullable();

            $table->unsignedInteger('display_order')->default(0);
            $table->boolean('published')->default(true);

            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['strategy_definition_id', 'section', 'display_order'], 'sla_strategy_section_order_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('strategy_learning_assets');
    }
};
