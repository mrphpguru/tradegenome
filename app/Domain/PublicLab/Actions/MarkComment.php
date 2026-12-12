<?php

namespace App\Domain\PublicLab\Actions;

use App\Domain\PublicLab\Repositories\Contracts\LabEngagementRepository;

/** "👍 Helpful" or "⚑ Report" on a comment, once per visitor each; a comment reported three times is hidden for review. */
final class MarkComment
{
    public const KINDS = ['helpful', 'report'];

    public function __construct(private readonly LabEngagementRepository $lab) {}

    public function __invoke(int $commentId, string $kind, string $visitor): bool
    {
        return in_array($kind, self::KINDS, true) && $this->lab->markComment($commentId, $kind, $visitor);
    }
}
