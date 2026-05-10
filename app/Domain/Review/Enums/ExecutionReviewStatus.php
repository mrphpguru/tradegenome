<?php

namespace App\Domain\Review\Enums;

enum ExecutionReviewStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case Revised = 'revised';
    case Archived = 'archived';
}
