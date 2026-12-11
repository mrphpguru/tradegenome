<?php

namespace App\Domain\PublicLab\DTOs;

use Carbon\CarbonImmutable;

/** One public strategy page (strategy/<id>__<market>.json, contract v1; v2 and v3 only add fields). */
final readonly class LabStrategyPage
{
    /**
     * @param  list<array{step: string, text: string}>  $rules
     * @param  list<array{period: mixed, result: mixed}>  $evidence
     * @param  list<LabTrade>  $paperTrades
     * @param  list<LabTrade>  $backtestTrades  v3: every backtest trade before the lag, oldest first
     */
    public function __construct(
        public string $id,
        public string $version,
        public string $name,
        public string $idea,
        public ?string $timeframe,
        public string $status,
        public string $marketKey,
        public string $marketName,
        public string $venue,
        public ?array $source,
        public array $rules,
        public array $evidence,
        public LabStats $backtest,
        public LabStats $paper,
        public ?CarbonImmutable $paperSince,
        public CarbonImmutable $shownUntil,
        public array $paperTrades,
        public LabTag $tag,
        public CarbonImmutable $publishedAt,
        public ?array $verdict = null,
        public ?float $randomBeatenPct = null,
        public ?string $randomNote = null,
        public array $otherMarkets = [],
        public ?array $equityCurve = null,
        public array $versions = [],
        public ?array $stillFailsIf = null,
        public ?array $tryIt = null,
        public ?CarbonImmutable $nextSession = null,
        public array $backtestTrades = [],
    ) {}

    public static function fromArray(array $a): self
    {
        $p = $a['paper'] ?? [];

        return new self(
            (string) $a['id'],
            (string) $a['version'],
            (string) $a['name'],
            (string) ($a['idea'] ?? ''),
            $a['timeframe'] ?? null,
            (string) ($a['status'] ?? ''),
            (string) $a['market']['key'],
            (string) $a['market']['name'],
            (string) $a['market']['venue'],
            $a['source'] ?? null,
            array_values(array_map(fn ($r) => ['step' => (string) ($r['step'] ?? ''), 'text' => (string) ($r['text'] ?? ''), 'at' => $r['at'] ?? null], $a['rules'] ?? [])),
            array_values($a['evidence'] ?? []),
            LabStats::fromArray($a['backtest'] ?? null),
            LabStats::fromArray($p['stats'] ?? null),
            isset($p['since_ms']) ? CarbonImmutable::createFromTimestampMs((int) $p['since_ms'], 'UTC') : null,
            CarbonImmutable::createFromTimestampMs((int) ($p['shown_until_ms'] ?? 0), 'UTC'),
            array_values(array_map(LabTrade::fromArray(...), $p['trades'] ?? [])),
            LabTag::fromArray($a['tag']),
            CarbonImmutable::createFromTimestampMs((int) $a['published_ms'], 'UTC'),
            $a['verdict'] ?? null,
            isset($a['random_beaten_pct']) ? (float) $a['random_beaten_pct'] : null,
            $a['random_note'] ?? null,
            array_values($a['other_markets'] ?? []),
            $a['equity_curve'] ?? null,
            array_values($a['versions'] ?? []),
            $a['still_fails_if'] ?? null,
            $a['try_it'] ?? null,
            isset($a['next_session_ms']) ? CarbonImmutable::createFromTimestampMs((int) $a['next_session_ms'], 'UTC') : null,
            array_values(array_map(LabTrade::fromArray(...), array_filter($a['backtest_trades'] ?? [], fn ($t) => isset($t['entry_ms'])))),
        );
    }

    /** The DS-1 badge tone of a verdict code (contract v2): a past fact, coloured by sign only. */
    public static function tone(?string $code): string
    {
        return match ($code) {
            'held_up', 'gained_in_test' => 'yes',
            'did_not_hold_up', 'lost_in_test' => 'no',
            default => 'only',
        };
    }

    /** A YouTube link to the moment a rule step comes from ("4:12" → &t=252s); other sources link as they are. */
    public function sourceAt(?string $at): ?string
    {
        $url = $this->source['url'] ?? null;
        if (! $url || ! $at || ! preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $at, $m)) {
            return $url;
        }
        $secs = isset($m[3]) ? $m[1] * 3600 + $m[2] * 60 + $m[3] : $m[1] * 60 + $m[2];

        return str_contains($url, 'youtu') ? $url.(str_contains($url, '?') ? '&' : '?').'t='.$secs.'s' : $url;
    }

    /** The trade (paper or backtest) whose replay the publisher wrote for this entry time; null when none is public. */
    public function replayable(int $entryMs): ?LabTrade
    {
        foreach ([...$this->paperTrades, ...$this->backtestTrades] as $t) {
            if ($t->replay !== null && $t->entryMs() === $entryMs) {
                return $t;
            }
        }

        return null;
    }

    /** @return list<LabTrade> every trade with a public replay, paper first */
    public function replayableTrades(): array
    {
        return array_values(array_filter([...$this->paperTrades, ...$this->backtestTrades], fn ($t) => $t->replay !== null));
    }

    public function key(): string
    {
        return $this->id.'__'.$this->marketKey;
    }
}
