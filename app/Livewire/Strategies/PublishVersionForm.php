<?php

namespace App\Livewire\Strategies;

use App\Domain\Strategy\DTOs\StrategyVersionData;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Services\StrategyService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Locked;
use Livewire\Component;

class PublishVersionForm extends Component
{
    use AuthorizesRequests;

    #[Locked]
    public int $strategyId;

    public string $entry_rules = '';
    public string $exit_rules = '';
    public string $risk_rules = '';
    public string $timeframe = '';
    public string $notes = '';

    public function mount(Strategy $strategy): void
    {
        $this->strategyId = $strategy->id;
    }

    protected function rules(): array
    {
        return [
            'entry_rules' => ['nullable', 'string', 'max:5000'],
            'exit_rules'  => ['nullable', 'string', 'max:5000'],
            'risk_rules'  => ['nullable', 'string', 'max:5000'],
            'timeframe'   => ['nullable', 'string', 'max:8'],
            'notes'       => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function publish(StrategyService $service): void
    {
        $validated = $this->validate();

        $strategy = Strategy::findOrFail($this->strategyId);
        $this->authorize('update', $strategy);

        $service->publishVersion(new StrategyVersionData(
            strategyId: $strategy->id,
            entryRules: $validated['entry_rules'] ?: null,
            exitRules:  $validated['exit_rules']  ?: null,
            riskRules:  $validated['risk_rules']  ?: null,
            timeframe:  $validated['timeframe']   ?: null,
            notes:      $validated['notes']       ?: null,
        ));

        session()->flash('status', 'New strategy version published.');
        $this->redirect(route('strategies.show', $this->strategyId));
    }

    public function render()
    {
        return view('livewire.strategies.publish-version-form');
    }
}
