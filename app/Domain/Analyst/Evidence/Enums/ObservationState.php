<?php

namespace App\Domain\Analyst\Evidence\Enums;

/**
 * Unknown is a first-class state, never an absent line. A stated gap tells the trader his reading
 * is thinner than it looks; a missing line reads as "nothing to report".
 */
enum ObservationState: string
{
    case Known = 'known';
    case Partial = 'partial';
    case Unknown = 'unknown';
}
