<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Data repair — one asset per symbol.
 *
 * An Asset is the GLOBAL economic thing: there is one NIFTY, whatever it trades as and wherever.
 * The table enforced that with UNIQUE(symbol, asset_class), which only holds if everyone agrees on
 * the vocabulary — and two generations of code did not. The pre-existing identity plane classified
 * indices as `index`; the slice-01 seed used `index_basket`. The unique key saw those as different
 * assets, so NIFTY and BANKNIFTY each became two rows, and the control centre correctly showed
 * TG-A-000002 and TG-A-000023 as separate NIFTY Bank entries.
 *
 * The vocabulary is standardised on `index`: it was already in the data, it is the conventional
 * term, and the distinction `index_basket` was invented to carry — economic concept versus
 * tradeable thing — is now carried properly by `Instrument.kind`, so the asset class does not need
 * to encode it.
 *
 * This merges rather than deletes: children are repointed to the surviving row first, so no product
 * or instrument is orphaned. The survivor is the LOWEST id — the older row, which other data is
 * more likely to reference.
 *
 * Idempotent: with the vocabulary aligned there is nothing to merge on a re-run.
 */
return new class extends Migration
{
    /** Every table that points at an asset. */
    private const REFERENCES = ['products', 'instruments', 'instrument_assets'];

    public function up(): void
    {
        // 1 · Align the vocabulary, unless doing so would itself collide.
        foreach (DB::table('underlyings')->where('asset_class', 'index_basket')->get() as $row) {
            $collides = DB::table('underlyings')
                ->where('symbol', $row->symbol)->where('asset_class', 'index')->exists();

            if (! $collides) {
                DB::table('underlyings')->where('id', $row->id)->update(['asset_class' => 'index']);
            }
        }

        // 2 · Merge whatever remains duplicated by symbol.
        $duplicates = DB::table('underlyings')
            ->select('symbol')
            ->groupBy('symbol')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('symbol');

        foreach ($duplicates as $symbol) {
            $ids = DB::table('underlyings')->where('symbol', $symbol)->orderBy('id')->pluck('id');
            $survivor = $ids->first();
            $merged = $ids->slice(1);

            foreach ($merged as $duplicateId) {
                foreach (self::REFERENCES as $table) {
                    DB::table($table)->where('underlying_id', $duplicateId)
                        ->update(['underlying_id' => $survivor]);
                }
            }

            DB::table('underlyings')->whereIn('id', $merged)->delete();

            // The survivor may have been the row using the old vocabulary.
            DB::table('underlyings')->where('id', $survivor)
                ->where('asset_class', 'index_basket')->update(['asset_class' => 'index']);
        }
    }

    /**
     * Not reversible. Re-splitting one asset into two would have to invent which children belonged
     * to which, and the split was the defect — recreating it deliberately is worse than leaving the
     * corrected state in place.
     */
    public function down(): void {}
};
