<?php

namespace App\Domain\MarketData\Time\Models;

use App\Domain\MarketData\Time\ContextMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * The platform-level research cursor — "which market instant are we examining?".
 *
 * Not to be confused with {@see \App\Domain\MarketData\Context\InstrumentContext}, which is the
 * Market Detail page's instrument/expiry/capture DTO. That one answers "which contract is this page
 * about"; this one answers "as of when". They were both called MarketContext until 2026-08-16.
 *
 * This model holds TIME ONLY. It never carries bars, quotes or boards: PointInTimeMarketData reads
 * the canonical stores at `cursor_utc`, and a copy of market data here would be the second
 * market-data path the architecture forbids.
 *
 * `mode` is immutable after creation by design — see ContextMode.
 */
class MarketContext extends Model
{
    protected $table = 'market_contexts';

    protected $fillable = ['mode', 'cursor_utc', 'universe', 'version'];

    protected $casts = [
        'mode' => ContextMode::class,
        'cursor_utc' => 'immutable_datetime',
        'version' => 'integer',
    ];

    /**
     * The instant this context is examining, always UTC.
     *
     * Read through this rather than the attribute so the timezone guarantee lives in one place —
     * a cursor that is UTC "by convention" is a cursor that is eventually IST by accident.
     */
    public function cursor(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->cursor_utc)->utc();
    }

    public function isReplay(): bool
    {
        return $this->mode === ContextMode::Replay;
    }
}
