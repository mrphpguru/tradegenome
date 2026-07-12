<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Resolution;

use App\Domain\StrategyCompiler\Resolution\ResolverRegistry;
use App\Domain\StrategyCompiler\Resolution\SymbolTableResolver;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Unit\Domain\StrategyCompiler\Support\Resolution\FixedResolver;

class ResolverRegistryTest extends TestCase
{
    public function test_registers_resolvers_in_order(): void
    {
        $registry = new ResolverRegistry;
        $registry->register(new FixedResolver('first', 'a', null));
        $registry->register(new SymbolTableResolver);

        $this->assertSame(2, $registry->count());
        $this->assertTrue($registry->has('first'));
        $this->assertTrue($registry->has('symbol_table'));

        $names = array_map(static fn ($r) => $r->name(), $registry->resolvers());
        $this->assertSame(['first', 'symbol_table'], $names);
    }

    public function test_rejects_duplicate_resolver_name(): void
    {
        $registry = new ResolverRegistry;
        $registry->register(new SymbolTableResolver);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('already registered');

        $registry->register(new SymbolTableResolver);
    }

    public function test_freeze_blocks_further_registration(): void
    {
        $registry = new ResolverRegistry;
        $registry->register(new SymbolTableResolver);
        $registry->freeze();

        $this->assertTrue($registry->isFrozen());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('frozen');

        $registry->register(new FixedResolver('x', 'a', null));
    }
}
