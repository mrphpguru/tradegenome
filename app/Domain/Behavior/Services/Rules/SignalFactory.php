<?php

namespace App\Domain\Behavior\Services\Rules;

use App\Domain\Behavior\DTOs\DetectedBehavioralSignal;
use App\Domain\Behavior\Enums\BehavioralSignalCategory;
use App\Domain\Behavior\Enums\BehavioralSignalDetectionMode;
use App\Domain\Behavior\Enums\BehavioralSignalSeverity;
use App\Domain\Behavior\Enums\BehavioralSignalSource;
use App\Domain\Behavior\Enums\BehavioralSignalStatus;
use App\Domain\Behavior\Enums\BehavioralSignalTier;
use App\Domain\Behavior\Enums\BehavioralSignalType;

final class SignalFactory
{
    public const RULE_VERSION = '1.0.0';

    public static function mechanical(
        BehavioralSignalType $type,
        BehavioralSignalCategory $category,
        BehavioralSignalSource $source,
        BehavioralSignalSeverity $severity,
        array $evidence,
        string $ruleKey,
    ): DetectedBehavioralSignal {
        return new DetectedBehavioralSignal(
            type: $type,
            tier: BehavioralSignalTier::Mechanical,
            category: $category,
            source: $source,
            detectionMode: BehavioralSignalDetectionMode::Automatic,
            status: BehavioralSignalStatus::Detected,
            confidence: '1.00',
            severity: $severity,
            evidence: $evidence,
            ruleKey: $ruleKey,
            ruleVersion: self::RULE_VERSION,
        );
    }
}
