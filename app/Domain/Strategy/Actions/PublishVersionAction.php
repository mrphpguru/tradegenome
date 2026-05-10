<?php

namespace App\Domain\Strategy\Actions;

use App\Domain\Strategy\DTOs\StrategyVersionData;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Strategy\Repositories\Contracts\StrategyVersionRepository;

/**
 * Append-only versioning: deactivates the prior active version and creates
 * a new version with version_number = max(existing) + 1, marked active.
 *
 * Existing executions stay bound to their original version_id — point-in-time
 * accuracy for "did v2 outperform v1?" comparisons.
 */
final class PublishVersionAction
{
    public function __construct(
        private readonly StrategyVersionRepository $versions,
    ) {
    }

    public function __invoke(StrategyVersionData $data): StrategyVersion
    {
        $this->versions->deactivateAll($data->strategyId);
        $next = $this->versions->nextVersionNumber($data->strategyId);

        return $this->versions->create($data, $next, activate: true);
    }
}
