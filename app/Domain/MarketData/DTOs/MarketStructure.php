<?php

namespace App\Domain\MarketData\DTOs;

/**
 * One-glance market-structure read for the top panel: opening vs current ATM and the
 * shift, the call/put wall migrations, PCR change, and a classification.
 */
final readonly class MarketStructure
{
    public const CLASSIFICATIONS = [
        'Bullish Expansion', 'Bearish Expansion',
        'Bullish Compression', 'Bearish Compression',
        'Range Bound', 'Neutral',
    ];

    public function __construct(
        public string $classification,
        public ?float $openAtm,
        public ?float $curAtm,
        public ?float $atmShift,
        public WallMigration $callWall,
        public WallMigration $putWall,
        public ?float $pcrOpen,
        public ?float $pcrCur,
        public ?float $pcrChange,
    ) {}
}
