<?php

namespace App\Domain\PublicLab\Enums;

/** A lab comment is shown at once; three reports hide it until the owner looks; the owner can remove it for good. */
enum LabCommentStatus: string
{
    case Shown = 'shown';
    case Hidden = 'hidden';
    case Removed = 'removed';

    public function label(): string
    {
        return match ($this) {
            self::Shown => 'Shown',
            self::Hidden => 'Hidden: reported, waiting for review',
            self::Removed => 'Removed',
        };
    }
}
