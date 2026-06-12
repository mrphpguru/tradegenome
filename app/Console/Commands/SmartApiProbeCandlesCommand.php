<?php

namespace App\Console\Commands;

use App\Domain\BrokerFeed\Providers\SmartApi\SmartApiClient;
use App\Domain\BrokerFeed\Providers\SmartApi\SmartApiConfig;
use App\Domain\BrokerFeed\Services\TotpGenerator;
use App\Domain\MarketData\Models\InstrumentMaster;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * Diagnostic: does the configured SmartAPI key have Historical Data (getCandleData)
 * access? Logs in via TOTP, requests a few daily candles for one liquid instrument,
 * and reports candles-returned vs the exact error. This is the gate for activating
 * MFE/MAE on live trades — read-only, no DB writes.
 */
class SmartApiProbeCandlesCommand extends Command
{
    protected $signature = 'smartapi:probe-candles
        {--symbol=RELIANCE-EQ : Instrument master trading symbol to probe}
        {--exchange=NSE : Exchange segment}
        {--interval=ONE_DAY : Candle interval}';

    protected $description = 'Probe SmartAPI getCandleData to verify Historical Data key access.';

    public function handle(SmartApiClient $client, SmartApiConfig $config, TotpGenerator $totp): int
    {
        $instrument = InstrumentMaster::query()
            ->where('exchange', $this->option('exchange'))
            ->where('symbol', $this->option('symbol'))
            ->first();

        if ($instrument === null) {
            $this->error("Instrument {$this->option('symbol')} ({$this->option('exchange')}) not found — run instruments:sync first.");

            return self::FAILURE;
        }

        $this->line("Logging in to SmartAPI…");
        try {
            // Historical Data is a separate SmartAPI app — the JWT must be minted with the
            // SAME key that getCandleData presents as X-PrivateKey, else "Invalid API Key".
            $login = $client->loginByPassword($totp->generate($config->totpSecret), $config->historicalKey());
        } catch (Throwable $e) {
            $this->error('Login failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $jwt = (string) ($login['jwtToken'] ?? '');
        if ($jwt === '') {
            $this->error('Login returned no jwtToken.');

            return self::FAILURE;
        }
        $this->info('Login OK.');

        $to = CarbonImmutable::now();
        $from = $to->subDays(10);
        $fmt = fn (CarbonImmutable $d, string $t) => $d->format('Y-m-d').' '.$t;

        $this->line("Requesting {$this->option('interval')} candles for {$instrument->symbol} (token {$instrument->instrument_token})…");

        try {
            $candles = $client->getCandleData(
                $jwt,
                (string) $instrument->exchange,
                (string) $instrument->instrument_token,
                (string) $this->option('interval'),
                $fmt($from, '09:15'),
                $fmt($to, '15:30'),
            );
        } catch (Throwable $e) {
            $this->error('getCandleData FAILED — '.$e->getMessage());
            $this->warn('If this is an access/key error, the key lacks the Historical Data tier.');

            return self::FAILURE;
        }

        $this->info('getCandleData OK — '.count($candles).' candle(s) returned.');
        if ($candles !== []) {
            $this->line('First: '.json_encode($candles[0]));
            $this->line('Last:  '.json_encode($candles[array_key_last($candles)]));
        }
        $this->info('✅ Historical Data access confirmed — MFE/MAE can go live via SmartApiMarketDataProvider.');

        return self::SUCCESS;
    }
}
