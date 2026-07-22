<?php

namespace App\Domain\MarketData\Evidence\Query;

use App\Domain\MarketData\Evidence\DTOs\MarketEvidenceRead;
use App\Domain\MarketData\Liquidity\Query\LiquidityCardReadModel;
use App\Domain\MarketData\OptionStructure\Query\OptionStructureReadModel;
use App\Domain\MarketData\Structure\Query\PriceStructureReadModel;

/**
 * Read model for the Market Detail page's Evidence card.
 *
 * AGGREGATION LAYER, NOT A DETECTOR. It consumes the three read models already built for this page
 * — Price Structure, Option Structure, Liquidity — and restates what they found. It reads no
 * candle, no chain and no fact table directly, computes no market primitive, and predicts nothing.
 *
 * Every label carries the fact behind it in the same string ("Bullish · 3 of 4 timeframes",
 * "Bearish · PCR 0.82") so the reader can audit the wording against the number and disagree. A
 * label without its basis would be a judgement wearing evidence's clothes.
 */
final class MarketEvidenceReadModel
{
    public function __construct(
        private readonly PriceStructureReadModel $price,
        private readonly OptionStructureReadModel $options,
        private readonly LiquidityCardReadModel $liquidity,
    ) {}

    /** @var array<string, MarketEvidenceRead> request-lived memo (this read model is bound scoped) */
    private array $memo = [];

    public function for(string $symbol): MarketEvidenceRead
    {
        return $this->memo[strtoupper(trim($symbol))] ??= $this->compute($symbol);
    }

    private function compute(string $symbol): MarketEvidenceRead
    {
        $price = $this->price->for($symbol);
        $options = $this->options->for($symbol);
        $liquidity = $this->liquidity->for($symbol);

        if (! $price->hasData && ! $options->hasData && ! $liquidity->hasData) {
            return MarketEvidenceRead::empty();
        }

        $structure = $this->structure($price->trends);
        $optionRead = $this->options($options->pcr);

        return new MarketEvidenceRead(
            // Liquidity resting BELOW price is where demand sits; above it, supply. The engine has
            // already scored both, so this reports its tier rather than judging strength anew.
            buyers: $this->side($liquidity->belowLiquidity, 'below'),
            sellers: $this->side($liquidity->aboveLiquidity, 'above'),
            structure: $structure['label'],
            options: $optionRead['label'],
            volatility: null,
            confidence: $this->confidence($structure['direction'], $optionRead['direction']),
            expiry: $options->expiry,
            asOf: $price->asOf ?? $options->asOf ?? $liquidity->asOf,
            hasData: true,
        );
    }

    /**
     * Multi-timeframe agreement, stated as a count. "Bullish · 3 of 4 timeframes" is a fact about
     * the four trend readings; it is not a claim that price will rise.
     *
     * @param  array<string, ?string>  $trends
     * @return array{label: ?string, direction: ?string}
     */
    private function structure(array $trends): array
    {
        $read = array_filter($trends);
        if ($read === []) {
            return ['label' => null, 'direction' => null];
        }

        $counts = array_count_values($read);
        arsort($counts);
        $dominant = array_key_first($counts);

        return [
            'label' => sprintf('%s · %d of %d timeframes', $dominant, $counts[$dominant], count($read)),
            'direction' => $dominant,
        ];
    }

    /**
     * PCR read by the standard convention — above 1 is put-heavy, below 1 call-heavy — with the
     * value shown so the convention is auditable rather than hidden. Exactly 1.00 is neither.
     *
     * @return array{label: ?string, direction: ?string}
     */
    private function options(?string $pcr): array
    {
        if ($pcr === null) {
            return ['label' => null, 'direction' => null];
        }

        $value = (float) $pcr;
        $direction = match (true) {
            $value > 1.0 => 'Bullish',
            $value < 1.0 => 'Bearish',
            default => 'Balanced',
        };

        return ['label' => sprintf('%s · PCR %s', $direction, $pcr), 'direction' => $direction];
    }

    /**
     * The engine's own zone description for that side. Strength is deliberately not repeated —
     * it is already on the Liquidity card, and Evidence summarises rather than duplicates.
     */
    private function side(?string $barrier, string $which): ?string
    {
        if ($barrier === null) {
            return null;
        }

        return ($which === 'below' ? 'Demand at ' : 'Supply at ').$barrier;
    }

    /**
     * How many of the directional reads agree — a COUNT, never a probability. Two independent
     * engines pointing the same way is a stronger reading than one; how much stronger is the
     * trader's call, so the count is shown rather than converted into a percentage.
     */
    private function confidence(?string $structure, ?string $options): ?string
    {
        $reads = array_filter([$structure, $options], fn ($d) => $d !== null && $d !== 'Balanced');

        if ($reads === []) {
            return null;
        }

        if (count($reads) === 1) {
            return 'Low · 1 directional read';
        }

        return count(array_unique($reads)) === 1
            ? sprintf('High · %d of %d agree', count($reads), count($reads))
            : sprintf('Low · %d reads disagree', count($reads));
    }
}
