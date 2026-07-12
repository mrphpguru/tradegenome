<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire\Labs;

use App\Livewire\Labs\StrategyCompiler;
use Livewire\Livewire;
use Tests\TestCase;

class StrategyCompilerPageTest extends TestCase
{
    public function test_renders_the_builder_projection_for_the_supported_sentence(): void
    {
        Livewire::test(StrategyCompiler::class)
            ->assertSee('Builder Projection')
            ->assertSee('Strategy')
            ->assertSee('Buy')
            ->assertSee('Close')
            ->assertSee('EMA(5)')
            ->assertSee('Resolved Symbols');
    }

    public function test_shows_a_deterministic_message_for_unsupported_input(): void
    {
        Livewire::test(StrategyCompiler::class)
            ->set('input', 'Sell when Close < RSI(14)')
            ->assertSee('MVP-001 supports only')
            ->assertDontSee('Builder Projection');
    }
}
