<?php

namespace App\Domain\Validation\Library\Enums;

/**
 * The teaching sections of "Learn this strategy" (Strategy Library V2). A learning asset belongs to
 * exactly one; the detail page renders a section only when it holds published assets (skip-empty,
 * like the rest of the Library). Ordered as they teach: setup → examples → outcomes → mistakes →
 * video → downloads.
 */
enum LearningSection: string
{
    case Setup = 'setup';
    case TradingViewExamples = 'tradingview_examples';
    case WinningTrades = 'winning_trades';
    case LosingTrades = 'losing_trades';
    case CommonMistakes = 'common_mistakes';
    case VideoLessons = 'video_lessons';
    case Downloads = 'downloads';

    public function label(): string
    {
        return match ($this) {
            self::Setup => 'Setup diagram',
            self::TradingViewExamples => 'TradingView examples',
            self::WinningTrades => 'Winning trades',
            self::LosingTrades => 'Losing trades',
            self::CommonMistakes => 'Common mistakes',
            self::VideoLessons => 'Video walkthrough',
            self::Downloads => 'Downloads',
        };
    }

    /** Render order on the detail page. */
    public function weight(): int
    {
        return match ($this) {
            self::Setup => 0,
            self::TradingViewExamples => 1,
            self::WinningTrades => 2,
            self::LosingTrades => 3,
            self::CommonMistakes => 4,
            self::VideoLessons => 5,
            self::Downloads => 6,
        };
    }

    /** @return array<string,string> value => label, in teaching order (for admin pickers). */
    public static function options(): array
    {
        $cases = self::cases();
        usort($cases, fn (self $a, self $b) => $a->weight() <=> $b->weight());

        return array_reduce($cases, function (array $carry, self $case) {
            $carry[$case->value] = $case->label();

            return $carry;
        }, []);
    }
}
