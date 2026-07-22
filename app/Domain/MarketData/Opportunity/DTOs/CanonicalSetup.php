<?php

namespace App\Domain\MarketData\Opportunity\DTOs;

/**
 * The ONLY setup names the Opportunity card may display (product decision, 2026-07-21).
 *
 * Five canonical opportunities, deliberately. Every strategy the project ever adds must map onto
 * one of these rather than introducing its own label — a card that grows a new setup name per
 * detector stops being a decision surface and becomes a signal generator, which is exactly what
 * this card must not be.
 *
 * The mapping FAILS CLOSED: an engine key with no mapping resolves to "No Qualified Setup", never
 * to its raw catalog name. Adding a setup is therefore a deliberate product act, not a side effect
 * of shipping a detector.
 */
final class CanonicalSetup
{
    public const TREND_CONTINUATION = 'Trend Continuation';

    public const TREND_PULLBACK = 'Trend Pullback';

    public const RANGE_ROTATION = 'Range Rotation';

    public const BREAKOUT_FORMATION = 'Breakout Formation';

    public const NONE = 'No Qualified Setup';

    /** @return list<string> */
    public static function all(): array
    {
        return [
            self::TREND_CONTINUATION,
            self::TREND_PULLBACK,
            self::RANGE_ROTATION,
            self::BREAKOUT_FORMATION,
            self::NONE,
        ];
    }

    /**
     * Engine catalog key → canonical name.
     *
     * pullback_continuation → Trend Pullback   (entering with trend after a pullback)
     * breakdown_test        → Trend Continuation (prior level retested in the trend's direction)
     * range_expansion       → Breakout Formation (range giving way)
     * trend_exhaustion      → Range Rotation   (trend losing drive, rotation back into range)
     */
    private const MAP = [
        'pullback_continuation' => self::TREND_PULLBACK,
        'breakdown_test' => self::TREND_CONTINUATION,
        'range_expansion' => self::BREAKOUT_FORMATION,
        'trend_exhaustion' => self::RANGE_ROTATION,
    ];

    public static function fromEngineKey(?string $key): string
    {
        return self::MAP[$key] ?? self::NONE;
    }

    public static function isCanonical(string $name): bool
    {
        return in_array($name, self::all(), true);
    }
}
