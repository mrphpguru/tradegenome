<?php

namespace App\Livewire\Calendar;

use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Services\AnalyticsService;
use Carbon\CarbonImmutable;
use Livewire\Attributes\Lazy;
use Livewire\Component;

/**
 * Phase CAL-1A v2: drill-down panel for a single trading day.
 *
 * Renders one card per **trade idea** (ExecutionGroup or standalone
 * StrategyExecution). Clicking a card swaps the panel content for
 * GroupDetailView — the calendar stays visible behind, so the
 * trader never loses temporal context.
 *
 * Two display states:
 *   - default            → list of CalendarDayTradeCards for the day
 *   - selectedCardKey ≠ '' → GroupDetailView (back-link returns here)
 */
#[Lazy]
class DayDetailPanel extends Component
{
    public string $date = '';
    public ?int $strategyId = null;

    /** Encoded card identity: 'g:<group_id>' or 'e:<execution_id>'. */
    public string $selectedCardKey = '';

    public function mount(string $date, ?int $strategyId = null): void
    {
        $this->date = $date;
        $this->strategyId = $strategyId;
    }

    public function openCard(string $cardKey): void
    {
        $this->selectedCardKey = $cardKey;
    }

    public function closeCard(): void
    {
        $this->selectedCardKey = '';
    }

    public function render()
    {
        $timezone = auth()->user()->timezone ?? config('app.timezone', 'UTC');

        if ($this->selectedCardKey !== '') {
            return view('livewire.calendar.day-detail-panel', [
                'mode'         => 'group',
                'timezone'     => $timezone,
                'dateLabel'    => CarbonImmutable::parse($this->date, $timezone)->format('l, M j, Y'),
                'cards'        => [],
                'dayPnl'       => 0.0,
                'cardKey'      => $this->selectedCardKey,
            ]);
        }

        $cards = app(AnalyticsService::class)->tradeCardsForDay(
            $this->date,
            new Scope(userId: auth()->id(), strategyId: $this->strategyId),
            $timezone,
        );

        $dayPnl = 0.0;
        foreach ($cards as $card) {
            $dayPnl += (float) $card->netPnl;
        }

        return view('livewire.calendar.day-detail-panel', [
            'mode'      => 'day',
            'timezone'  => $timezone,
            'dateLabel' => CarbonImmutable::parse($this->date, $timezone)->format('l, M j, Y'),
            'cards'     => $cards,
            'dayPnl'    => $dayPnl,
            'cardKey'   => '',
        ]);
    }

    public function placeholder(): string
    {
        return <<<'HTML'
        <div class="rounded-2xl border border-slate-200 bg-white p-6 text-sm text-slate-500">
            Loading day…
        </div>
        HTML;
    }
}
