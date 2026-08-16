<?php

namespace App\Domain\MarketData\Chart\Overlays\Providers;

use App\Domain\MarketData\Chart\Contracts\ChartOverlayProvider;
use App\Domain\MarketData\Chart\DTOs\ChartWindow;
use App\Domain\MarketData\Chart\Enums\OverlayCadence;
use App\Domain\MarketData\Chart\Overlays\OverlayCapabilities;
use App\Domain\MarketData\Chart\Overlays\OverlaySet;
use App\Domain\MarketData\Chart\Overlays\Primitives\OverlayLine;
use App\Domain\MarketData\Context\InstrumentContext;
use App\Domain\MarketData\OptionStructure\Query\OptionStructureReadModel;

/**
 * Option Walls — the FIRST real chart overlay (Sprint 9), and the one that proves the whole seam:
 * InstrumentContext → provider → registry → read model → Livewire → JS → chart.
 *
 * It reads the call wall, put wall and max pain the Option Structure engine already stored, through
 * {@see OptionStructureReadModel::walls()} — the SAME context-scoped facts the Option Structure card
 * reads. It detects nothing, stores nothing, and picks no expiry/capture of its own: it takes the
 * shared {@see InstrumentContext} and emits horizontal price lines. Because both surfaces resolve the
 * same context, the wall drawn here is the wall in the card (the property MARKET_CONTEXT.md exists to
 * guarantee).
 *
 * Emits only {@see OverlayLine} — the trivial primitive — deliberately: the goal is to validate the
 * pipeline end to end at the lowest complexity, not to ship a rich overlay. Zones/segments/markers
 * wait for the overlays that actually need them.
 */
final class OptionWallsOverlayProvider implements ChartOverlayProvider
{
    private const CALL_COLOR = '#dc2626';   // red — resistance above

    private const PUT_COLOR = '#16a34a';    // green — support below

    private const MAX_PAIN_COLOR = '#d97706'; // amber — the pin

    public function __construct(
        private readonly OptionStructureReadModel $options,
    ) {}

    public function key(): string
    {
        return 'option-walls';
    }

    public function title(): string
    {
        return 'Option Walls';
    }

    public function defaultVisible(): bool
    {
        return true;
    }

    /** Refreshed each new option-chain capture — walls move as OI migrates. */
    public function cadence(): OverlayCadence
    {
        return OverlayCadence::PerCapture;
    }

    public function capabilities(): OverlayCapabilities
    {
        return new OverlayCapabilities(
            supportsReplay: false,      // historical per-capture re-derivation not wired yet — honest false
            supportsInteraction: true,  // each line carries id + meta (OI, intent) for click/tooltip
            supportsLive: true,         // updates on the live capture tick
            supportsExport: true,
            supportsMobile: true,
        );
    }

    public function collect(InstrumentContext $context, ChartWindow $window): OverlaySet
    {
        $walls = $this->options->walls($context->instrument);

        if ($walls->isEmpty()) {
            return new OverlaySet($this->key(), $this->title(), $this->defaultVisible());
        }

        $lines = [];

        if ($walls->callWallPrice !== null) {
            $lines[] = new OverlayLine(
                price: $walls->callWallPrice,
                label: 'Call wall '.$this->fmt($walls->callWallPrice),
                color: self::CALL_COLOR,
                style: 'dashed',
                width: 2,
                id: 'call-wall',
                meta: array_filter([
                    'kind' => 'call_wall',
                    'oi' => $walls->callWallOi,
                    'intent' => $walls->callWallIntent,
                ], static fn ($v) => $v !== null),
            );
        }

        if ($walls->putWallPrice !== null) {
            $lines[] = new OverlayLine(
                price: $walls->putWallPrice,
                label: 'Put wall '.$this->fmt($walls->putWallPrice),
                color: self::PUT_COLOR,
                style: 'dashed',
                width: 2,
                id: 'put-wall',
                meta: array_filter([
                    'kind' => 'put_wall',
                    'oi' => $walls->putWallOi,
                    'intent' => $walls->putWallIntent,
                ], static fn ($v) => $v !== null),
            );
        }

        if ($walls->maxPainPrice !== null) {
            $lines[] = new OverlayLine(
                price: $walls->maxPainPrice,
                label: 'Max pain '.$this->fmt($walls->maxPainPrice),
                color: self::MAX_PAIN_COLOR,
                style: 'dotted',
                width: 1,
                id: 'max-pain',
                meta: ['kind' => 'max_pain'],
            );
        }

        return new OverlaySet($this->key(), $this->title(), $this->defaultVisible(), lines: $lines);
    }

    private function fmt(float $price): string
    {
        return number_format($price, 0);
    }
}
