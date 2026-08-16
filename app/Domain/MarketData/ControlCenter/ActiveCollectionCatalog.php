<?php

namespace App\Domain\MarketData\ControlCenter;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Single runtime answer to: "Should TradeGenome collect this market/fact right now?"
 *
 * Authoritative source: active + live-enabled rows in `collection_policies`.
 * `config('marketdata.capture.underlyings')` is seed/onboard metadata only.
 *
 * Legacy config fallback is NEVER inferred from “zero active policies”. It requires an explicit
 * `marketdata.capture.legacy_config_fallback` flag AND zero option_chain policy rows at all.
 * Once any option_chain policy exists (even all OFF), zero active ⇒ zero collection.
 */
final class ActiveCollectionCatalog
{
    public const FACT_OPTION_CHAIN = 'option_chain';

    public const FACT_BARS = 'bars';

    public const FACT_QUOTES = 'quotes';

    /**
     * Capture specs for live option-chain acquisition (same shape the capture service expects).
     *
     * @return list<array<string, mixed>>
     */
    public function optionChainSpecs(?string $sessionFilter = null): array
    {
        if ($this->shouldUseLegacyConfigFallback()) {
            return $this->configFallbackSpecs($sessionFilter);
        }

        $specs = [];

        foreach ($this->activePolicies(self::FACT_OPTION_CHAIN) as $policy) {
            $selector = $this->selector($policy);
            $capture = $selector['capture'] ?? null;
            if (! is_array($capture) || empty($capture['name']) || empty($capture['session'])) {
                continue;
            }
            if ($sessionFilter !== null && ($capture['session'] ?? null) !== $sessionFilter) {
                continue;
            }
            $specs[] = $capture;
        }

        return $specs;
    }

    /**
     * Explicit migration gate only — never “zero active policies ⇒ config”.
     */
    public function shouldUseLegacyConfigFallback(): bool
    {
        if (! (bool) config('marketdata.capture.legacy_config_fallback', false)) {
            return false;
        }

        return ! $this->hasAnyOptionChainPolicies();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function configFallbackSpecs(?string $sessionFilter): array
    {
        $specs = [];
        foreach ((array) config('marketdata.capture.underlyings', []) as $spec) {
            if ($sessionFilter !== null && ($spec['session'] ?? null) !== $sessionFilter) {
                continue;
            }
            $specs[] = $spec;
        }

        return $specs;
    }

    /**
     * Underlying names in the TradeGenome universe that have an option_chain policy
     * (active or inactive) — for UI lists. Does NOT imply collection is ON.
     *
     * @return list<string>
     */
    /**
     * Every underlying any ACTIVE policy collects, across all fact types.
     *
     * Policy-derived rather than config-derived, so a market onboarded through the Control Centre
     * — which writes policies and never touches config — is included. Anything iterating
     * `config('marketdata.capture.underlyings')` instead is blind to exactly those markets, which
     * is the failure mode a coverage report must not have.
     *
     * Two shapes are unioned because policies are scoped two ways: option_chain policies name the
     * underlying inside their selector, while bars/quotes policies are product-scoped and reach it
     * through products → underlyings.
     *
     * @return list<string> uppercase, sorted, unique
     */
    public function collectingUnderlyingNames(): array
    {
        $fromSelectors = $this->policies(self::FACT_OPTION_CHAIN)
            ->filter(fn ($p) => (bool) $p->is_active)
            ->map(fn ($p) => $this->selector($p)['capture']['name'] ?? null);

        $fromProducts = DB::table('collection_policies as cp')
            ->join('products as p', function ($j) {
                $j->on('p.id', '=', 'cp.scope_id')->where('cp.scope_type', '=', 'product');
            })
            ->join('underlyings as u', 'u.id', '=', 'p.underlying_id')
            ->where('cp.is_active', true)
            ->pluck('u.symbol');

        return $fromSelectors
            ->concat($fromProducts)
            ->filter()
            ->map(fn ($s) => strtoupper(trim((string) $s)))
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    public function universeUnderlyingNames(): array
    {
        return $this->policies(self::FACT_OPTION_CHAIN)
            ->map(fn ($p) => $this->selector($p)['capture']['name'] ?? null)
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Names currently collecting option chains (policy active + live).
     *
     * @return list<string>
     */
    public function collectingOptionUnderlyingNames(): array
    {
        return collect($this->optionChainSpecs())
            ->pluck('name')
            ->unique()
            ->values()
            ->all();
    }

    public function isFactLive(string $scopeType, int $scopeId, string $factType): bool
    {
        return DB::table('collection_policies')
            ->where('scope_type', $scopeType)
            ->where('scope_id', $scopeId)
            ->where('fact_type', $factType)
            ->where('is_active', true)
            ->where('live_enabled', true)
            ->exists();
    }

    /**
     * Whether an instrument should receive live bar sync (product- or instrument-scoped policy).
     */
    public function instrumentHasLiveBars(int $instrumentId, ?int $productId): bool
    {
        if ($this->isFactLive('instrument', $instrumentId, self::FACT_BARS)) {
            return true;
        }

        return $productId !== null && $this->isFactLive('product', $productId, self::FACT_BARS);
    }

    public function hasAnyOptionChainPolicies(): bool
    {
        return DB::table('collection_policies')
            ->where('fact_type', self::FACT_OPTION_CHAIN)
            ->exists();
    }

    /** @return Collection<int, object> */
    public function activePolicies(string $factType): Collection
    {
        return DB::table('collection_policies')
            ->where('fact_type', $factType)
            ->where('is_active', true)
            ->where('live_enabled', true)
            ->get();
    }

    /** @return Collection<int, object> */
    private function policies(string $factType): Collection
    {
        return DB::table('collection_policies')
            ->where('fact_type', $factType)
            ->get();
    }

    /** @return array<string, mixed> */
    private function selector(object $policy): array
    {
        $raw = $policy->selector ?? null;
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);

            return is_array($decoded) ? $decoded : [];
        }

        return is_array($raw) ? $raw : [];
    }
}
