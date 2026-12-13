<?php

namespace App\Livewire\Admin;

use App\Domain\PublicLab\Enums\LabRequestStatus;
use App\Domain\PublicLab\Repositories\Contracts\LabEngagementRepository;
use App\Domain\PublicLab\Repositories\Contracts\LabSnapshotRepository;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * The owner's test-request queue (doc 111 §10.14, owner 13 Dec 2026): move a request along and, once tested, point it
 * at the published strategy page so that page says "tested because N of you asked".
 */
#[Layout('components.app-layout')]
class LabRequests extends Component
{
    /** @var array<int, string> request id => strategy key chosen in the row */
    public array $link = [];

    public ?string $done = null;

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

    public function render(LabEngagementRepository $lab, LabSnapshotRepository $snapshots)
    {
        return view('livewire.admin.lab-requests', [
            'requests' => $lab->allRequests(),
            'strategies' => collect($snapshots->strategies())->mapWithKeys(fn ($s) => [$s->key() => $s->name.' · '.$s->marketLabel()])->sort()->all(),
        ]);
    }
}
