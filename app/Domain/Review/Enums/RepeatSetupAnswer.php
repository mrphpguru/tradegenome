<?php

namespace App\Domain\Review\Enums;

enum RepeatSetupAnswer: string
{
    case Yes = 'yes';
    case No = 'no';
    case OnlyWithChanges = 'only_with_changes';
    case Unsure = 'unsure';
}
