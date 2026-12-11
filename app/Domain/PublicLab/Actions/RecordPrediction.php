<?php

namespace App\Domain\PublicLab\Actions;

use App\Domain\PublicLab\Models\LabPrediction;
use App\Domain\PublicLab\Repositories\Contracts\LabEngagementRepository;

/** "Guess first" (doc 111 §3.1): one guess per visitor per strategy page, before the result is shown. */
final class RecordPrediction
{
    public const WIN_BANDS = ['lt30', '30-45', '45-60', 'gt60'];

    public function __construct(private readonly LabEngagementRepository $lab) {}

    public function __invoke(string $strategyKey, string $visitor, bool $holdsUp, ?string $winBand): LabPrediction
    {
        return $this->lab->predict($strategyKey, $visitor, $holdsUp, in_array($winBand, self::WIN_BANDS, true) ? $winBand : null);
    }
}
