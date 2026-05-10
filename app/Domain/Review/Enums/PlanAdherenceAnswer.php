<?php

namespace App\Domain\Review\Enums;

enum PlanAdherenceAnswer: string
{
    case Yes = 'yes';
    case No = 'no';
    case Partially = 'partially';
    case NotApplicable = 'not_applicable';
}
