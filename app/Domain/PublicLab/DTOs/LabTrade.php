<?php

namespace App\Domain\PublicLab\DTOs;

use Carbon\CarbonImmutable;

/** One closed paper or backtest trade, already past its venue's public lag. Prices are exact decimal text (contract v1). */
final readonly class LabTrade
{
    public function __construct(
        public CarbonImmutable $entryAt,
        public CarbonImmutable $exitAt,
        public string $side,
        public ?string $entry,
        public ?string $stop,
        public ?string $target,
        public ?string $exit,
        public string $result,
        public ?float $r,
        public ?string $replay,
        public ?array $whatIf = null,
    ) {}

    public static function fromArray(array $a): self
    {
        return new self(
            CarbonImmutable::createFromTimestampMs((int) $a['entry_ms'], 'UTC'),
            CarbonImmutable::createFromTimestampMs((int) $a['exit_ms'], 'UTC'),
            (string) $a['side'],
            $a['entry'] ?? null,
            $a['stop'] ?? null,
            $a['target'] ?? null,
            $a['exit'] ?? null,
            (string) $a['result'],
            isset($a['r']) ? (float) $a['r'] : null,
            $a['replay'] ?? null,
            $a['what_if_1'] ?? null,
        );
    }

    public function entryMs(): int
    {
        return (int) $this->entryAt->getTimestampMs();
    }
}
