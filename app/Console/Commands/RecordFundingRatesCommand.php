<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Acquisition\Services\FundingRateRecorder;
use Illuminate\Console\Command;

/** Every CoinDCX perpetual's funding rate into market_funding_rates (crypto plan C2). Scheduled every 15 minutes. */
class RecordFundingRatesCommand extends Command
{
    protected $signature = 'market:funding-rates';

    protected $description = 'Record the funding rate of every CoinDCX perpetual we collect.';

    public function handle(FundingRateRecorder $recorder): int
    {
        try {
            $r = $recorder->record();
        } catch (\Throwable $e) {
            $this->error('market:funding-rates: '.$e->getMessage());

            return self::FAILURE;
        }
        $this->line(sprintf('market:funding-rates: %d pairs recorded%s', $r['recorded'],
            $r['missing'] === [] ? '' : '; no funding rate for '.implode(', ', $r['missing'])));

        return count($r['missing']) < $r['pairs'] ? self::SUCCESS : self::FAILURE;  // fails only when no pair had a rate
    }
}
