<?php

namespace App\Livewire\Admin;

use App\Domain\PublicLab\Actions\DecideRuleDraft;
use App\Domain\PublicLab\Enums\LabDraftStatus;
use App\Domain\PublicLab\Enums\LabRequestStatus;
use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\PublicLab\Repositories\Contracts\LabEngagementRepository;
use App\Domain\PublicLab\Repositories\Contracts\LabSnapshotRepository;
use App\Domain\StrategyCompiler\Blocks\IrRenderer;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The owner's test-request queue (doc 111 §10.14, owner 13 Dec 2026): move a request along and, once tested, point it
 * at the published strategy page so that page says "tested because N of you asked". Rule drafts (SB-3, mockup 114): the
 * AI's reading of a requested video as rule blocks, which the owner approves, changes or declines here or on Telegram.
 */
#[Layout('components.app-layout')]
class LabRequests extends Component
{
    /** @var array<int, string> request id => strategy key chosen in the row */
    public array $link = [];

    public ?string $done = null;

    #[Url(as: 'draft')]
    public ?int $draftId = null;

    public bool $editing = false;

    public string $irJson = '';

    public string $note = '';

    public function openDraft(int $id): void
    {
        $this->draftId = $id;
        $this->editing = false;
        $this->resetErrorBag();
    }

    public function pick(int $choice, int $option, DecideRuleDraft $decide): void
    {
        $draft = $this->current() ?? abort(404);
        $c = $draft->choices[$choice] ?? abort(422);
        $this->run(fn () => $decide->change($draft, $c['at'], $c['options'][$option] ?? abort(422)), 'Changed: '.$c['question']);
    }

    public function edit(): void
    {
        $draft = $this->current() ?? abort(404);
        $this->irJson = json_encode($draft->ir, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->editing = true;
    }

    public function saveEdit(DecideRuleDraft $decide): void
    {
        $draft = $this->current() ?? abort(404);
        $ir = json_decode($this->irJson, true);
        if (! is_array($ir)) {
            $this->addError('irJson', 'That is not valid JSON.');

            return;
        }
        if ($this->run(fn () => $decide->replace($draft, $ir), 'Blocks saved and checked.')) {
            $this->editing = false;
        }
    }

    public function decide(string $decision, DecideRuleDraft $decide): void
    {
        $draft = $this->current() ?? abort(404);
        $note = trim($this->note) ?: null;
        $this->run(fn () => match ($decision) {
            'approve' => $decide->approve($draft, auth()->user(), $note),
            'reject' => $decide->decline($draft, LabDraftStatus::Rejected, auth()->user(), $note),
            'needs_person' => $decide->decline($draft, LabDraftStatus::NeedsPerson, auth()->user(), $note),
            default => abort(422),
        }, 'Draft #'.$draft->id.': '.match ($decision) {
            'approve' => 'approved. It is tested the next night.',
            'reject' => 'marked not testable as written.',
            default => 'marked as needing a person.',
        });
        $this->note = '';
    }

    private function run(callable $f, string $done): bool
    {
        try {
            $f();
        } catch (InvalidArgumentException $e) {
            $this->addError('draft', $e->getMessage());

            return false;
        }
        $this->done = $done;

        return true;
    }

    /** Each rule line with its IR path, its video time and whether the AI made a choice in it (amber on the page). */
    private function keyed(array $lines, LabRuleDraft $draft): array
    {
        $n = ['setup' => 0, 'manage' => 0, 'exit' => 0];
        $at = array_map(fn ($c) => (string) $c['at'], $draft->choices ?? []);

        return array_map(function ($l) use (&$n, $at, $draft) {
            $key = isset($n[$l['part']]) ? $l['part'].'['.($n[$l['part']]++).']' : $l['part'];
            $guess = false;
            foreach ($at as $a) {
                $top = $key === 'market' && ! preg_match('/^(setup|entry|stop|target|manage|exit)\b/', $a);
                $guess = $guess || $top || $a === $key || str_starts_with($a, $key.'.');
            }

            return $l + ['key' => $key, 'mark' => $draft->marks[$key] ?? null, 'guess' => $guess];
        }, $lines);
    }

    private function current(): ?LabRuleDraft
    {
        return $this->draftId ? LabRuleDraft::find($this->draftId) : null;
    }

    public function setStatus(int $id, string $status, LabEngagementRepository $lab, LabSnapshotRepository $snapshots): void
    {
        $to = LabRequestStatus::tryFrom($status) ?? abort(422);
        $key = null;
        if ($to === LabRequestStatus::Tested) {
            $keys = array_map(fn ($s) => $s->key(), $snapshots->strategies());
            $key = $this->link[$id] ?? '';
            if (! in_array($key, $keys, true)) {
                $this->addError('link.'.$id, 'Pick the published strategy page this request became.');

                return;
            }
        }
        $lab->setRequestStatus($id, $to, $key);
        $this->done = 'Request #'.$id.': '.$to->label().'.';
    }

    public function render(LabEngagementRepository $lab, LabSnapshotRepository $snapshots, IrRenderer $renderer)
    {
        $drafts = LabRuleDraft::query()->latest('id')->limit(30)->get();
        $draft = $this->current() ?? $drafts->first(fn ($d) => in_array($d->status, [LabDraftStatus::Pending, LabDraftStatus::NeedsPerson], true));
        $this->draftId = $draft?->id;

        return view('livewire.admin.lab-requests', [
            'drafts' => $drafts,
            'draft' => $draft,
            'lines' => $draft && $draft->errors === [] && is_array($draft->ir) ? $this->keyed($renderer->lines($draft->ir), $draft) : [],
            'requests' => $lab->allRequests(),
            'strategies' => collect($snapshots->strategies())->mapWithKeys(fn ($s) => [$s->key() => $s->name.' · '.$s->marketLabel()])->sort()->all(),
        ]);
    }
}
