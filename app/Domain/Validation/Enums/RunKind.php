<?php

namespace App\Domain\Validation\Enums;

/**
 * What a validation run evaluates (Validation context): a codified strategy (Mode A) or
 * an influencer's tracked calls (Mode B).
 */
enum RunKind: string
{
    case Strategy        = 'strategy';
    case InfluencerCalls = 'influencer_calls';

    public function label(): string
    {
        return ucwords(str_replace('_', ' ', $this->value));
    }
}
