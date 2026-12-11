<?php

namespace App\Http\Controllers\PublicLab;

use App\Domain\PublicLab\Repositories\Contracts\LabSnapshotRepository;
use Illuminate\Http\JsonResponse;

/** One published replay (contract v1), as the publisher wrote it; only replays the strategy file lists. */
final class LabReplayController
{
    public function __invoke(string $market, string $id, int $entryMs, LabSnapshotRepository $snapshots): JsonResponse
    {
        $replay = $snapshots->replay($id, $market, $entryMs) ?? abort(404);

        return response()->json($replay)->header('Cache-Control', 'public, max-age=3600');
    }
}
