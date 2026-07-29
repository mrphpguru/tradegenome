<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Retire `continuous_future` as an INSTRUMENT kind.
 *
 * A continuous series is not a thing that exists in a market. No exchange lists it, no broker
 * quotes it, and it has no identity in any scrip master — which is precisely why the earlier P1
 * bootstrap had to give it the FRONT CONTRACT'S token to make it fetchable
 * (MCX_FUT|CRUDEOIL|continuous held smartapi 560977 = CRUDEOIL19AUG26FUT).
 *
 * That borrowing is not cosmetic. The series is fetched with whatever token is front TODAY, so when
 * August expires and September takes over, the same "instrument" silently starts returning a
 * different contract's prices and the series steps by the inter-contract spread with nothing
 * back-adjusting it. A backtest spanning a roll inherits a gap that never occurred in any tradeable
 * market. This is the defect behind the frozen model's rule that front month is a ROLE, not an
 * instrument.
 *
 * MCX carries no spot and no index — CRUDEOIL, NATURALGAS, GOLD and SILVER exist only as dated
 * contracts — so the continuous row was standing in for "the canonical commodity price series". The
 * dated contracts plus FrontMonthResolver answer that correctly and as-of any date.
 *
 * A continuous SERIES is still wanted eventually, for backtests longer than a contract's life. When
 * it returns it is a DERIVED projection (`market_candles.contract_expiry = 'front'`) built from
 * dated contracts under an explicit, re-derivable roll rule — per MARKET_DATA_POLICY §1 and §9 —
 * never an instrument, and never holding a token.
 *
 * DEACTIVATED, NOT DELETED: ~24k existing candles reference these rows by instrument_id. Those are
 * real observations of real contracts, merely mislabelled as one continuous thing, and deleting the
 * parent would orphan them. The token is released so its rightful owner — the dated contract — can
 * claim it.
 */
return new class extends Migration
{
    public function up(): void
    {
        $continuous = DB::table('instruments')->where('kind', 'continuous_future')->pluck('id');

        if ($continuous->isEmpty()) {
            return;
        }

        // Release the borrowed tokens first, so a re-seed can map them to the dated contracts.
        DB::table('provider_instrument_map')->whereIn('instrument_id', $continuous)->delete();

        DB::table('instruments')->whereIn('id', $continuous)->update([
            'is_active' => false,
            'updated_at' => now(),
        ]);
    }

    /**
     * Not reversible. Re-activating would restore rows that cannot be fetched without borrowing a
     * contract's token again — recreating the defect deliberately.
     */
    public function down(): void {}
};
