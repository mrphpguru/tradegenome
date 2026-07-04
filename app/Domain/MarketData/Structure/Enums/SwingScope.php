<?php

namespace App\Domain\MarketData\Structure\Enums;

/**
 * How significant a swing is (docs/smc-engine-clasic/00_ARCHITECTURE.md §3). External swings form
 * the major structure (they are extreme over a wide window); internal swings are the minor pivots
 * that sit inside a leg between two externals. Determined by two confirmation strengths — a pivot
 * that clears the external strength is External, one that clears only the internal strength is
 * Internal.
 */
enum SwingScope: string
{
    case Internal = 'internal';
    case External = 'external';
}
