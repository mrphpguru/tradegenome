<?php

namespace App\Domain\AutoTrade\Support;

use RuntimeException;

/** A change that is not allowed; `errors` holds one plain reason per setting. Nothing was saved. */
final class AutoTradeChangeRefused extends RuntimeException
{
    /** @param array<string, string> $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(implode('; ', array_map(static fn ($k, $v) => "$k: $v", array_keys($errors), $errors)));
    }
}
