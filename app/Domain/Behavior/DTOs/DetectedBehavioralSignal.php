<?php

namespace App\Domain\Behavior\DTOs;

use App\Domain\Behavior\Enums\BehavioralSignalCategory;
use App\Domain\Behavior\Enums\BehavioralSignalDetectionMode;
use App\Domain\Behavior\Enums\BehavioralSignalSeverity;
use App\Domain\Behavior\Enums\BehavioralSignalSource;
use App\Domain\Behavior\Enums\BehavioralSignalStatus;
use App\Domain\Behavior\Enums\BehavioralSignalTier;
use App\Domain\Behavior\Enums\BehavioralSignalType;

final readonly class DetectedBehavioralSignal
{
    public function __construct(
        public BehavioralSignalType $type,
        public BehavioralSignalTier $tier,
        public BehavioralSignalCategory $category,
        public BehavioralSignalSource $source,
        public BehavioralSignalDetectionMode $detectionMode,
        public BehavioralSignalStatus $status,
        public string $confidence,
        public ?BehavioralSignalSeverity $severity,
        public array $evidence,
        public string $ruleKey,
        public string $ruleVersion,
    ) {
    }
}
