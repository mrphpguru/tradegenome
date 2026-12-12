<?php

namespace App\Domain\PublicLab\Actions;

use App\Domain\PublicLab\Models\LabComment;
use App\Domain\PublicLab\Repositories\Contracts\LabEngagementRepository;
use App\Domain\PublicLab\Support\VisitorText;
use InvalidArgumentException;

/**
 * A visitor's comment on a strategy or one trade (doc 111 §3.2 "community notes"; §6: education only). Refused when it
 * carries a link, a group invite or contact details, a tip ("buy now", "take this trade"…) or a paid-group pitch.
 */
final class PostComment
{
    private const PITCH = '~\b(join (my|our)|dm me|message me|call me|whats ?app me|paid group|vip group|signal group|premium group|free signals?|copy my trades?)\b~i';

    public function __construct(private readonly LabEngagementRepository $lab) {}

    public function __invoke(string $strategyKey, ?int $entryMs, string $body, ?string $name, string $visitor): LabComment
    {
        $text = VisitorText::clean($body, 600);
        $name = VisitorText::clean($name, 40);
        if ($text === null || mb_strlen($text) < 3) {
            throw new InvalidArgumentException('Write a few words first.');
        }
        foreach ([$text, (string) $name] as $t) {
            if (! VisitorText::allowed($t) || preg_match(self::PITCH, $t) || self::tip($t)) {
                throw new InvalidArgumentException('Comments are for what you noticed or learned. Links, contact details, group invites and buy or sell calls are not allowed.');
            }
        }

        return $this->lab->postComment($strategyKey, $entryMs, $text, $name, $visitor);
    }

    /** The site's own forbidden words, minus plain words people use to describe ("should", "best", "safe"). */
    private const EVERYDAY = ['should', 'best', 'safe'];

    private static function tip(string $text): bool
    {
        foreach (array_diff((array) config('public_lab.forbidden_words', []), self::EVERYDAY) as $w) {
            if (preg_match('~\b'.preg_quote((string) $w, '~').'\b~iu', $text)) {
                return true;
            }
        }

        return false;
    }
}
