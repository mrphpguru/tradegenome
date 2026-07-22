<?php

namespace App\Domain\Analyst\OptionsIntelligence\DTOs;

/**
 * The Capital Migration view for one session's last-hour window: both sides, the sampled time
 * columns, and the window labels. Answers one question — "where are option writers concentrating
 * their money right now, and how did they get there?" — from the option-chain captures already on
 * disk. Derive-on-read; no storage, no new capture.
 */
final class OiMigrationView
{
    /**
     * @param  list<array{label: string, isNow: bool}>  $cols  sampled checkpoints, oldest → now
     * @param  list<array{future: string, atm: string}>  $priceTrack  future price + ATM at each checkpoint
     */
    public function __construct(
        public readonly bool $hasData,
        public readonly string $underlying,
        public readonly ?string $expiry,
        public readonly string $windowLabel,
        public readonly string $nowLabel,
        public readonly array $cols,
        public readonly ?OiMigrationSide $call,
        public readonly ?OiMigrationSide $put,
        public readonly string $future = '—',   // current future price
        public readonly string $atm = '—',       // current ATM strike
        public readonly array $priceTrack = [],
        public readonly string $mode = 'intraday',   // intraday | daily (multi-day daily-close)
        public readonly ?string $windowNote = null,   // e.g. "showing all 62m captured" when a preset exceeds the data
        public readonly ?string $emptyReason = null,
        // OI unit chosen from the board's own magnitude ('L' lakhs / 'K' thousands / '' raw).
        // Index options carry millions of contracts, MCX commodities carry hundreds — a fixed
        // lakh divisor renders every GOLD cell as "0.0L".
        public readonly string $oiUnit = 'L',
    ) {}
}
