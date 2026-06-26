<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Execution Stamping (MSC Phase 1, docs/MK-1_PHASE1_BUILD_PACKAGE.md §1).
 *
 * Records the market structure active at trade entry onto the execution so the Mirror
 * can later bucket outcomes by archetype. The one Phase-1 write that CANNOT be backfilled
 * for trades taken before the warehouse existed — hence forced into Phase 1.
 *
 * Additive, all-nullable, set-once enrichment OUTSIDE the replay path — the excursion
 * precedent. The raw levels (support/resistance/clarity/dte) are version-independent facts;
 * only entry_archetype is version-bound. entry_capture_id pins the immutable snapshot, so a
 * registry overhaul can re-derive the archetype from stored captures with no new market data.
 * entry_stamped_at is set only on success, leaving unstamped rows naturally retryable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('strategy_executions', function (Blueprint $table) {
            $table->string('entry_archetype')->nullable()->after('excursion_computed_at');
            $table->string('entry_archetype_version')->nullable()->after('entry_archetype');
            $table->decimal('entry_support', 16, 4)->nullable()->after('entry_archetype_version');
            $table->decimal('entry_resistance', 16, 4)->nullable()->after('entry_support');
            $table->decimal('entry_clarity', 5, 4)->nullable()->after('entry_resistance');
            $table->unsignedSmallInteger('entry_dte')->nullable()->after('entry_clarity');
            $table->foreignId('entry_capture_id')->nullable()->after('entry_dte')
                ->constrained('option_chain_captures')->nullOnDelete();
            $table->timestamp('entry_stamped_at')->nullable()->after('entry_capture_id');

            $table->index('entry_archetype'); // Mirror bucketing
        });
    }

    public function down(): void
    {
        Schema::table('strategy_executions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('entry_capture_id');
            $table->dropIndex(['entry_archetype']);
            $table->dropColumn([
                'entry_archetype', 'entry_archetype_version', 'entry_support',
                'entry_resistance', 'entry_clarity', 'entry_dte', 'entry_stamped_at',
            ]);
        });
    }
};
