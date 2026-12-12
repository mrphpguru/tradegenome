<?php

namespace App\Livewire\PublicLab;

use App\Domain\PublicLab\Actions\MarkComment;
use App\Domain\PublicLab\Actions\PostComment;
use App\Domain\PublicLab\Repositories\Contracts\LabEngagementRepository;
use App\Domain\PublicLab\Repositories\Contracts\LabSnapshotRepository;
use App\Domain\PublicLab\Support\Visitor;
use App\Livewire\PublicLab\Concerns\LimitsVisitorWrites;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Comments on a strategy (entryMs null) or on one trade (doc 111 §3.2; owner 12 Dec 2026 "each trade has comments").
 * Shown at once, checked on the way in (PostComment), hidden after three reports until the owner reviews them.
 */
class Comments extends Component
{
    use LimitsVisitorWrites;

    #[Locked]
    public string $market;

    #[Locked]
    public string $strategyId;

    #[Locked]
    public ?int $entryMs = null;

    public string $body = '';

    public string $name = '';

    public ?string $done = null;

    /** @var list<int> comments this visitor marked in this view */
    public array $marked = [];

    public function mount(string $market, string $strategyId, ?int $entryMs = null): void
    {
        $page = app(LabSnapshotRepository::class)->strategy($strategyId, $market) ?? abort(404);
        abort_if($entryMs !== null && ! $page->replayable($entryMs), 404);
        $this->market = $market;
        $this->strategyId = $strategyId;
        $this->entryMs = $entryMs;
    }

    public function post(PostComment $post): void
    {
        $this->validate(['body' => ['required', 'string', 'min:3', 'max:600'], 'name' => ['nullable', 'string', 'max:40']]);
        if (! $this->writeAllowed()) {
            $this->addError('body', 'Too many comments from here in a minute. Try again shortly.');

            return;
        }
        try {
            $post($this->key(), $this->entryMs, $this->body, $this->name ?: null, Visitor::id(request()));
        } catch (InvalidArgumentException $e) {
            $this->addError('body', $e->getMessage());

            return;
        }
        $this->reset('body');
        $this->done = 'Posted. Thanks for adding what you noticed.';
    }

    public function mark(int $id, string $kind, MarkComment $mark): void
    {
        if ($this->writeAllowed() && $mark($id, $kind, Visitor::id(request()))) {
            $this->marked[] = $id;
        }
    }

    public function render(LabEngagementRepository $lab)
    {
        return view('livewire.public-lab.comments', [
            'comments' => $lab->comments($this->key(), $this->entryMs),
            'tradeComments' => $this->entryMs === null ? $lab->tradeComments($this->key(), 5) : collect(),
        ]);
    }

    private function key(): string
    {
        return app(LabSnapshotRepository::class)->strategy($this->strategyId, $this->market)?->key() ?? abort(404);
    }
}
