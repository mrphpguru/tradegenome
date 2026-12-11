<?php

namespace App\Domain\PublicLab\DTOs;

use Carbon\CarbonImmutable;

/** One public strategy page (strategy/<id>__<market>.json, contract v1). */
final readonly class LabStrategyPage
{
    /**
     * @param  list<array{step: string, text: string}>  $rules
     * @param  list<array{period: mixed, result: mixed}>  $evidence
     * @param  list<LabTrade>  $paperTrades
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
            array_values(array_map(fn ($r) => ['step' => (string) ($r['step'] ?? ''), 'text' => (string) ($r['text'] ?? '')], $a['rules'] ?? [])),
            array_values($a['evidence'] ?? []),
            LabStats::fromArray($a['backtest'] ?? null),
            LabStats::fromArray($p['stats'] ?? null),
            isset($p['since_ms']) ? CarbonImmutable::createFromTimestampMs((int) $p['since_ms'], 'UTC') : null,
            CarbonImmutable::createFromTimestampMs((int) ($p['shown_until_ms'] ?? 0), 'UTC'),
            array_values(array_map(LabTrade::fromArray(...), $p['trades'] ?? [])),
            LabTag::fromArray($a['tag']),
            CarbonImmutable::createFromTimestampMs((int) $a['published_ms'], 'UTC'),
        );
    }

    public function key(): string
    {
        return $this->id.'__'.$this->marketKey;
    }
}
