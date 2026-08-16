<?php

namespace App\Domain\MarketData\Acquisition\Providers;

use App\Domain\BrokerFeed\Providers\Fyers\FyersSidecarClient;
use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\MarketData\Acquisition\Contracts\CandleAcquisition;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Provider\Routing\ReportsAuthState;
use App\Domain\MarketData\Provider\Routing\ReportsAvailability;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Fyers as a candle source.
 *
 * Deliberately unlike {@see SmartApiCandleAcquisition} in every provider-specific respect, which is
 * the point of the port:
 *
 *   - IDENTIFIER: an `EXCHANGE:SYMBOL` string (`NSE:BANKNIFTY26AUGFUT`, `MCX:CRUDEOIL26AUGFUT`,
 *     `NSE:NIFTY50-INDEX`), read from `provider_instrument_map.provider_symbol` — never a token,
 *     and never reconstructed here. Verified live 2026-08-06 across NSE index, NSE future,
 *     BSE future and MCX future.
 *   - GRANULARITY: minutes as a bare number ("1", "5"), with "D" for daily.
 *   - WINDOW: exchange-local calendar DATES, not instants.
 *   - TIME: the response carries a bare epoch, so no timezone conversion is needed on the way back.
 *   - AUTH: a sidecar-held token minted by unattended TOTP, refreshed out of band.
 *
 * None of that leaks past this class: the engine hands a canonical instrument and a UTC window, and
 * gets normalized UTC bars.
 */
final class FyersCandleAcquisition implements CandleAcquisition, ReportsAvailability, ReportsAuthState
{
    /** Canonical granularity → Fyers resolution. Absent = this source cannot serve it. */
    private const RESOLUTION = [
        'm1' => '1', 'm3' => '3', 'm5' => '5', 'm15' => '15', 'm30' => '30',
        'h1' => '60', 'h4' => '240', 'd1' => 'D',
    ];

    /**
     * Fyers windows are calendar dates in exchange-local time. Only the request boundary uses this;
     * the bars themselves come back as epochs and stay UTC.
     */
    private const REQUEST_TZ = 'Asia/Kolkata';

    public function __construct(private readonly FyersSidecarClient $client) {}

    public function provider(): string
    {
        return 'fyers';
    }

    public function supports(Instrument $instrument, Granularity $granularity): bool
    {
        return isset(self::RESOLUTION[$granularity->value])
            && $this->symbolFor($instrument) !== null;
    }

    public function fetch(Instrument $instrument, Granularity $granularity, TimeWindow $window): array
    {
        $symbol = $this->symbolFor($instrument);
        $resolution = self::RESOLUTION[$granularity->value] ?? null;
        if ($symbol === null || $resolution === null) {
            return [];
        }

        $response = $this->client->history(
            $symbol,
            $resolution,
            $window->from->setTimezone(self::REQUEST_TZ)->format('Y-m-d'),
            $window->to->setTimezone(self::REQUEST_TZ)->format('Y-m-d'),
        );

        $bars = [];
        foreach (($response['candles'] ?? []) as $row) {
            if (! is_array($row) || count($row) < 5) {
                continue;
            }

            $ts = CarbonImmutable::createFromTimestampUTC((int) $row[0]);

            // The request was whole days, so trim to the window the caller actually asked for —
            // otherwise a narrow sync would import the entire session around it.
            if ($ts->lessThan($window->from) || $ts->greaterThan($window->to)) {
                continue;
            }

            $bars[] = new Bar(
                ts: $ts,
                open: (float) $row[1],
                high: (float) $row[2],
                low: (float) $row[3],
                close: (float) $row[4],
                volume: isset($row[5]) && is_numeric($row[5]) && (float) $row[5] >= 0 ? (float) $row[5] : null,
                oi: null,   // not on the history response — the chain/quote path carries OI
            );
        }

        return $bars;
    }

    /**
     * Fyers tokens are minted daily by TOTP and cannot be refreshed (SEBI, 2026-04-01), so a lapsed
     * session is a real and recurring state worth reporting before a request is wasted on it.
     *
     * Uncertainty answers TRUE: if the sidecar cannot be reached to ask, that is not evidence the
     * provider is down, and removing a possibly-working source on a hunch is worse than trying it.
     */
    public function isAvailable(): bool
    {
        try {
            return (bool) ($this->client->status()['connected'] ?? true);
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * The reporting counterpart of isAvailable(). Where that must guess optimistically so routing
     * still tries, this is allowed to admit it could not ask — so an unreachable sidecar reads as
     * UNKNOWN rather than being displayed as a verified OK.
     */
    public function authState(): string
    {
        try {
            return ($this->client->status()['connected'] ?? false) ? 'OK' : 'FAILED';
        } catch (\Throwable) {
            return 'UNKNOWN';
        }
    }

    private function symbolFor(Instrument $instrument): ?string
    {
        $symbol = DB::table('provider_instrument_map')
            ->where('instrument_id', $instrument->id)
            ->where('provider', $this->provider())
            ->where('is_active', true)
            ->value('provider_symbol');

        return is_string($symbol) && $symbol !== '' ? $symbol : null;
    }
}
