<?php

namespace App\Domain\PublicLab\Enums;

enum LabFlagStatus: string
{
    case Review = 'review';
    case Accepted = 'accepted';
    case Kept = 'kept';

    public function label(): string
    {
        return match ($this) {
            self::Review => 'Under review',
            self::Accepted => 'Accepted: new version',
            self::Kept => 'Reviewed: rule kept',
        };
    }
}
