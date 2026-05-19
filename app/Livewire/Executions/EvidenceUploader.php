<?php

namespace App\Livewire\Executions;

use App\Domain\Evidence\DTOs\EvidenceUploadData;
use App\Domain\Evidence\Enums\EvidenceCategory;
use App\Domain\Evidence\Repositories\Contracts\EvidenceRepository;
use App\Domain\Evidence\Services\EvidenceService;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Repositories\Contracts\StrategyExecutionRepository;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Phase E-1: contextual evidence uploader for a single StrategyExecution.
 *
 * One file per submission. The 8 trading moments listed in docs/task.md
 * (before_entry, scale_in, stop_hit, …) live in the UI as preset buttons
 * that pre-fill category + caption — they are NOT persisted on the row.
 * The schema only records the broader EvidenceCategory.
 */
class EvidenceUploader extends Component
{
    use AuthorizesRequests;
    use WithFileUploads;

    #[Locked]
    public int $executionId;

    public $upload = null;
    public string $category = EvidenceCategory::Setup->value;
    public ?string $caption = null;
    public string $captured_at = '';

    public function mount(StrategyExecution $execution): void
    {
        $this->authorize('view', $execution);
        $this->executionId = $execution->id;
        $this->captured_at = now()->format('Y-m-d\TH:i');
    }

    /**
     * Apply a "moment" preset — pre-fills the category dropdown and a caption
     * template the trader can edit. Pure UI sugar; nothing about the moment is
     * persisted separately on the evidence row.
     */
    public function applyMoment(string $moment): void
    {
        $presets = [
            'before_entry'      => [EvidenceCategory::Setup,      'Setup — before entry'],
            'after_entry'       => [EvidenceCategory::Entry,      'Entry — fill confirmation'],
            'scale_in'          => [EvidenceCategory::Adjustment, 'Scale-in'],
            'hedge_added'       => [EvidenceCategory::Hedge,      'Hedge added'],
            'stop_hit'          => [EvidenceCategory::Exit,       'Stop hit'],
            'partial_exit'     => [EvidenceCategory::Exit,        'Partial exit'],
            'final_exit'        => [EvidenceCategory::Exit,       'Final exit'],
            'post_trade_review' => [EvidenceCategory::Review,     'Post-trade review'],
        ];

        if (! isset($presets[$moment])) {
            return;
        }

        [$category, $caption] = $presets[$moment];
        $this->category = $category->value;
        $this->caption  = $caption;
    }

    protected function rules(): array
    {
        return [
            'upload'      => ['required', 'image', 'max:5120', 'mimes:jpg,jpeg,png,webp'],
            'category'    => ['required', Rule::enum(EvidenceCategory::class)],
            'caption'     => ['nullable', 'string', 'max:500'],
            'captured_at' => ['required', 'date', 'before_or_equal:now'],
        ];
    }

    public function save(
        EvidenceService $service,
        StrategyExecutionRepository $executions,
    ): void {
        $validated = $this->validate();

        $execution = $executions->findForUser($this->executionId, auth()->id());
        abort_if($execution === null, 404);
        $this->authorize('view', $execution);

        $service->upload(new EvidenceUploadData(
            userId:      $execution->user_id,
            executionId: $execution->id,
            tradeLegId:  null,
            category:    EvidenceCategory::from($validated['category']),
            file:        $this->upload,
            caption:     $validated['caption'] ?: null,
            capturedAt:  CarbonImmutable::parse($validated['captured_at']),
        ));

        $this->reset(['upload', 'caption']);
        $this->captured_at = now()->format('Y-m-d\TH:i');
        $this->dispatch('evidence-uploaded');
    }

    public function delete(int $evidenceId, EvidenceService $service, EvidenceRepository $repo): void
    {
        $evidence = $repo->findForUser($evidenceId, auth()->id());
        abort_if($evidence === null, 404);
        $this->authorize('delete', $evidence);

        $service->delete($evidence);
        $this->dispatch('evidence-deleted');
    }

    public function render(EvidenceRepository $repo)
    {
        return view('livewire.executions.evidence-uploader', [
            'evidence'   => $repo->forExecution($this->executionId, auth()->id()),
            'categories' => EvidenceCategory::cases(),
            'moments'    => [
                'before_entry'      => 'Before entry',
                'after_entry'       => 'After entry',
                'scale_in'          => 'Scale-in',
                'hedge_added'       => 'Hedge added',
                'stop_hit'          => 'Stop hit',
                'partial_exit'     => 'Partial exit',
                'final_exit'        => 'Final exit',
                'post_trade_review' => 'Post-trade review',
            ],
        ]);
    }
}
