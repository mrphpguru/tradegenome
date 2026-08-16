<?php

namespace App\Domain\MarketData\Time;

/**
 * Whether a context tracks the moving present or a fixed historical instant.
 *
 * The distinction is the whole point of the layer: LIVE may consult the wall clock, REPLAY never
 * may. A context's mode is set once at creation and there is deliberately no method to change it —
 * a replay that could drift into LIVE would silently start showing the future.
 */
enum ContextMode: string
{
    case Live = 'live';
    case Replay = 'replay';

    public function isReplay(): bool
    {
        return $this === self::Replay;
    }
}
