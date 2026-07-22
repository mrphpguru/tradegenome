<?php

namespace App\Domain\Analyst\Evidence\Enums;

/**
 * The six kinds of evidence the platform observes. Frozen — see docs/option-chain-int-analyst/
 * EVIDENCE_CARD.md. The card renders all six, always, in this order.
 */
enum ObservationKind: string
{
    case Distance = 'distance';
    case Time = 'time';
    case Structure = 'structure';
    case Defenders = 'defenders';
    case Premium = 'premium';
    case TodaysBehaviour = 'todays_behaviour';

    /** The card's label for this kind. Presentation only — never part of a signature. */
    public function label(): string
    {
        return match ($this) {
            self::Distance => 'Distance',
            self::Time => 'Time',
            self::Structure => 'Structure',
            self::Defenders => 'Defenders',
            self::Premium => 'Premium',
            self::TodaysBehaviour => "Today's Behaviour",
        };
    }

    /** @return list<self> in card order */
    public static function cardOrder(): array
    {
        return [self::Distance, self::Time, self::Structure, self::Defenders, self::Premium, self::TodaysBehaviour];
    }
}
