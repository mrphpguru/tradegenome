<?php

namespace App\Livewire\PublicLab;

use App\Domain\PublicLab\Repositories\Contracts\LabSnapshotRepository;
use App\Domain\PublicLab\Support\Visitor;
use App\Livewire\PublicLab\Concerns\LimitsVisitorWrites;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One concept lesson (doc 111 §10.17): plain sections, pictures from real public replays, and a 3-question quiz. The
 * visitor's first answer per question is kept (anonymous) and the crowd's share of right answers is shown after.
 */
#[Layout('layouts.lab')]
class LearnPage extends Component
{
    use LimitsVisitorWrites;

    #[Locked]
    public string $slug;

    /** @var array<int, int> question index => the visitor's choice this visit */
    public array $picked = [];

    public function mount(string $slug, LabSnapshotRepository $snapshots): void
    {
        abort_unless($snapshots->concept($slug), 404);
        $this->slug = $slug;
    }

    public function pick(int $question, int $choice, LabSnapshotRepository $snapshots): void
    {
        $quiz = $snapshots->concept($this->slug)['quiz'] ?? [];
        $q = $quiz[$question] ?? null;
        if (! $q || $choice < 0 || $choice >= count($q['options'] ?? []) || isset($this->picked[$question])) {
            return;
        }
        $this->picked[$question] = $choice;
        if ($this->writeAllowed()) {
            DB::table('lab_quiz_answers')->insertOrIgnore([
                'slug' => $this->slug, 'question' => $question, 'visitor' => Visitor::id(request()), 'choice' => $choice,
                'correct' => $choice === (int) $q['answer'], 'created_at' => now(),
            ]);
        }
    }

    public function render(LabSnapshotRepository $snapshots)
    {
        $lesson = $snapshots->concept($this->slug) ?? abort(404);
        $crowd = DB::table('lab_quiz_answers')->where('slug', $this->slug)->groupBy('question')
            ->selectRaw('question, count(*) as n, sum(case when correct then 1 else 0 end) as ok')->get()->keyBy('question');
        $all = $snapshots->concepts();
        $i = array_search($this->slug, array_column($all, 'slug'), true);

        return view('livewire.public-lab.learn-page', [
            'lesson' => $lesson,
            'crowd' => $crowd,
            'score' => count(array_filter($this->picked, fn ($c, $q) => $c === (int) ($lesson['quiz'][$q]['answer'] ?? -1), ARRAY_FILTER_USE_BOTH)),
            'next' => $all[$i + 1] ?? $all[0] ?? null,
        ])->title($lesson['title'].' · Learn · TradeGenome Lab');
    }
}
