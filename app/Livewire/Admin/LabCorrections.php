<?php

namespace App\Livewire\Admin;

use App\Domain\PublicLab\Enums\LabFlagStatus;
use App\Domain\PublicLab\Models\LabCreatorClaim;
use App\Domain\PublicLab\Models\LabRuleFlag;
use App\Domain\PublicLab\Repositories\Contracts\LabSnapshotRepository;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Rules open to correction, the owner's side (doc 111 §10.16): answer visitors' rule flags (accepted = fixed in a new
 * rule version, credited on the page; kept = the rule stays, with a public reply) and creators' page claims.
 */
#[Layout('components.app-layout')]
class LabCorrections extends Component
{
    /** @var array<int, string> */
    public array $version = [];

    /** @var array<int, string> */
    public array $note = [];

    public ?string $done = null;

    public function answer(int $id, string $status): void
    {
        $to = LabFlagStatus::tryFrom($status) ?? abort(422);
        $flag = LabRuleFlag::query()->findOrFail($id);
        $version = trim($this->version[$id] ?? '');
        if ($to === LabFlagStatus::Accepted && ! preg_match('~^[0-9][0-9a-z.]{0,19}$~', $version)) {
            $this->addError('version.'.$id, 'Type the rule version that fixed it, e.g. 0.2.');

            return;
        }
        $flag->forceFill([
            'status' => $to,
            'fixed_in_version' => $to === LabFlagStatus::Accepted ? $version : null,
            'owner_note' => mb_substr(trim($this->note[$id] ?? ''), 0, 300) ?: null,
        ])->save();
        $this->done = 'Flag #'.$id.': '.$to->label().'.';
    }

    public function claimDone(int $id): void
    {
        LabCreatorClaim::query()->whereKey($id)->update(['status' => 'answered']);
        $this->done = 'Claim #'.$id.' marked answered.';
    }

    public function render(LabSnapshotRepository $snapshots)
    {
        return view('livewire.admin.lab-corrections', [
            'flags' => LabRuleFlag::query()->orderByRaw("case when status = 'review' then 0 else 1 end")->latest('id')->limit(200)->get(),
            'claims' => LabCreatorClaim::query()->orderByRaw("case when status = 'new' then 0 else 1 end")->latest('id')->limit(100)->get()->makeVisible('email'),
            'names' => collect($snapshots->strategies())->mapWithKeys(fn ($s) => [$s->key() => $s->name.' · '.$s->marketLabel()])->all(),
        ]);
    }
}
