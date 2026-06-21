<?php

namespace App\Domain\MarketData\Liquidity\Enums;

/**
 * LE-1 · a zone's role on the Liquidity Map (LE-1 §9). Major = structurally significant
 * (by significance sub-score), Nearest = the first zone above/below price, Swept =
 * already taken out (freshness Consumed), Latent = scored-but-minor (feeds the future
 * Liquidity Radar, not Card 1). A zone can hold more than one role conceptually; the
 * map builder assigns the dominant one.
 */
enum ZoneRole: string
{
    case Major   = 'major';
    case Nearest = 'nearest';
    case Swept   = 'swept';
    case Latent  = 'latent';
}
