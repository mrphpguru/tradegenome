<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Support;

use ArrayObject;

/**
 * Mutable AST stand-in for Sprint 1 tests. Real AST arrives in SC-ENG-005.
 *
 * Passes append their name as they run, so a test can read the exact execution
 * order back off the AST and prove that each pass saw the state left by the
 * passes before it.
 *
 * @extends ArrayObject<int, string>
 */
final class RecordingAst extends ArrayObject {}
