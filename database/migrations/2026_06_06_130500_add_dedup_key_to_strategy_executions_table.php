<?php

use App\Domain\BrokerImport\Services\ImportDedupChecker;
use App\Domain\Execution\Models\StrategyExecution;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('strategy_executions', function (Blueprint $table) {
            // Content fingerprint for imported positions (null for native
            // captures). Lets the same trade never be imported twice.
            $table->string('dedup_key', 64)->nullable()->after('imported_from');
        });

        // Backfill keys for already-imported Positions executions. Where two
        // existing rows would collide (i.e. the same file was imported twice
        // before this guard existed), only the first keeps a key — the rest
        // stay null so the unique index can still be created. This blocks NEW
        // duplicates without disturbing the duplicates already on disk.
        $seen = [];
        StrategyExecution::query()
            ->where('imported_from', 'kotak_neo_positions')
            ->whereNotNull('opened_at')
            ->orderBy('id')
            ->chunkById(500, function ($rows) use (&$seen) {
                foreach ($rows as $row) {
                    $tradingDate = CarbonImmutable::parse($row->opened_at)->setTimezone('Asia/Kolkata');
                    $key = ImportDedupChecker::key((string) $row->symbol, $tradingDate);
                    $composite = $row->user_id.'|'.$key;

                    if (isset($seen[$composite])) {
                        continue;
                    }
                    $seen[$composite] = true;

                    $row->forceFill(['dedup_key' => $key])->saveQuietly();
                }
            });

        Schema::table('strategy_executions', function (Blueprint $table) {
            // Multiple NULLs are allowed in a unique index (MySQL + SQLite),
            // so native captures and the tolerated old duplicates coexist.
            $table->unique(['user_id', 'dedup_key']);
        });
    }

    public function down(): void
    {
        Schema::table('strategy_executions', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'dedup_key']);
            $table->dropColumn('dedup_key');
        });
    }
};
