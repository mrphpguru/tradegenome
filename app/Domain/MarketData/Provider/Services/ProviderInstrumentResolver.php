<?php

namespace App\Domain\MarketData\Provider\Services;

use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Provider\Models\ProviderInstrumentMap;

/**
 * The id ⇄ token bridge for the Provider context. Adapters call this to translate a
 * canonical instrument into the token a specific provider expects (and back), so no
 * business logic ever touches a broker token directly.
 */
final class ProviderInstrumentResolver
{
    /** The provider token for a canonical instrument, or null if that provider doesn't carry it. */
    public function tokenFor(Instrument $instrument, string $provider): ?ProviderInstrumentMap
    {
        return ProviderInstrumentMap::query()
            ->where('instrument_id', $instrument->id)
            ->where('provider', $provider)
            ->where('is_active', true)
            ->first();
    }

    /** The canonical instrument behind a provider token. */
    public function instrumentFor(string $provider, string $token): ?Instrument
    {
        $map = ProviderInstrumentMap::query()
            ->where('provider', $provider)
            ->where('provider_token', $token)
            ->first();

        return $map?->instrument;
    }

    /** Idempotent upsert of a provider↔instrument mapping. */
    public function map(Instrument $instrument, string $provider, string $token, array $attributes = []): ProviderInstrumentMap
    {
        return ProviderInstrumentMap::query()->updateOrCreate(
            ['provider' => $provider, 'instrument_id' => $instrument->id],
            $attributes + ['provider' => $provider, 'instrument_id' => $instrument->id, 'provider_token' => $token],
        );
    }
}
