<?php

namespace App\Domain\Validation\Exceptions;

use RuntimeException;

/**
 * Thrown when something tries to mutate a Strategy Thesis after it has been locked. The thesis
 * is the pre-registered contract the whole evidence engine audits against — it is sacred and
 * immutable once locked (docs/strategy-lab/STRATEGY_CREATION_WIZARD.md).
 */
final class ThesisLockedException extends RuntimeException {}
