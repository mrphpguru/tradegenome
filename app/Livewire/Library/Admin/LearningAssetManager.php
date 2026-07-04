<?php

namespace App\Livewire\Library\Admin;

use App\Domain\Validation\Library\Enums\LearningSection;
use App\Domain\Validation\Library\Learning\DTOs\LearningAssetData;
use App\Domain\Validation\Library\Learning\LearningAssetService;
use App\Domain\Validation\Library\Models\StrategyLearningAsset;
use App\Domain\Validation\Models\StrategyDefinition;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Strategy Library V2 — the super-admin manager for a catalog entry's learning assets. Upload a
 * file or paste a YouTube URL, caption it, order it, publish/unpublish, delete. Every mutation is
 * re-authorized against the manage-learning-assets gate (the route already gates on super-admin;
 * this is defence in depth). All storage/DB work goes through LearningAssetService — the component
 * only orchestrates the form.
 */
class LearningAssetManager extends Component
{
    use WithFileUploads;

    public StrategyDefinition $strategy;

    public string $section = 'setup';

    public $file = null;

    public string $url = '';

    public string $title = '';

    public string $caption = '';

    public string $alt = '';

    public bool $published = true;

    public ?string $error = null;

    public function mount(StrategyDefinition $strategy): void
    {
        Gate::authorize('manage-learning-assets');
        abort_unless(
            $strategy->created_by === null && isset($strategy->metadata_json['library']),
            404,
        );

        $this->strategy = $strategy;
    }

    protected function rules(): array
    {
        return [
            'section' => ['required', 'in:'.implode(',', array_map(fn ($c) => $c->value, LearningSection::cases()))],
            'file' => ['nullable', 'file', 'max:'.(int) config('library.learning_max_upload_kb', 51200)],
            'url' => ['nullable', 'url', 'max:1024'],
            'title' => ['nullable', 'string', 'max:200'],
            'caption' => ['nullable', 'string', 'max:1000'],
            'alt' => ['nullable', 'string', 'max:200'],
        ];
    }

    public function addAsset(LearningAssetService $service): void
    {
        Gate::authorize('manage-learning-assets');
        $this->error = null;
        $this->validate();

        if ($this->file === null && trim($this->url) === '') {
            $this->error = 'Add a file or a YouTube URL.';

            return;
        }

        $section = LearningSection::from($this->section);
        $nextOrder = (int) StrategyLearningAsset::query()
            ->where('strategy_definition_id', $this->strategy->id)
            ->where('section', $section->value)
            ->max('display_order') + 1;

        $service->create(new LearningAssetData(
            strategyId: $this->strategy->id,
            section: $section,
            file: $this->file,
            url: trim($this->url) ?: null,
            title: trim($this->title) ?: null,
            caption: trim($this->caption) ?: null,
            alt: trim($this->alt) ?: null,
            displayOrder: $nextOrder,
            published: $this->published,
            uploadedBy: auth()->id(),
        ));

        $this->reset('file', 'url', 'title', 'caption', 'alt');
        $this->published = true;
        $this->dispatch('learning-asset-saved');
    }

    public function deleteAsset(int $id, LearningAssetService $service): void
    {
        Gate::authorize('manage-learning-assets');
        $service->delete($this->ownedAsset($id));
    }

    public function togglePublished(int $id, LearningAssetService $service): void
    {
        Gate::authorize('manage-learning-assets');
        $service->togglePublished($this->ownedAsset($id));
    }

    public function move(int $id, string $direction, LearningAssetService $service): void
    {
        Gate::authorize('manage-learning-assets');
        $service->move($this->ownedAsset($id), $direction === 'up' ? 'up' : 'down');
    }

    /** Resolve an asset id, scoped to this strategy — never let one page mutate another's assets. */
    private function ownedAsset(int $id): StrategyLearningAsset
    {
        return StrategyLearningAsset::query()
            ->where('strategy_definition_id', $this->strategy->id)
            ->findOrFail($id);
    }

    public function render(LearningAssetService $service)
    {
        return view('livewire.library.admin.learning-asset-manager', [
            'grouped' => $service->allBySection($this->strategy),
            'sectionOptions' => LearningSection::options(),
        ]);
    }
}
