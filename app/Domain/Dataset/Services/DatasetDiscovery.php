<?php

namespace App\Domain\Dataset\Services;

use App\Domain\Dataset\DTOs\DatasetId;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\MarketData\Models\OptionChainCapture;

/**
 * Enumerates the datasets inferable from existing storage (Dataset Explorer context,
 * Phase 2) — every (instrument, source) present in the option-chain warehouse yields
 * an `option_chain` and a `future` dataset at per-capture granularity. `oi_derived` is
 * deferred to Phase 3, when its reader pins down what a frame is.
 *
 * @return never used directly for writes; feeds the registrar.
 */
final class DatasetDiscovery
{
    private const KINDS = [DatasetKind::OptionChain, DatasetKind::Future];

    /** @return DatasetId[] */
    public function discover(): array
    {
        $combos = OptionChainCapture::query()
            ->select('underlying', 'source')->distinct()->get();

        $ids = [];
        foreach ($combos as $combo) {
            $source = DataSource::fromCaptureSource($combo->source);
            foreach (self::KINDS as $kind) {
                $ids[] = new DatasetId($kind, $combo->underlying, $source, Granularity::PerCapture);
            }
        }

        return $ids;
    }
}
