<?php

namespace App\Livewire\PublicLab;

use App\Domain\PublicLab\Repositories\Contracts\LabSnapshotRepository;
use App\Domain\PublicLab\Support\Visitor;
use App\Livewire\PublicLab\Concerns\LimitsVisitorWrites;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * The face-off (doc 111 §3, §10.19): strategies on paper meet in pairs for a round. Visitors pick a winner before the
 * round starts; the round's paper record decides. Points only, one pick per visitor per pair. The publisher writes the
 * rounds and results; this page only reads them and keeps the anonymous picks.
 */
#[Layout('layouts.lab')]
class FaceOff extends Component
{
    use LimitsVisitorWrites;

    public function pick(string $round, string $pair, string $side, LabSnapshotRepository $snapshots): void
    {
        $r = collect($snapshots->faceoffs())->firstWhere('id', $round);
        if (! $r || ! in_array($side, ['a', 'b'], true) || now()->getTimestampMs() >= (int) $r['picks_close_ms']
            || ! collect($r['pairs'])->firstWhere('id', $pair) || ! $this->writeAllowed()) {
            return;
        }
        DB::table('lab_faceoff_picks')->insertOrIgnore([
            'round' => $round, 'pair' => $pair, 'visitor' => Visitor::id(request()), 'pick' => $side, 'created_at' => now(),
        ]);
    }

    public function render(LabSnapshotRepository $snapshots)
    {
        $rounds = $snapshots->faceoffs();
        $ids = array_column($rounds, 'id');
        $visitor = Visitor::id(request());
        $mine = DB::table('lab_faceoff_picks')->whereIn('round', $ids)->where('visitor', $visitor)->get()
            ->mapWithKeys(fn ($p) => [$p->round.'|'.$p->pair => $p->pick])->all();
        $crowd = DB::table('lab_faceoff_picks')->whereIn('round', $ids)->groupBy('round', 'pair')
            ->selectRaw("round, pair, count(*) as n, sum(case when pick = 'a' then 1 else 0 end) as a")->get()
            ->mapWithKeys(fn ($c) => [$c->round.'|'.$c->pair => ['n' => (int) $c->n, 'a' => (int) $c->a]])->all();

        $points = 0;
        $settled = 0;
        foreach ($rounds as $r) {
            foreach ($r['pairs'] as $p) {
                $pick = $mine[$r['id'].'|'.$p['id']] ?? null;
                $winner = ($r['final'] ?? false) ? ($p['result']['winner'] ?? null) : null;
                if ($pick && in_array($winner, ['a', 'b', 'tie'], true)) {
                    $settled++;
                    $points += $pick === $winner ? 1 : 0;
                }
            }
        }

        $now = now()->getTimestampMs();
        $open = array_values(array_filter($rounds, fn ($r) => $now < (int) $r['picks_close_ms']));
        $running = array_values(array_filter($rounds, fn ($r) => $now >= (int) $r['picks_close_ms'] && ! ($r['final'] ?? false)));
        $past = array_values(array_filter($rounds, fn ($r) => $r['final'] ?? false));

        return view('livewire.public-lab.face-off', compact('open', 'running', 'past', 'mine', 'crowd', 'points', 'settled', 'now'))
            ->title('Face-off: pick the winner · TradeGenome Lab');
    }
}
