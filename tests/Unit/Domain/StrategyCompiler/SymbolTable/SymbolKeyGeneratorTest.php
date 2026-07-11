<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\SymbolTable;

use App\Domain\StrategyCompiler\SymbolTable\SymbolKeyGenerator;
use PHPUnit\Framework\TestCase;

class SymbolKeyGeneratorTest extends TestCase
{
    private SymbolKeyGenerator $keys;

    protected function setUp(): void
    {
        parent::setUp();
        $this->keys = new SymbolKeyGenerator;
    }

    public function test_local_key_is_readable_and_deterministic(): void
    {
        $this->assertSame('indicator:ema', $this->keys->localKey('indicator', 'ema'));
        $this->assertSame(
            $this->keys->localKey('a', 'b'),
            $this->keys->localKey('a', 'b'),
        );
    }

    public function test_symbol_id_is_deterministic(): void
    {
        $first = $this->keys->symbolId('root', 'c', 'n', ['p' => 1]);

        for ($i = 0; $i < 100; $i++) {
            $this->assertSame($first, $this->keys->symbolId('root', 'c', 'n', ['p' => 1]));
        }

        $this->assertStringStartsWith('sym_', $first);
    }

    public function test_different_content_yields_different_ids(): void
    {
        $base = $this->keys->symbolId('root', 'c', 'n', ['p' => 1]);

        $this->assertNotSame($base, $this->keys->symbolId('root', 'c', 'n', ['p' => 2]));   // attributes
        $this->assertNotSame($base, $this->keys->symbolId('root', 'c', 'm', ['p' => 1]));   // name
        $this->assertNotSame($base, $this->keys->symbolId('root', 'd', 'n', ['p' => 1]));   // category
        $this->assertNotSame($base, $this->keys->symbolId('root/x', 'c', 'n', ['p' => 1])); // scope
    }

    public function test_attribute_key_order_does_not_affect_id(): void
    {
        $this->assertSame(
            $this->keys->symbolId('root', 'c', 'n', ['a' => 1, 'b' => 2]),
            $this->keys->symbolId('root', 'c', 'n', ['b' => 2, 'a' => 1]),
        );
    }
}
