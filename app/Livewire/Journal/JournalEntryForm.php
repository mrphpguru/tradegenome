<?php

namespace App\Livewire\Journal;

use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Journal\DTOs\JournalEntryData;
use App\Domain\Journal\Enums\EmotionState;
use App\Domain\Journal\Enums\SetupType;
use App\Domain\Journal\Services\JournalEntryService;
use App\Domain\WorkflowEvents\Services\WorkflowEventRecorder;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;

class JournalEntryForm extends Component
{
    #[Locked]
    public ?int $executionId = null;

    #[Locked]
    public ?int $groupId = null;

    public ?string $setup_type = null;
    public ?int $confidence_rating = null;
    public ?string $emotion_before = null;
    public ?string $emotion_after = null;
    public ?string $execution_notes = null;
    public ?string $mistakes = null;
    public ?string $lessons = null;

    public bool $saved = false;

    public function mount(?StrategyExecution $execution = null, ?\App\Domain\Execution\Models\ExecutionGroup $group = null): void
    {
        if ($execution && $execution->exists) {
            $this->executionId = $execution->id;
            $entry = $execution->journalEntry;
        } elseif ($group && $group->exists) {
            $this->groupId = $group->id;
            $entry = $group->journalEntries()->first(); // assuming one journal entry per group
        } else {
            return;
        }

        if ($entry !== null) {
            $this->setup_type        = $entry->setup_type?->value;
            $this->confidence_rating = $entry->confidence_rating;
            $this->emotion_before    = $entry->emotion_before?->value;
            $this->emotion_after     = $entry->emotion_after?->value;
            $this->execution_notes   = $entry->execution_notes;
            $this->mistakes          = $entry->mistakes;
            $this->lessons           = $entry->lessons;
        }
    }

    protected function rules(): array
    {
        return [
            'setup_type'        => ['nullable', Rule::enum(SetupType::class)],
            'confidence_rating' => ['nullable', 'integer', 'between:1,10'],
            'emotion_before'    => ['nullable', Rule::enum(EmotionState::class)],
            'emotion_after'     => ['nullable', Rule::enum(EmotionState::class)],
            'execution_notes'   => ['nullable', 'string', 'max:5000'],
            'mistakes'          => ['nullable', 'string', 'max:5000'],
            'lessons'           => ['nullable', 'string', 'max:5000'],
        ];
    }

    public function save(JournalEntryService $service, WorkflowEventRecorder $events): void
    {
        $validated = $this->validate();

        $service->save(new JournalEntryData(
            executionId:      $this->executionId,
            groupId:          $this->groupId,
            setupType:        $validated['setup_type']     ? SetupType::from($validated['setup_type'])         : null,
            confidenceRating: $validated['confidence_rating'] !== null ? (int) $validated['confidence_rating'] : null,
            emotionBefore:    $validated['emotion_before'] ? EmotionState::from($validated['emotion_before'])  : null,
            emotionAfter:     $validated['emotion_after']  ? EmotionState::from($validated['emotion_after'])   : null,
            executionNotes:   $validated['execution_notes'] ?: null,
            mistakes:         $validated['mistakes'] ?: null,
            lessons:          $validated['lessons']  ?: null,
        ));

        $this->saved = true;
        $this->dispatch('journal-entry-saved');

        // Attach the execution as the event subject so the journal-lag query
        // can pair journal.saved with the matching execution.closed event.
        $subject = $this->executionId !== null
            ? StrategyExecution::query()->find($this->executionId)
            : null;

        $events->record('journal.saved', auth()->id(), $subject, [
            'group_id' => $this->groupId,
        ]);
    }

    public function render()
    {
        return view('livewire.journal.journal-entry-form', [
            'setupTypes' => SetupType::cases(),
            'emotions'   => EmotionState::cases(),
        ]);
    }
}
