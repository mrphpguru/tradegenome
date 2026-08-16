<?php

namespace App\Domain\MarketData\Provider\Health;

use App\Domain\MarketData\Provider\Routing\RoutingResult;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Persists the record the router already produces.
 *
 * Writing outcomes must never be able to break collection: a monitoring insert failing is not a
 * reason to lose a market minute, so every failure here is swallowed. Observability is worth less
 * than the data it observes.
 */
final class ProviderHealthRecorder
{
    public function record(RoutingResult $result, string $capability, ?int $instrumentId = null): void
    {
        if ($result->attempts === []) {
            return;
        }

        $now = now();
        $rows = [];

        foreach ($result->attempts as $attempt) {
            $rows[] = [
                'provider' => $attempt->provider,
                'capability' => $capability,
                'outcome' => $attempt->outcome->value,
                'instrument_id' => $instrumentId,
                'detail' => $attempt->detail === null ? null : mb_substr($attempt->detail, 0, 255),
                'occurred_at' => $now,
            ];
        }

        try {
            DB::table('provider_health_events')->insert($rows);
        } catch (Throwable) {
            // Deliberately silent — see the class docblock.
        }
    }
}
