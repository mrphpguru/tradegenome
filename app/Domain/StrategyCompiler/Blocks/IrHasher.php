<?php

namespace App\Domain\StrategyCompiler\Blocks;

/** Content hash of an IR: sha256 of its JSON with object keys sorted, so key order never changes the identity. */
final class IrHasher
{
    public function hash(array $ir): string
    {
        return hash('sha256', json_encode($this->sorted($ir), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }

    private function sorted(mixed $v): mixed
    {
        if (! is_array($v)) {
            return $v;
        }
        if (! array_is_list($v)) {
            ksort($v, SORT_STRING);
        }

        return array_map(fn ($x) => $this->sorted($x), $v);
    }
}
