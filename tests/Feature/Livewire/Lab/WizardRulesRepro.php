<?php

namespace Tests\Feature\Livewire\Lab;

use App\Livewire\Lab\StrategyWizard;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class WizardRulesRepro extends TestCase
{
    use RefreshDatabase;

    public function test_indicator_references_survive_via_the_series_picker(): void
    {
        $this->actingAs(User::factory()->create());
        $t = Livewire::test(StrategyWizard::class);

        $t->call('addIndicator')->call('addIndicator')->call('addIndicator');
        $t->set('rules.indicators.0.period', 5)->set('rules.indicators.1.period', 20)->set('rules.indicators.2.period', 50);

        $t->call('addEntryCondition')->call('addEntryCondition')->call('addEntryCondition');
        $t->set('rules.entry.conditions.0.left', 'close')->set('rules.entry.conditions.0.op', 'gt')->set('rules.entry.conditions.0.right', 'ema5');
        $t->set('rules.entry.conditions.1.left', 'ema5')->set('rules.entry.conditions.1.op', 'gt')->set('rules.entry.conditions.1.right', 'ema20');
        $t->set('rules.entry.conditions.2.left', 'ema20')->set('rules.entry.conditions.2.op', 'gt')->set('rules.entry.conditions.2.right', 'ema50');

        // available operands include the derived indicator names
        $this->assertSame(['open', 'high', 'low', 'close', 'volume', 'ema5', 'ema20', 'ema50'], $t->viewData('series'));

        // and they survive into the narration — NOT "close > close"
        $this->assertSame(['close > ema5', 'ema5 > ema20', 'ema20 > ema50'], $t->viewData('narration')->entryLines);
    }

    public function test_a_numeric_threshold_uses_the_number_field(): void
    {
        $this->actingAs(User::factory()->create());
        $t = Livewire::test(StrategyWizard::class);

        $t->call('addIndicator')->set('rules.indicators.0.fn', 'rsi')->set('rules.indicators.0.period', 14);
        $t->call('addEntryCondition');
        // pick rsi14 on the left, leave the series picker, type 30 in the number field
        $t->set('rules.entry.conditions.0.left', 'rsi14')->set('rules.entry.conditions.0.op', 'lt')->set('rules.entry.conditions.0.rightNum', 30);

        $this->assertSame(['rsi14 < 30'], $t->viewData('narration')->entryLines);
    }
}
