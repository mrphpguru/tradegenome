<?php

namespace App\Domain\Account\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

/**
 * Every open position, per wallet, with its live P&L and CoinDCX's USDT → INR rate — read from Sentinel's engine
 * service (GET /api/portfolio on Sentinel home, address from the one app map; ACC-1 extras, mockup 94). Sentinel owns
 * the live positions and prices (account/live.py); the journal only shows them. Read-only; a failure is reported,
 * never a guess.
 */
final class OpenPositionsReader
{
    private const TIMEOUT_SECONDS = 4;

    /**
     * @return array{ok: bool, error: ?string, rate: ?string, checkedAt: ?CarbonImmutable, totalInr: ?string,
     *               positions: list<array{market: string, wallet: string, side: string, qty: string, entry: ?string,
     *               pnlInr: ?string, pnlUsdt: ?string, r: ?string}>}
     */
    public function read(): array
    {
        $map = (array) config('app_map');
        $port = $map['services']['sentinel']['port'] ?? null;
        $empty = ['ok' => false, 'rate' => null, 'checkedAt' => null, 'totalInr' => null, 'positions' => []];
        if ($port === null) {
            return $empty + ['error' => 'Sentinel is not in the app map'];
        }
        try {
            $data = Http::timeout(self::TIMEOUT_SECONDS)->get(sprintf('http://%s:%d/api/portfolio', $map['local_host'] ?? '127.0.0.1', $port))
                ->throw()->json();
        } catch (\Throwable) {
            return $empty + ['error' => 'Sentinel is not answering, so open positions are not shown'];
        }
        if (! ($data['enabled'] ?? false)) {
            return $empty + ['error' => (string) ($data['reason'] ?? 'Sentinel has no CoinDCX account connected')];
        }

        return [
            'ok' => true,
            'error' => $data['error'] ?? null,
            'rate' => $data['rate'] ?? null,
            'checkedAt' => isset($data['checked_ms']) ? CarbonImmutable::createFromTimestampMs((int) $data['checked_ms']) : null,
            'totalInr' => $data['total_inr'] ?? null,
            'positions' => array_map(fn (array $p) => [
                'market' => (string) $p['market'], 'wallet' => (string) ($p['margin'] ?? 'INR'), 'side' => (string) $p['side'],
                'qty' => (string) $p['qty'], 'entry' => $p['entry'] ?? null, 'pnlInr' => $p['pnl_inr'] ?? null,
                'pnlUsdt' => $p['pnl_usdt'] ?? null, 'r' => $this->r($p),
            ], $data['positions'] ?? []),
        ];
    }

    /** Open P&L in R: P&L ÷ what the stop-loss would lose (null without a stop-loss). Truncated, as the ledger. */
    private function r(array $p): ?string
    {
        $risk = $p['at_sl_usdt'] ?? null;
        if ($risk === null || $p['pnl_usdt'] === null || bccomp((string) $risk, '0', 8) === 0) {
            return null;
        }

        return bcdiv((string) $p['pnl_usdt'], bcmul((string) $risk, '-1', 8), 2);
    }
}
