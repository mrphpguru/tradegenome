<?php

namespace App\Livewire\Labs;

use App\Domain\StrategyCompiler\Slice\Parser\UnsupportedStrategyException;
use App\Domain\StrategyCompiler\Slice\SliceCompilation;
use App\Domain\StrategyCompiler\Slice\SliceCompiler;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Strategy Compiler (Labs) — the read-only browser surface that proves the
 * compiler can turn "Buy when Close > EMA(5)" into structured artifacts.
 *
 * This is the ONLY permitted consumer of `App\Domain\StrategyCompiler\Slice\`
 * (validation scaffolding); it holds no state beyond the input string, persists
 * nothing, and derives everything on render via the pure {@see SliceCompiler}.
 * Removable together with `Slice/` once the production Strategy Factory exists.
 */
#[Layout('components.app-layout')]
class StrategyCompiler extends Component
{
    public string $input = 'Buy when Close > EMA(5)';

    /** Triggers a re-render (and re-compile) with the current input. */
    public function compile(): void {}

    public function render(SliceCompiler $compiler): View
    {
        $compilation = null;
        $error = null;

        try {
            $compilation = $compiler->compile($this->input);
        } catch (UnsupportedStrategyException $e) {
            $error = $e->getMessage();
        }

        return view('livewire.labs.strategy-compiler', [
            'compilation' => $compilation,
            'error' => $error,
        ]);
    }

    /** @return array<int, string> */
    public function supportedExample(): array
    {
        return ['Buy when Close > EMA(5)'];
    }

    public function isCompiled(?SliceCompilation $compilation): bool
    {
        return $compilation instanceof SliceCompilation;
    }
}
