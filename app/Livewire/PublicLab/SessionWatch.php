<?php

namespace App\Livewire\PublicLab;

use App\Domain\PublicLab\Repositories\Contracts\LabSnapshotRepository;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The session watch (doc 111 §3, §10.20; owner 13 Dec 2026: "yesterday's session, replayed"): a strategy's finished
 * session played back a day late on the trade player, with a countdown to the next one. Never an Indian market.
 */
#[Layout('layouts.lab')]
class SessionWatch extends Component
{
    #[Locked]
    public string $market;

    #[Locked]
    public string $strategyId;

    #[Locked]
    public ?string $date = null;

    public function mount(string $market, string $id, LabSnapshotRepository $snapshots, ?string $date = null): void
    {
        $page = $snapshots->strategy($id, $market) ?? abort(404);
        abort_if($page->tag->lagDays > 1, 404);
        $this->market = $market;
        $this->strategyId = $id;
        $dates = $snapshots->sessionDates($id, $market);
        abort_if($date !== null && ! in_array($date, $dates, true), 404);
        $this->date = $date ?? ($dates[0] ?? null);
    }

    public function render(LabSnapshotRepository $snapshots)
    {
        $page = $snapshots->strategy($this->strategyId, $this->market) ?? abort(404);
        $dates = $snapshots->sessionDates($this->strategyId, $this->market);
        $session = $this->date ? $snapshots->session($this->strategyId, $this->market, $this->date) : null;
        $i = $this->date ? array_search($this->date, $dates, true) : false;
        $url = fn (?string $d) => $d ? route('publiclab.session', ['market' => $this->market, 'id' => $this->strategyId, 'date' => $d]) : null;
        $title = $session ? Carbon::parse($session['date'])->format('D j M Y').' · '.($session['session_name'] ?? 'session') : null;

        return view('livewire.public-lab.session-watch', [
            'page' => $page,
            'session' => $session,
            'dates' => $dates,
            'older' => $i !== false ? $url($dates[$i + 1] ?? null) : null,
            'newer' => $i !== false && $i > 0 ? $url($dates[$i - 1]) : null,
            'dataUrl' => $session ? route('publiclab.session.data', ['market' => $this->market, 'id' => $this->strategyId, 'date' => $this->date]) : null,
            'card' => $session ? ['trade' => (object) [], 'session' => ['title' => $title, 'words' => (string) ($session['words'] ?? '')], 'title' => $page->name.' · '.$page->marketName] : null,
            'trades' => $session['trades'] ?? [],
            'next' => $page->nextSession,
            'title' => $title,
        ])->title(($page->name).' · session replay · TradeGenome Lab');
    }
}
