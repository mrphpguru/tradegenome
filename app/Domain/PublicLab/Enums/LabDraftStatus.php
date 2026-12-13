<?php

namespace App\Domain\PublicLab\Enums;

enum LabDraftStatus: string
{
    case Pending = 'pending';
    case NeedsPerson = 'needs_person';
    case Approved = 'approved';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Waiting for your OK',
            self::NeedsPerson => 'Needs a person',
            self::Approved => 'Approved, tested next night',
            self::Rejected => 'Not testable as written',
        };
    }
}
