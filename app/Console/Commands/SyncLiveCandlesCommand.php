<?php

namespace App\Console\Commands;

use App\Domain\BrokerFeed\Providers\SmartApi\SmartApiClient;
use App\Domain\BrokerFeed\Providers\SmartApi\SmartApiConfig;
use App\Domain\BrokerFeed\Services\TotpGenerator;
use App\Domain\Dataset\Models\MarketCandle;
use App\Domain\MarketData\Acquisition\Services\LegacyCandleWriteGuard;
use App\Domain\MarketData\Models\InstrumentMaster;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Near-live 1-min candle sync for the watch instruments (the interim candle source until the Neo-WS
 * live pipeline / Step 4 ships). Pulls SmartAPI historical ONE_MINUTE candles into market_candles,
 * idempotently, with retry/backoff for the SmartAPI rate-limit (403). Scheduled every ~5 min during
 * market hours, so candles are 1-min granularity and at most ~5 min stale.
 *
 * Token map verified live 2026-07-08: NSE/BSE indices need the 9-digit index token (99926000 etc.),
 * NOT the short token; MCX commodities use the nearest-expiry (front-month) future token, re-resolved
 * each run so a contract roll is automatic. INDIAVIX added 2026-07-28 (MF-22) — same shape as the
 * other NSE indices, no new mechanism needed.
 */
final class SyncLiveCandlesCommand extends Command
{
    protected $signature = 'candles:sync-live {--minutes=25 : trailing window when no --from} {--from=} {--to=}';

    protected $description = 'Sync near-live 1-min candles for the watch instruments from SmartAPI into market_candles.';

    /** name => [smartapi_exchange, token|FRONT, market_candles.segment, market_candles.contract_expiry] */
    private const INSTRUMENTS = [
        'NIFTY'      => ['NSE', '99926000', 'nse_idx', ''],
        'BANKNIFTY'  => ['NSE', '99926009', 'nse_idx', ''],
        'FINNIFTY'   => ['NSE', '99926037', 'nse_idx', ''],
        'MIDCPNIFTY' => ['NSE', '99926074', 'nse_idx', ''],
        'SENSEX'     => ['BSE', '99919000', 'bse_idx', ''],
        // MF-22 (Phase 0, docs/audit/2026-07-27-market-data-warehouse-audit.md) — India VIX is a
        // quotable index, same shape as the others above; token verified against instrument_master
        // (source=smartapi, instrument_type=AMXIDX) 2026-07-28. No data existed for it anywhere in
        // the platform before this.
        'INDIAVIX'   => ['NSE', '99926017', 'nse_idx', ''],
        'CRUDEOIL'   => ['MCX', 'FRONT', 'mcx_fo', 'front'],
        'NATURALGAS' => ['MCX', 'FRONT', 'mcx_fo', 'front'],
        'GOLD'       => ['MCX', 'FRONT', 'mcx_fo', 'front'],
        'SILVER'     => ['MCX', 'FRONT', 'mcx_fo', 'front'],
    ];

    public function handle(SmartApiClient $client, SmartApiConfig $config, TotpGenerator $totp): int
    {
        try {
            $login = $client->loginByPassword($totp->generate($config->totpSecret), $config->historicalKey());
            $jwt = (string) ($login['jwtToken'] ?? '');
        } catch (\Throwable $e) {
            $this->error('SmartAPI login failed: '.$e->getMessage());

            return self::FAILURE;
        }
        if ($jwt === '') {
            $this->error('SmartAPI login returned no jwtToken.');

            return self::FAILURE;
        }

        [$from, $to] = $this->window();
        $newTotal = 0;

        foreach (self::INSTRUMENTS as $name => [$exchange, $tokenSpec, $segment, $contract]) {
            $token = $tokenSpec === 'FRONT' ? $this->frontMonthToken($name) : $tokenSpec;
            if ($token === null) {
                $this->warn(sprintf('%-11s no front-month token — skipped', $name));

                continue;
            }
            $rows = $this->fetchWithRetry($client, $jwt, $exchange, $token, $from, $to);
            $new = $this->persist($name, $segment, $contract, $rows);
            $newTotal += $new;
            $this->line(sprintf('%-11s %4d candles (%d new)', $name, count($rows), $new));
            usleep(700_000); // stay under the SmartAPI historical rate limit
        }

        $this->info("candles:sync-live done — {$newTotal} new candle(s) [{$from} → {$to}]");

        return self::SUCCESS;
    }

    /** @return array{0:string,1:string} */
    private function window(): array
    {
        if ($this->option('from')) {
            return [(string) $this->option('from'), (string) ($this->option('to') ?: CarbonImmutable::now('Asia/Kolkata')->format('Y-m-d H:i'))];
        }
        $now = CarbonImmutable::now('Asia/Kolkata');

        return [$now->subMinutes((int) $this->option('minutes'))->format('Y-m-d H:i'), $now->format('Y-m-d H:i')];
    }

    private function frontMonthToken(string $name): ?string
    {
        $token = InstrumentMaster::query()
            ->where('source', 'smartapi')->where('exchange', 'MCX')->where('name', $name)
            ->where('instrument_type', 'FUTCOM')->whereDate('expiry_date', '>=', now()->toDateString())
            ->orderBy('expiry_date')->value('instrument_token');

        return $token !== null ? (string) $token : null;
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    private function fetchWithRetry(SmartApiClient $client, string $jwt, string $exchange, string $token, string $from, string $to): array
    {
        for ($attempt = 0; $attempt < 4; $attempt++) {
            try {
                return $client->getCandleData($jwt, $exchange, $token, 'ONE_MINUTE', $from, $to);
            } catch (\Throwable $e) {
                if ($attempt === 3) {
                    $this->warn('  fetch failed after retries: '.$e->getMessage());

                    return [];
                }
                sleep(3); // SmartAPI rate-limit (403) backoff
            }
        }

        return [];
    }

    /**
     * @param  array<int, array<int, mixed>>  $rows
     */
    private function persist(string $name, string $segment, string $contract, array $rows): int
    {
        LegacyCandleWriteGuard::check('SyncLiveCandlesCommand');

        $new = 0;
        foreach ($rows as $r) {
            if (! is_array($r) || count($r) < 5) {
                continue;
            }
            // Phase 1 (F2) — SmartAPI returns ISO8601 with an explicit +05:30 offset; the match
            // value below is left exactly as before (legacy IST-labeled `ts`, unchanged) — only
            // ->utc() on a derived copy is new, for the additive `ts_utc` column.
            $rawTs = CarbonImmutable::parse((string) $r[0]);
            $candle = MarketCandle::updateOrCreate(
                [
                    'instrument' => $name, 'granularity' => 'm1', 'source' => 'smartapi_historical',
                    'contract_expiry' => $contract, 'ts' => $rawTs,
                ],
                [
                    'segment' => $segment,
                    'open' => (string) $r[1], 'high' => (string) $r[2], 'low' => (string) $r[3], 'close' => (string) $r[4],
                    'volume' => isset($r[5]) && is_numeric($r[5]) ? (int) $r[5] : null,
                    'oi' => null,
                    'ts_utc' => $rawTs->utc(),
                ],
            );
            if ($candle->wasRecentlyCreated) {
                $new++;
            }
        }

        return $new;
    }
}
