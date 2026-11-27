<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\ControlCenter\ActiveCollectionCatalog;
use App\Domain\MarketData\Identity\Services\FuturesIdentityRegistrar;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Do the contracts roll by themselves, as the control panel defines? For the Feed Guard (owner 27 Nov 2026: "assign
 * this job to be watched by the Feed Guard"). Three facts, from the same owners the jobs use:
 *   registrar — market:seed-futures-identity ran today (weekdays, from 09:10 IST);
 *   futures   — every panel futures market has its nearest N contracts registered, quotable, mapped to a broker;
 *   options   — every option-chain policy collects as many expiries as the panel says (session open ≥ 10 min).
 */
final class ContractRollHealth
{
    public const LAST_RUN = 'futures-identity:last-run';

    public function __construct(
        private readonly FuturesIdentityRegistrar $registrar,
        private readonly ActiveCollectionCatalog $catalog,
        private readonly MarketSession $session,
    ) {}

    /** @return array{registrar: array<string, mixed>, futures: list<array<string, string>>, options: list<array<string, mixed>>} */
    public function snapshot(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('UTC');

        return ['registrar' => $this->registrarRun($now), 'futures' => $this->futures($now), 'options' => $this->options($now)];
    }

    private function registrarRun(CarbonImmutable $now): array
    {
        $ist = $now->setTimezone('Asia/Kolkata');
        $last = Cache::get(self::LAST_RUN);
        $lastDay = is_array($last) ? CarbonImmutable::parse($last['at'])->setTimezone('Asia/Kolkata')->toDateString() : null;
        $due = ! $ist->isWeekend() && $ist->format('H:i') >= '09:10';

        return ['last_run' => $last['at'] ?? null, 'missed' => $due && $lastDay !== $ist->toDateString()];
    }

    /** @return list<array<string, string>> */
    private function futures(CarbonImmutable $now): array
    {
        $n = (int) config('marketdata.futures.contracts', 3);
        $out = [];
        foreach ($this->registrar->specs() as $spec) {
            $product = DB::table('products as p')->join('exchanges as e', 'e.id', '=', 'p.exchange_id')
                ->where('e.code', $spec['venue'])->where('p.code', $spec['symbol'].'_FUT')->value('p.id');
            $collected = $product !== null && DB::table('collection_policies')->where('scope_type', 'product')->where('scope_id', $product)
                ->where('is_active', true)->whereIn('fact_type', ['bars', 'quotes'])->exists();
            if (! $collected) {
                continue;   // not collected on the panel: nothing to roll
            }
            foreach ($this->registrar->contractsFor($spec, $now, $n) as $row) {
                $expiry = substr((string) $row->expiry_date, 0, 10);
                $i = DB::table('instruments')->where('product_id', $product)->where('kind', 'future')->where('is_active', true)
                    ->whereDate('expiry_date', $expiry)->value('id');
                $why = match (true) {
                    $i === null => 'not registered',
                    ! DB::table('instrument_capabilities')->where('instrument_id', $i)->where('capability', 'quotes')->exists() => 'not declared for quotes',
                    ! DB::table('provider_instrument_map')->where('instrument_id', $i)->where('is_active', true)
                        ->whereIn('provider', ['smartapi', 'kotak', 'fyers'])->exists() => 'no broker token mapped',
                    default => null,
                };
                if ($why !== null) {
                    $out[] = ['market' => $spec['venue'].' '.$spec['symbol'], 'expiry' => $expiry, 'why' => $why];
                }
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function options(CarbonImmutable $now): array
    {
        $out = [];
        $since = $now->subMinutes(10)->format('Y-m-d H:i:s');
        foreach ($this->catalog->optionChainSpecs() as $spec) {
            $session = (string) ($spec['session'] ?? '');
            if (! $this->session->isOpen($session, $now) || ($this->session->minutesSinceOpen($session, $now) ?? 0) < 10) {
                continue;
            }
            $expected = ($spec['expiry_mode'] ?? 'next') === 'fixed'
                ? count(array_filter((array) ($spec['expiry_scopes'] ?? []), fn ($s) => ($s['date'] ?? '') >= $now->toDateString()))
                : max(1, (int) ($spec['expiry_count'] ?? 1));
            $have = DB::table('option_chain_captures')->where('underlying', $spec['name'])->where('captured_at', '>=', $since)
                ->where('source', '!=', 'bhavcopy')->distinct()->count('expiry_date');
            if ($have < $expected) {
                $out[] = ['underlying' => $spec['name'], 'session' => $session, 'have' => $have, 'expected' => $expected];
            }
        }

        return $out;
    }
}
