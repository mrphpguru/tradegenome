<?php

namespace App\Domain\Ledger\Exceptions;

use RuntimeException;

/**
 * Thrown when something tries to mutate a learning-ledger record. The ledger is append-only and
 * immutable by design — if a trader could edit a graded record after the fact, they would edit
 * their own history and the calibration mirror would lie. (Mirrors ThesisLockedException.)
 */
final class LedgerRecordImmutableException extends RuntimeException
{
}
