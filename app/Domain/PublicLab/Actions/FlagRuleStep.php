<?php

namespace App\Domain\PublicLab\Actions;

use App\Domain\PublicLab\Models\LabRuleFlag;
use App\Domain\PublicLab\Repositories\Contracts\LabEngagementRepository;
use App\Domain\PublicLab\Support\VisitorText;
use InvalidArgumentException;

/** "Did we test it right?" (doc 111 §3.6): a visitor or the creator flags one rule step, shown as under review. */
final class FlagRuleStep
{
    public function __construct(private readonly LabEngagementRepository $lab) {}

    public function __invoke(string $strategyKey, string $version, string $step, string $sourceSays, ?string $videoTime, ?string $creditName, string $visitor): LabRuleFlag
    {
        $says = VisitorText::clean($sourceSays, 600);
        $credit = VisitorText::clean($creditName, 40);
        if ($says === null || ! VisitorText::allowed($says) || ($credit !== null && ! VisitorText::allowed($credit))) {
            throw new InvalidArgumentException('Links, group invites and contact details are not allowed in a flag.');
        }
        $time = preg_match('/^\d{1,2}(:\d{2}){1,2}$/', (string) $videoTime) ? $videoTime : null;

        return $this->lab->flagRule($strategyKey, $version, mb_substr($step, 0, 10), $says, $time, $credit, $visitor);
    }
}
