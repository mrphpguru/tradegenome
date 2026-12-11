<?php

namespace App\Domain\PublicLab\Enums;

enum LabRequestStatus: string
{
    case Queued = 'queued';
    case Testing = 'testing';
    case Tested = 'tested';
    case Declined = 'declined';

    public function label(): string
    {
        return match ($this) {
            self::Queued => 'In the queue',
            self::Testing => 'Being tested',
            self::Tested => 'Tested',
            self::Declined => 'Not testable as written',
        };
    }
}
