<?php

namespace App\Domain\MarketData\Onboard;

/**
 * Strike scope for ONE option expiry.
 *
 * @see docs/api-work/MARKET_ONBOARD_PAGE.md
 *
 * An expiry is addressed one of two ways, and never both:
 *
 * - **slot** (1-based ordinal) — "the nearest expiry", "the one after that". Rolls by construction:
 *   when the front expiry dies, slot 1 simply resolves to the next one. This is what makes
 *   "current month full, next month ATM±20, the one after ATM±10" survive an expiry roll.
 * - **date** — a pinned Y-m-d. Never rolls; it stops collecting once that expiry passes.
 *
 * Scope narrowing is deliberately opt-in: anything this class cannot resolve falls back to the
 * full chain, because silently capturing a truncated board is unrecoverable — the strikes you
 * didn't record cannot be backfilled.
 */
final class OptionExpiryScope
{
    public const MODE_FULL = 'full_chain';

    public const MODE_BAND = 'atm_band';

    public function __construct(
        public readonly ?int $slot,
        public readonly ?string $date,
        public readonly string $strikeMode,
        public readonly ?int $atmBand,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $mode = ($data['strike_mode'] ?? self::MODE_BAND) === self::MODE_FULL
            ? self::MODE_FULL
            : self::MODE_BAND;

        $slot = isset($data['slot']) ? max(1, (int) $data['slot']) : null;
        $date = isset($data['date']) && trim((string) $data['date']) !== ''
            ? (string) $data['date']
            : null;

        return new self(
            slot: $date === null ? ($slot ?? 1) : null,
            date: $date,
            strikeMode: $mode,
            atmBand: $mode === self::MODE_BAND ? max(1, (int) ($data['atm_band'] ?? 10)) : null,
        );
    }

    public function isFullChain(): bool
    {
        return $this->strikeMode === self::MODE_FULL;
    }

    public function isPinned(): bool
    {
        return $this->date !== null;
    }

    /** Strikes retained per expiry: the ATM strike plus `atmBand` on each side, CE and PE. */
    public function estimatedLegs(int $fullChainLegs): int
    {
        return $this->isFullChain()
            ? $fullChainLegs
            : min($fullChainLegs, (($this->atmBand ?? 0) * 2 + 1) * 2);
    }

    public function label(): string
    {
        return $this->isFullChain() ? 'all strikes' : 'ATM ±'.$this->atmBand;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'slot' => $this->slot,
            'date' => $this->date,
            'strike_mode' => $this->strikeMode,
            'atm_band' => $this->atmBand,
        ];
    }
}
