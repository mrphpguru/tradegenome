<?php

namespace App\Http\Controllers\PublicLab;

use App\Domain\PublicLab\Repositories\Contracts\LabSnapshotRepository;
use App\Domain\PublicLab\Support\SessionReplay;
use Illuminate\Http\JsonResponse;

/** One replayed session for the player (doc 111 §10.20); only finished, published sessions of non-Indian markets. */
final class LabSessionController
{
    public function __invoke(string $market, string $id, string $date, LabSnapshotRepository $snapshots): JsonResponse
    {
        $page = $snapshots->strategy($id, $market) ?? abort(404);
        $session = $snapshots->session($id, $market, $date) ?? abort(404);

        return response()->json(SessionReplay::fromSession($session, $page->timeframe))->header('Cache-Control', 'public, max-age=3600');
    }
}
