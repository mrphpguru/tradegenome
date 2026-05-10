<?php

namespace App\Domain\Execution\Exceptions;

use App\Domain\Execution\Enums\ExecutionStatus;
use RuntimeException;

final class InvalidExecutionStateTransition extends RuntimeException
{
    public static function cannot(string $verb, ExecutionStatus $current, ExecutionStatus $required): self
    {
        return new self(sprintf(
            "Cannot %s execution from status '%s' (requires status '%s').",
            $verb,
            $current->value,
            $required->value,
        ));
    }
}
