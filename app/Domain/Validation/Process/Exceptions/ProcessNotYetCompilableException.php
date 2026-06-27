<?php

namespace App\Domain\Validation\Process\Exceptions;

use RuntimeException;

/**
 * Thrown when a Strategy Process uses constructs the current engine can't yet run — chiefly
 * sequential steps (WaitFor / Mark / named anchors), which need the Phase-2 state-machine
 * evaluator. Carried explicitly (not a silent failure) so the builder can tell the trader exactly
 * which step isn't backtestable yet, rather than producing a wrong ruleset.
 */
final class ProcessNotYetCompilableException extends RuntimeException
{
}
