<?php

namespace App\Domain\PublicLab\Enums;

enum ChallengeChoice: string
{
    case Take = 'take';
    case Skip = 'skip';
}
