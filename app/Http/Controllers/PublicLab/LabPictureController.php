<?php

namespace App\Http\Controllers\PublicLab;

use App\Domain\PublicLab\Repositories\Contracts\LabSnapshotRepository;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** One rule-sheet gallery picture (contract v6): a real past trade drawn by the publisher; only files the strategy lists. */
final class LabPictureController
{
    public function __invoke(string $market, string $id, string $file, LabSnapshotRepository $snapshots): BinaryFileResponse
    {
        $path = $snapshots->picture($id, $market, $file) ?? abort(404);

        return response()->file($path, ['Content-Type' => 'image/webp', 'Cache-Control' => 'public, max-age=86400']);
    }
}
