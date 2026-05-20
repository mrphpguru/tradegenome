<?php

namespace App\Domain\Seeds\Fixtures;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * Deterministic, reusable asset pack for seeded ExecutionEvidence rows.
 *
 * Three asset slugs map to three valid 1x1 PNGs decoded from inline
 * base64. The files are written to `seed-evidence/<slug>.png` on the
 * configured disk (default: `local`) on first use, then reused across
 * all seeded evidence rows. The content is intentionally trivial — the
 * point is browser-renderable presence, not visual variation.
 */
final class EvidenceAssetPack
{
    public const SLUGS = ['chart-1', 'chart-2', 'setup-a'];

    public const DEFAULT_DISK = 'local';
    public const DIRECTORY = 'seed-evidence';

    /** 70-byte transparent 1x1 PNG. */
    private const PNG_BASE64 =
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    public function pathFor(string $slug): string
    {
        $this->guard($slug);
        return self::DIRECTORY.'/'.$slug.'.png';
    }

    public function urlPath(string $slug): string
    {
        return $this->pathFor($slug);
    }

    public function originalName(string $slug): string
    {
        $this->guard($slug);
        return $slug.'.png';
    }

    public function mimeType(): string
    {
        return 'image/png';
    }

    public function sizeBytes(): int
    {
        return strlen($this->bytes());
    }

    public function diskName(): string
    {
        return self::DEFAULT_DISK;
    }

    public function ensureOnDisk(?string $disk = null): void
    {
        $filesystem = $this->filesystem($disk);
        $bytes = $this->bytes();

        foreach (self::SLUGS as $slug) {
            $path = $this->pathFor($slug);
            if (! $filesystem->exists($path)) {
                $filesystem->put($path, $bytes);
            }
        }
    }

    public function bytes(): string
    {
        $decoded = base64_decode(self::PNG_BASE64, true);
        if ($decoded === false) {
            throw new \RuntimeException('SD-1 evidence asset pack PNG bytes failed to decode.');
        }
        return $decoded;
    }

    private function filesystem(?string $disk): Filesystem
    {
        return Storage::disk($disk ?? self::DEFAULT_DISK);
    }

    private function guard(string $slug): void
    {
        if (! in_array($slug, self::SLUGS, true)) {
            throw new \InvalidArgumentException("Unknown SD-1 evidence asset slug: {$slug}");
        }
    }
}
