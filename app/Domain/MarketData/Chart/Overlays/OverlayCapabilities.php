<?php

namespace App\Domain\MarketData\Chart\Overlays;

/**
 * What a chart overlay is able to participate in — declared once per provider, intrinsic to the
 * overlay type (not its momentary output). The client and future modes read these flags rather than
 * hard-coding per-layer behaviour: a mobile layout hides layers that are not `supportsMobile`, an
 * export omits `supportsExport === false` layers, replay mode skips layers that cannot re-derive
 * "as of" T (`supportsReplay === false`), and only `supportsInteraction` layers accept clicks.
 *
 * Every flag is a capability, never a promise the feature exists yet: `supportsReplay = true` means
 * "this overlay CAN be re-derived at an arbitrary T", not that replay is implemented. Defaults are
 * conservative — an overlay opts into a capability explicitly.
 */
final readonly class OverlayCapabilities
{
    public function __construct(
        public bool $supportsReplay = false,
        public bool $supportsInteraction = false,
        public bool $supportsLive = false,
        public bool $supportsExport = true,
        public bool $supportsMobile = true,
    ) {}

    /** @return array<string, bool> */
    public function toArray(): array
    {
        return [
            'supportsReplay' => $this->supportsReplay,
            'supportsInteraction' => $this->supportsInteraction,
            'supportsLive' => $this->supportsLive,
            'supportsExport' => $this->supportsExport,
            'supportsMobile' => $this->supportsMobile,
        ];
    }
}
