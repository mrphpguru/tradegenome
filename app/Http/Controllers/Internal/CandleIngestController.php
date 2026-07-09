<?php

namespace App\Http\Controllers\Internal;

use App\Domain\MarketData\Ingestion\DTOs\IncomingCandle;
use App\Domain\MarketData\Ingestion\Services\LiveCandleIngestor;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Internal producer->ACK endpoint: the sidecar POSTs a batch of closed candles; we validate + write
 * the canonical rows and return the acked identities. Shared-secret authenticated (localhost only in
 * production). The sidecar drops an outbox row only when its identity comes back in `acked`.
 */
final class CandleIngestController extends Controller
{
    public function __construct(private readonly LiveCandleIngestor $ingestor) {}

    public function store(Request $request): JsonResponse
    {
        $secret = (string) config('marketdata.ingest.secret');
        $presented = (string) $request->header('X-Ingest-Key', '');
        if ($secret === '' || ! hash_equals($secret, $presented)) {
            abort(401, 'Invalid ingest key.');
        }

        $candles = array_map(
            static fn (array $row): IncomingCandle => IncomingCandle::fromArray($row),
            (array) $request->input('candles', []),
        );

        return response()->json($this->ingestor->ingest($candles)->toArray());
    }
}
