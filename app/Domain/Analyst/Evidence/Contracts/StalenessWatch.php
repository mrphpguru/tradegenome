<?php

namespace App\Domain\Analyst\Evidence\Contracts;

use App\Domain\Analyst\Evidence\DTOs\ReReadInvitation;
use Carbon\CarbonImmutable;

/**
 * At most one invitation, ever. Notifications consume this port and inherit one-at-a-time and
 * reason-free behaviour for free.
 */
interface StalenessWatch
{
    public function invitationFor(int $userId, CarbonImmutable $asOf): ?ReReadInvitation;
}
