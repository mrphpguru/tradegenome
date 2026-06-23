<?php

namespace App\Http\Controllers;

use App\Domain\MarketData\Services\FuturesCurveAssembler;
use Illuminate\Http\JsonResponse;

/**
 * On-demand JSON feed for the cockpit's futures-curve panel: spot plus every upcoming
 * contract with its basis (premium / discount). Fetched when the panel opens — not
 * polled — since it reads one candle per contract.
 */
final class FuturesCurveController extends Controller
{
    /** Mirrors the cockpit instrument allow-list. */
    private const ALLOWED = ['NIFTY', 'BANKNIFTY', 'NATURALGAS', 'CRUDEOIL', 'SENSEX'];

    public function __construct(private readonly FuturesCurveAssembler $curve) {}

    public function __invoke(string $symbol): JsonResponse
    {
        $symbol = strtoupper(trim($symbol));
        abort_unless(in_array($symbol, self::ALLOWED, true), 404);

        $curve = $this->curve->forSymbol($symbol);

        return response()->json([
            'symbol' => $curve->symbol,
            'spot' => $curve->spot,
            'contracts' => array_map(static fn ($c) => [
                'expiry' => $c->expiryLabel(),
                'price' => $c->price,
                'basis' => $c->basis,
                'basisPct' => $c->basisPct,
                'premium' => $c->isPremium(),
            ], $curve->contracts),
        ]);
    }
}
