<?php

use App\Domain\MarketData\Retention\StrikePartitions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * option_chain_strikes in month partitions (docs/TODO.md 6g; owner 22 Nov 2026 "do 1 to 3"). MySQL forbids foreign keys
 * on partitioned tables, so the strikes → captures key (ON DELETE CASCADE) goes; nothing deletes captures relying on it
 * (the server purge deletes strikes first, by design), and captures are always written before their strikes.
 * A rebuild of the whole table, once. The monthly roll (market:strikes-partition-roll) closes each month after.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql' || StrikePartitions::partitions() !== []) {
            return;
        }
        $fk = DB::selectOne('SELECT constraint_name AS name FROM information_schema.referential_constraints '
            .'WHERE constraint_schema = ? AND table_name = ?', [DB::getDatabaseName(), StrikePartitions::TABLE])?->name;
        if ($fk !== null) {
            Schema::table(StrikePartitions::TABLE, fn ($t) => $t->dropForeign($fk));
        }
        DB::statement('ALTER TABLE '.StrikePartitions::TABLE.' '.StrikePartitions::plan(StrikePartitions::monthStarts()));
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql' || StrikePartitions::partitions() === []) {
            return;
        }
        DB::statement('ALTER TABLE '.StrikePartitions::TABLE.' REMOVE PARTITIONING');
        Schema::table(StrikePartitions::TABLE, fn ($t) => $t->foreign('capture_id')->references('id')->on('option_chain_captures')->cascadeOnDelete());
    }
};
