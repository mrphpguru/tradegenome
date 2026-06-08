<?php

namespace App\Livewire\Today;

use App\Domain\Preparation\DTOs\DailyPreparationData;
use App\Domain\Preparation\DTOs\ScenarioData;
use App\Domain\Preparation\DTOs\TradePlanData;
use App\Domain\Preparation\Enums\MarketBias;
use App\Domain\Preparation\Enums\ScenarioType;
use App\Domain\Preparation\Services\PreparationService;
use App\Domain\Preparation\Services\TodayCockpitAssembler;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Trades\Enums\Market;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Phase DL-1 — the /admin/today cockpit. Renders the daily loop
 * (morning prep → live → evening review → periodic snapshot) on one page
 * and hosts the morning-prep + trade-plan capture. Reads are assembled by
 * TodayCockpitAssembler; writes go through PreparationService.
 */
#[Layout('layouts.app')]
#[Title('Today')]
class TodayCockpit extends Component
{
    /** Y-m-d of the trading day in focus, deep-linkable. */
    #[Url(as: 'd', except: '')]
    public string $tradingDate = '';

    // --- Day prep fields ---
    public string $marketBias = '';
    public ?int $biasConfidence = null;
    public string $watchlist = '';
    public string $newsSummary = '';
    public string $notes = '';

    // --- New trade-plan form ---
    public string $planSymbol = '';
    public string $planMarket = '';
    public ?int $planStrategyVersionId = null;
    public string $planBias = '';
    public ?string $planSupport = null;
    public ?string $planResistance = null;

    // --- Per-plan scenario adders (keyed by plan id) ---
    public array $scenarioType = [];
    public array $scenarioConditions = [];
    public array $scenarioEntry = [];
    public array $scenarioStop = [];
    public array $scenarioTarget = [];
    public array $scenarioQuantity = [];

    public function mount(): void
    {
        if ($this->tradingDate === '') {
            $this->tradingDate = CarbonImmutable::now($this->timezone())->format('Y-m-d');
        }

        $prep = app(PreparationService::class)->findOrStartForDate(auth()->id(), $this->tradingDate);
        $this->marketBias = $prep->market_bias?->value ?? '';
        $this->biasConfidence = $prep->bias_confidence;
        $this->watchlist = collect($prep->watchlist ?? [])->implode(', ');
        $this->newsSummary = (string) $prep->news_summary;
        $this->notes = (string) $prep->notes;
    }

    public function savePreparation(PreparationService $service): void
    {
        $this->validate([
            'marketBias'     => ['nullable', Rule::enum(MarketBias::class)],
            'biasConfidence' => ['nullable', 'integer', 'in:20,40,60,80,100'],
            'newsSummary'    => ['nullable', 'string', 'max:5000'],
            'notes'          => ['nullable', 'string', 'max:5000'],
        ]);

        $service->savePreparation(new DailyPreparationData(
            userId:         auth()->id(),
            prepDate:       $this->tradingDate,
            marketBias:     $this->marketBias === '' ? null : MarketBias::from($this->marketBias),
            biasConfidence: $this->biasConfidence,
            watchlist:      $this->parseWatchlist(),
            newsSummary:    $this->newsSummary === '' ? null : $this->newsSummary,
            notes:          $this->notes === '' ? null : $this->notes,
        ));

        session()->flash('prep-saved', 'Preparation saved.');
    }

    public function addPlan(PreparationService $service): void
    {
        $this->validate([
            'planSymbol'            => ['required', 'string', 'max:32'],
            'planMarket'            => ['nullable', Rule::enum(Market::class)],
            'planStrategyVersionId' => ['nullable', 'integer'],
            'planBias'              => ['nullable', Rule::enum(MarketBias::class)],
            'planSupport'           => ['nullable', 'numeric'],
            'planResistance'        => ['nullable', 'numeric'],
        ]);

        $prep = $service->findOrStartForDate(auth()->id(), $this->tradingDate);

        $service->addPlan(new TradePlanData(
            dailyPreparationId: $prep->id,
            userId:             auth()->id(),
            symbol:             $this->planSymbol,
            market:             $this->planMarket === '' ? null : Market::from($this->planMarket),
            strategyVersionId:  $this->resolveStrategyVersionId($this->planStrategyVersionId),
            bias:               $this->planBias === '' ? null : MarketBias::from($this->planBias),
            support:            $this->planSupport,
            resistance:         $this->planResistance,
        ));

        $this->reset('planSymbol', 'planMarket', 'planStrategyVersionId', 'planBias', 'planSupport', 'planResistance');
    }

    public function removePlan(int $planId, PreparationService $service): void
    {
        $plan = app(\App\Domain\Preparation\Repositories\Contracts\PreparationRepository::class)
            ->findPlanForUser($planId, auth()->id());

        if ($plan !== null) {
            $service->removePlan($plan);
        }
    }

    public function addScenario(int $planId, PreparationService $service): void
    {
        $type = $this->scenarioType[$planId] ?? '';
        if ($type === '' || ! in_array($type, array_column(ScenarioType::cases(), 'value'), true)) {
            $this->addError("scenarioType.$planId", 'Pick a scenario type.');
            return;
        }

        $repo = app(\App\Domain\Preparation\Repositories\Contracts\PreparationRepository::class);
        $plan = $repo->findPlanForUser($planId, auth()->id());
        if ($plan === null) {
            return;
        }

        $service->addScenario(new ScenarioData(
            tradePlanId:     $plan->id,
            userId:          auth()->id(),
            type:            ScenarioType::from($type),
            conditions:      $this->blankToNull($this->scenarioConditions[$planId] ?? null),
            entry:           $this->blankToNull($this->scenarioEntry[$planId] ?? null),
            stop:            $this->blankToNull($this->scenarioStop[$planId] ?? null),
            target:          $this->blankToNull($this->scenarioTarget[$planId] ?? null),
            plannedQuantity: $this->blankToNull($this->scenarioQuantity[$planId] ?? null),
            sortOrder:       $plan->scenarios()->count(),
        ));

        unset(
            $this->scenarioType[$planId], $this->scenarioConditions[$planId],
            $this->scenarioEntry[$planId], $this->scenarioStop[$planId],
            $this->scenarioTarget[$planId], $this->scenarioQuantity[$planId],
        );
    }

    public function removeScenario(int $scenarioId, PreparationService $service): void
    {
        $scenario = app(\App\Domain\Preparation\Repositories\Contracts\PreparationRepository::class)
            ->findScenarioForUser($scenarioId, auth()->id());

        if ($scenario !== null) {
            $service->removeScenario($scenario);
        }
    }

    public function previousDay(): void
    {
        $this->tradingDate = CarbonImmutable::parse($this->tradingDate, $this->timezone())->subDay()->format('Y-m-d');
        $this->mount();
    }

    public function nextDay(): void
    {
        $this->tradingDate = CarbonImmutable::parse($this->tradingDate, $this->timezone())->addDay()->format('Y-m-d');
        $this->mount();
    }

    public function goToToday(): void
    {
        $this->tradingDate = CarbonImmutable::now($this->timezone())->format('Y-m-d');
        $this->mount();
    }

    public function render()
    {
        $cockpit = app(TodayCockpitAssembler::class)->assemble(
            auth()->id(),
            $this->tradingDate,
            $this->timezone(),
        );

        $focused = CarbonImmutable::parse($this->tradingDate, $this->timezone());

        return view('livewire.today.today-cockpit', [
            'cockpit'      => $cockpit,
            'dateLabel'    => $focused->isoFormat('ddd, D MMM YYYY'),
            'isToday'      => $this->tradingDate === CarbonImmutable::now($this->timezone())->format('Y-m-d'),
            'strategies'   => $this->strategiesWithVersions(),
            'markets'      => Market::cases(),
            'biases'       => MarketBias::cases(),
            'scenarioTypes' => ScenarioType::cases(),
            'confidenceOptions' => [20, 40, 60, 80, 100],
        ]);
    }

    private function parseWatchlist(): ?array
    {
        $items = collect(preg_split('/[,\n]+/', $this->watchlist))
            ->map(fn ($s) => trim($s))
            ->filter()
            ->map(fn ($s) => strtoupper($s))
            ->unique()
            ->values()
            ->all();

        return $items === [] ? null : $items;
    }

    private function blankToNull(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);
        return ($value === null || $value === '') ? null : $value;
    }

    /**
     * The picker offers strategies; we store the published/latest version id.
     */
    private function resolveStrategyVersionId(?int $strategyId): ?int
    {
        if ($strategyId === null) {
            return null;
        }

        $strategy = Strategy::query()
            ->where('user_id', auth()->id())
            ->with('versions')
            ->find($strategyId);

        if ($strategy === null) {
            return null;
        }

        return $strategy->versions->sortByDesc('version_number')->first()?->id;
    }

    private function strategiesWithVersions()
    {
        return Strategy::query()
            ->where('user_id', auth()->id())
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    private function timezone(): string
    {
        return auth()->user()->timezone ?? config('app.timezone', 'UTC');
    }
}
