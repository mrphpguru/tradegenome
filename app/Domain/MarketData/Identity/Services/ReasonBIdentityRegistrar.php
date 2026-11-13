<?php

namespace App\Domain\MarketData\Identity\Services;

use App\Domain\MarketData\Sessions\SessionCatalog;
use App\Domain\MarketData\Identity\Models\Exchange;
use App\Domain\MarketData\Identity\Models\ExchangeSegment;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Identity\Models\Underlying;
use Illuminate\Support\Facades\DB;

/**
 * Registers canonical identity for a series that ALREADY HAS HISTORICAL FACTS but no
 * `instruments` row — "Reason B" for creating an identity.
 *
 * IDENTITY DOES NOT IMPLY COLLECTION. Nothing here creates or activates a
 * `collection_policies` row, and that is the entire point of keeping this separate from the
 * onboard wizard: onboarding says "start collecting this", whereas Reason B says only "facts
 * about this thing exist, so the thing needs a name to hang them on". Conflating the two would
 * silently switch on collection for instruments nobody asked to collect.
 *
 * @see \App\Domain\MarketData\Identity\Services\PrimaryIdentityEnsurer for the identity write itself
 */
final class ReasonBIdentityRegistrar
{
    public function __construct(private readonly PrimaryIdentityEnsurer $ensurer) {}

    /**
     * @param  string  $segmentCode  e.g. NSE_IDX — created if the venue has no such segment yet
     * @return array{instrument: Instrument, created: bool}
     */
    public function register(
        string $symbol,
        string $assetClass,
        string $exchangeCode,
        string $segmentCode,
        ?string $displayName = null,
    ): array {
        return DB::transaction(function () use ($symbol, $assetClass, $exchangeCode, $segmentCode, $displayName) {
            $symbol = strtoupper($symbol);

            $exchange = Exchange::query()->where('code', $exchangeCode)->firstOrFail();
            $segment = $this->ensureSegment($exchange, $segmentCode);

            $asset = Underlying::query()->firstOrNew(['symbol' => $symbol]);
            $wasNew = ! $asset->exists;
            $asset->fill([
                'asset_class' => $asset->asset_class ?: $assetClass,
                'name' => $asset->name ?: ($displayName ?: $symbol),
                'is_active' => true,
                // Legacy underlyings were created without a segment; adopt one rather than
                // leave the identity dangling off an asset that names no venue.
                'exchange_segment_id' => $asset->exchange_segment_id ?: $segment->id,
            ])->save();

            $existing = $this->ensurer->findPrimary($asset->refresh());
            $instrument = $this->ensurer->ensure($asset, $exchange, $segment, $displayName);

            return ['instrument' => $instrument, 'created' => $wasNew || $existing === null];
        });
    }

    private function ensureSegment(Exchange $exchange, string $code): ExchangeSegment
    {
        $segment = ExchangeSegment::query()
            ->where('exchange_id', $exchange->id)
            ->where('code', $code)
            ->first();

        if ($segment !== null) {
            return $segment;
        }

        return ExchangeSegment::query()->create([
            'exchange_id' => $exchange->id,
            'code' => $code,
            'name' => $exchange->code.' Index',
            'kind' => 'index',
            'is_continuous' => false,
            'session_open' => SessionCatalog::defaultOpen('nse'),  // the one session catalog (doc 75)
            'session_close' => SessionCatalog::defaultClose('nse'),
            'is_active' => true,
        ]);
    }
}
