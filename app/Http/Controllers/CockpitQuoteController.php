<?php

namespace App\Http\Controllers;

use App\Domain\MarketData\Services\CockpitQuoteAssembler;
use Illuminate\Http\JsonResponse;

/**
 * Polled JSON feed for the cockpit header's live spot/future quote. Read-only; the
 * front end refreshes it on an interval so the header stays current.
 */
final class CockpitQuoteController extends Controller
{
    /** Mirrors the cockpit instrument allow-list. */
    private const ALLOWED = ['NIFTY', 'BANKNIFTY', 'NATURALGAS', 'CRUDEOIL', 'SENSEX'];

    public function __construct(private readonly CockpitQuoteAssembler $quotes) {}

    public function __invoke(string $symbol): JsonResponse
    {
        $symbol = strtoupper(trim($symbol));
        abort_unless(in_array($symbol, self::ALLOWED, true), 404);

        $q = $this->quotes->forSymbol($symbol);

        return response()->json([
            'symbol' => $q->symbol,
            'spot' => $q->spot,
            'future' => $q->future,
            'change' => $q->change,
            'pctChange' => $q->pctChange,
            'asOf' => $q->asOf?->toIso8601String(),
        ]);
    }
}
