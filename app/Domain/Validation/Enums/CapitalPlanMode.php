<?php

namespace App\Domain\Validation\Enums;

/**
 * How the trader intends to allocate capital *if* the strategy passes (Strategy Thesis,
 * Step 0.3) — committed before the excitement of a good-looking backtest can inflate it.
 * A ladder: observe → paper → a fixed rupee amount → a % of the book.
 */
enum CapitalPlanMode: string
{
    case ObserveOnly = 'observe';
    case PaperTrade = 'paper';
    case FixedAmount = 'fixed';        // a rupee figure (₹50k / ₹1L / ₹5L …)
    case PortfolioPct = 'portfolio_pct';

    public function label(): string
    {
        return match ($this) {
            self::ObserveOnly => 'Observe only',
            self::PaperTrade => 'Paper trade',
            self::FixedAmount => 'Fixed amount',
            self::PortfolioPct => '% of portfolio',
        };
    }

    /** Whether this rung puts real money at risk (drives the deploy/observe split downstream). */
    public function isRealMoney(): bool
    {
        return $this === self::FixedAmount || $this === self::PortfolioPct;
    }
}
