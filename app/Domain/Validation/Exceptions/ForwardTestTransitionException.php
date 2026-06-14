<?php

namespace App\Domain\Validation\Exceptions;

use RuntimeException;

/**
 * Thrown on an illegal forward-test lifecycle transition (FT-1). Status changes go through the
 * guarded pause/resume/stop methods — never raw assignment — per the codebase's
 * state-machine-for-finance-state rule.
 */
final class ForwardTestTransitionException extends RuntimeException {}
