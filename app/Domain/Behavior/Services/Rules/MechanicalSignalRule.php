<?php

namespace App\Domain\Behavior\Services\Rules;

use App\Domain\Behavior\DTOs\DetectedBehavioralSignal;
use App\Domain\Behavior\Services\SignalDetectionContext;

interface MechanicalSignalRule
{
    /**
     * @return list<DetectedBehavioralSignal>
     */
    public function detect(SignalDetectionContext $context): array;
}
