<?php

namespace App\Domain\MarketData\Contracts;

use App\Domain\MarketData\DTOs\CommentaryResult;
use App\Domain\MarketData\DTOs\OiMigrationView;

/**
 * Generates structured commentary from an OI-migration view. V1 is rule-based; Claude
 * / OpenAI engines slot in behind this later without the UI or services knowing which.
 */
interface CommentaryEngine
{
    public function generate(OiMigrationView $view): CommentaryResult;
}
