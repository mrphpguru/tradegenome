<?php

namespace App\Domain\AutoTrade\Support;

use App\Domain\AutoTrade\Models\AutoTradeChange;
use App\Domain\AutoTrade\Services\AutoTradeChangeService;
use Illuminate\Support\Collection;

/**
 * The one answer to "is auto trading on?" (owner 27 Nov: "not able to understand what is the status"): from the panel's
 * settings in force, Sentinel's own state (STOP file, the auto job's heartbeat) and the waiting changes.
 * Plain words, one state: stopped > off > dry > live. Order sending is not built yet (doc 99), and it says so.
 */
final class AutoTradeStatus
{
    public const JOB_STALE_S = 120;

    public function __construct(private readonly AutoTradeChangeText $text) {}

    /**
     * @param  array  $effective  AutoTradeSettings::effective()
     * @param  array{stopped: ?array, status: ?array, age_s: ?int}  $sentinel  SentinelAutoState::read()
     * @param  Collection<int, AutoTradeChange>  $pending
     * @param  callable(string, string): string  $label
     * @return array{state: string, title: string, line: string, facts: list<array{0: string, 1: string}>, warning: ?string}
     */
    public function summary(array $effective, array $sentinel, Collection $pending, callable $label): array
    {
        $master = (string) ($effective['account']['master'] ?? 'off');
        $stop = $sentinel['stopped'] ?? null;
        $ist = static fn ($t) => $t->setTimezone(AutoTradeChangeService::WAIT_TZ)->format('j M H:i').' IST';

        [$state, $title, $line] = match (true) {
            $stop !== null => ['stopped', 'Auto trading is STOPPED',
                'The kill switch is on (by '.($stop['by'] ?? 'unknown').'). Sentinel cannot plan or send anything until it is cleared on the T40.'],
            $master === 'dry' => ['dry', 'Auto trading is in DRY RUN',
                'Sentinel checks each signal and writes down the order it would send. Nothing is sent to CoinDCX.'],
            $master === 'live' => ['live', 'Auto trading is set to LIVE',
                'Sending orders is not built yet, so nothing is sent to CoinDCX.'],
            default => ['off', 'Auto trading is OFF',
                'Sentinel places no trades. Your strategies send their alerts as before.'],
        };

        $oneClick = [];
        foreach ($effective['strategies'] ?? [] as $id => $s) {
            foreach ($s['modes'] ?? [] as $market => $wallets) {
                foreach ($wallets as $wallet => $mode) {
                    if (! in_array($mode, ['off', 'paper'], true)) {
                        $oneClick[] = $label(RuleCatalog::SCOPE_MODE, RuleCatalog::modeKey($id, $market, $wallet))
                            .' ('.(RuleCatalog::MODES[$mode] ?? $mode).')';
                    }
                }
            }
        }
        $first = $pending->sortBy('effective_at')->first();

        $facts = [
            ['Orders sent to CoinDCX', 'None. Sending is not built yet.'],
            ['Strategies that may trade', $oneClick === [] ? 'None. Every strategy is on Paper.' : implode(' · ', $oneClick)],
            ['Waiting changes', match ($pending->count()) {
                0 => 'None',
                1 => $this->text->line($first).' · takes effect '.$ist($first->effective_at),
                default => $pending->count().' changes · the first takes effect '.$ist($first->effective_at),
            }],
        ];

        $warning = null;
        $age = $sentinel['age_s'] ?? null;
        if ($stop === null && $master !== 'off' && ($sentinel['status'] === null || $age === null || $age > self::JOB_STALE_S)) {
            $warning = 'The Sentinel auto job is not answering'.($age !== null ? ' (last seen '.intdiv($age, 60).' min ago)' : '').'. It cannot trade while it is down.';
        }

        return ['state' => $state, 'title' => $title, 'line' => $line, 'facts' => $facts, 'warning' => $warning];
    }
}
