<?php

namespace App\Livewire\Strategies;

use App\Domain\Strategy\DTOs\StrategyData;
use App\Domain\Strategy\DTOs\StrategyVersionData;
use App\Domain\Strategy\Services\StrategyService;
use Livewire\Component;

class StrategyForm extends Component
{
    public string $name = '';
    public ?string $description = null;

    public string $entry_rules = '';
    public string $exit_rules = '';
    public string $risk_rules = '';
    public string $timeframe = '';
    public string $version_notes = '';

    protected function rules(): array
    {
        return [
            'name'          => ['required', 'string', 'max:80'],
            'description'   => ['nullable', 'string', 'max:1000'],
            'entry_rules'   => ['nullable', 'string', 'max:5000'],
            'exit_rules'    => ['nullable', 'string', 'max:5000'],
            'risk_rules'    => ['nullable', 'string', 'max:5000'],
            'timeframe'     => ['nullable', 'string', 'max:8'],
            'version_notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function save(StrategyService $service): void
    {
        $validated = $this->validate();

        $strategy = $service->create(new StrategyData(
            userId:      auth()->id(),
            name:        $validated['name'],
            description: $validated['description'] ?: null,
        ));

        $service->publishVersion(new StrategyVersionData(
            strategyId:  $strategy->id,
            entryRules:  $validated['entry_rules'] ?: null,
            exitRules:   $validated['exit_rules']  ?: null,
            riskRules:   $validated['risk_rules']  ?: null,
            timeframe:   $validated['timeframe']   ?: null,
            notes:       $validated['version_notes'] ?: null,
        ));

        session()->flash('status', 'Strategy created with version 1.');
        $this->redirect(route('strategies.show', $strategy->id));
    }

    public function render()
    {
        return view('livewire.strategies.strategy-form');
    }
}
