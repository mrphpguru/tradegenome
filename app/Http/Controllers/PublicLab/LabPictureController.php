<?php

namespace App\Http\Controllers\PublicLab;

use App\Domain\PublicLab\Repositories\Contracts\LabSnapshotRepository;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Published pictures (contract v6-v7): a strategy's rule-sheet gallery and its cover, only files the strategy lists;
 * and the weekly summary image. Drawn by the T40 publisher from past trades; the page never draws them.
 */
final class LabPictureController
{
    public function __invoke(string $market, string $id, string $file, LabSnapshotRepository $snapshots): BinaryFileResponse
    {
        $path = $snapshots->picture($id, $market, "gallery/{$id}__{$market}/{$file}") ?? abort(404);

        return self::send($path);
    }

    public function cover(string $market, string $id, string $size, LabSnapshotRepository $snapshots): BinaryFileResponse
    {
        $page = $snapshots->strategy($id, $market) ?? abort(404);
        $file = $page->cover[in_array($size, ['og', 'crowd'], true) ? $size : 'thumb'] ?? abort(404);

        return self::send($snapshots->picture($id, $market, $file) ?? abort(404));
    }

    public function concept(string $slug, string $file, LabSnapshotRepository $snapshots): BinaryFileResponse
    {
        return self::send($snapshots->picture('_concept', $slug, "concepts/{$slug}/{$file}") ?? abort(404));
    }

    public function weekly(string $week, LabSnapshotRepository $snapshots): BinaryFileResponse
    {
        return self::send($snapshots->weeklyImage($week) ?? abort(404));
    }

    private static function send(string $path): BinaryFileResponse
    {
        $type = str_ends_with($path, '.jpg') ? 'image/jpeg' : 'image/webp';

        return response()->file($path, ['Content-Type' => $type, 'Cache-Control' => 'public, max-age=86400']);
    }
}
