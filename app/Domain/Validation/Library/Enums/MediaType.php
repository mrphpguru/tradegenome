<?php

namespace App\Domain\Validation\Library\Enums;

/**
 * How a learning asset renders (Strategy Library V2). The teaching *intent* is carried by
 * LearningSection; this is purely the render dispatch — the same switch pattern the setup-diagram
 * renderer uses. Extensible: Loom / Vimeo / GIF slot in as new cases with a new render branch and
 * zero schema change.
 */
enum MediaType: string
{
    case Image = 'image';       // jpg / png / webp / gif — lightbox gallery
    case Video = 'video';       // uploaded MP4 — <video> with optional poster
    case Youtube = 'youtube';   // embedded YouTube — responsive iframe
    case File = 'file';         // PDF / any downloadable — download card

    public function label(): string
    {
        return match ($this) {
            self::Image => 'Image',
            self::Video => 'Video (MP4)',
            self::Youtube => 'YouTube',
            self::File => 'Download',
        };
    }

    public function isUpload(): bool
    {
        return $this !== self::Youtube;
    }

    /** Best-effort classification of an uploaded file's MIME type into a render type. */
    public static function fromMime(string $mime): self
    {
        return match (true) {
            str_starts_with($mime, 'image/') => self::Image,
            str_starts_with($mime, 'video/') => self::Video,
            default => self::File,
        };
    }
}
