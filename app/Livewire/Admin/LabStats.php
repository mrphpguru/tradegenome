<?php

namespace App\Livewire\Admin;

use App\Domain\PublicLab\Repositories\Contracts\LabSnapshotRepository;
use App\Domain\PublicLab\Support\LabCounter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The owner's lab stats (doc 111 §10.15, owner 13 Dec 2026): what visitors do, counts only. Days are IST. Reads the
 * daily counters and the lab's own tables; nothing here is shown to visitors.
 */
#[Layout('components.app-layout')]
class LabStats extends Component
{
    #[Url]
    public int $days = 14;

    public function render(LabSnapshotRepository $snapshots)
    {
        $days = in_array($this->days, [7, 14, 30, 90], true) ? $this->days : 14;
        $from = CarbonImmutable::now('Asia/Kolkata')->subDays($days - 1)->startOfDay();
        $fromUtc = $from->utc();
        $dates = collect(range(0, $days - 1))->map(fn ($i) => $from->addDays($i)->toDateString());

        $stat = fn (string $metric) => DB::table('lab_daily_stats')->where('metric', $metric)->where('day', '>=', $from->toDateString())
            ->groupBy('day')->selectRaw('day, sum(count) as n')->pluck('n', 'day');
        $made = fn (string $table) => DB::table($table)->where('created_at', '>=', $fromUtc)->pluck('created_at')
            ->countBy(fn ($t) => CarbonImmutable::parse($t, 'UTC')->timezone('Asia/Kolkata')->toDateString());
        $shares = DB::table('lab_daily_stats')->where('metric', 'like', 'share_%')->where('day', '>=', $from->toDateString())
            ->groupBy('day')->selectRaw('day, sum(count) as n')->pluck('n', 'day');

        $series = [
            'Visitors' => DB::table('lab_daily_visitors')->where('day', '>=', $from->toDateString())->groupBy('day')->selectRaw('day, count(*) as n')->pluck('n', 'day'),
            'Page views' => $stat('view'),
            'Guesses' => $made('lab_predictions'),
            'Challenges played' => $made('lab_challenge_answers'),
            'Quiz answers' => DB::getSchemaBuilder()->hasTable('lab_quiz_answers') ? $made('lab_quiz_answers') : collect(),
            'Shares' => $shares,
            'Link previews' => $stat('preview'),
            'Comments' => $made('lab_comments'),
            'Rule flags' => $made('lab_rule_flags'),
            'Test requests' => $made('lab_test_requests'),
        ];
        $rows = collect($series)->map(fn ($by) => [
            'days' => $dates->map(fn ($d) => (int) ($by[$d] ?? 0))->all(),
            'total' => (int) $dates->sum(fn ($d) => (int) ($by[$d] ?? 0)),
        ])->all();

        $names = collect($snapshots->strategies())->mapWithKeys(fn ($s) => [$s->key() => $s->name.' · '.$s->marketLabel()]);
        $pages = collect($snapshots->strategies())->mapWithKeys(fn ($s) => [$s->key() => $s]);
        $views = DB::table('lab_daily_stats')->where('metric', 'view')->where('day', '>=', $from->toDateString())
            ->groupBy('subject')->selectRaw('subject, sum(count) as n')->orderByDesc('n')->limit(40)->pluck('n', 'subject');
        $guess = DB::table('lab_predictions')->groupBy('strategy_key')
            ->selectRaw('strategy_key, count(*) as total, sum(case when holds_up then 1 else 0 end) as yes')->get()->keyBy('strategy_key');
        $top = $views->map(function ($n, $key) use ($names, $guess, $snapshots, $pages) {
            $g = $guess[$key] ?? null;
            $right = null;
            if ($g && $g->total && isset($pages[$key])) {
                $held = $snapshots->strategy($pages[$key]->id, $pages[$key]->market)?->heldUp();
                $right = $held === null ? null : (int) round(100 * ($held ? $g->yes : $g->total - $g->yes) / $g->total);
            }

            return ['name' => $names[$key] ?? $key, 'views' => (int) $n, 'guesses' => (int) ($g->total ?? 0), 'right' => $right];
        })->values()->all();

        $bySource = DB::table('lab_daily_stats')->where('metric', 'like', 'from_%')->where('day', '>=', $from->toDateString())
            ->groupBy('metric')->selectRaw('metric, sum(count) as n')->pluck('n', 'metric');
        $sources = collect(LabCounter::SOURCES)->map(fn ($label, $key) => ['label' => $label, 'views' => (int) ($bySource['from_'.$key] ?? 0)])
            ->sortByDesc('views')->values()->all();

        return view('livewire.admin.lab-stats', ['dates' => $dates->all(), 'rows' => $rows, 'top' => $top, 'days' => $days, 'sources' => $sources]);
    }
}
