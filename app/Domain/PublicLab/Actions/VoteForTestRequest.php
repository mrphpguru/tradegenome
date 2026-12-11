<?php

namespace App\Domain\PublicLab\Actions;

use App\Domain\PublicLab\Repositories\Contracts\LabEngagementRepository;

final class VoteForTestRequest
{
    public function __construct(private readonly LabEngagementRepository $lab) {}

    public function __invoke(int $requestId, string $visitor): bool
    {
        return $this->lab->vote($requestId, $visitor);
    }
}
