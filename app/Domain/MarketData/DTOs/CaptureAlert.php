<?php

namespace App\Domain\MarketData\DTOs;

/**
 * One intraday capture-continuity problem for an open market: a feed that has gone stale,
 * is failing, or has never produced a live board. Severity is 'critical' for instruments
 * with no EOD bhavcopy safety net (MCX) — a missed slot there is lost for good.
 */
final readonly class CaptureAlert
{
    public function __construct(
        public string $underlying,
        public string $segment,
        public string $severity,    // 'critical' | 'warning'
        public string $reason,      // 'no_capture' | 'stale' | 'failed'
        public ?int $ageMinutes,
        public ?string $lastStatus,
    ) {}

    public function isCritical(): bool
    {
        return $this->severity === 'critical';
    }

    public function line(): string
    {
        $age = $this->ageMinutes !== null ? "{$this->ageMinutes}m since last board" : 'no live capture yet';

        return sprintf('[%s] %s (%s): %s — %s',
            strtoupper($this->severity), $this->underlying, $this->segment, $this->reason, $age);
    }
}
