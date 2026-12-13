<?php

namespace App\Livewire\Library;

use App\Domain\Validation\Library\Actions\CloneLibraryStrategyAction;
use App\Domain\Validation\Library\Catalog\CatalogQuery;
use App\Domain\Validation\Library\DTOs\OscillatorDiagram;
use App\Domain\Validation\Library\DTOs\PayoffDiagram;
use App\Domain\Validation\Library\DTOs\SetupDiagram;
use App\Domain\Validation\Library\Learning\LearningAssetService;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Process\DTOs\StrategyProcess;
use App\Domain\Validation\Process\Enums\StepKind;
use App\Domain\Validation\Process\ProcessNarrator;
use App\Domain\Validation\Strategy\StrategyNarrator;
use Livewire\Component;

/**
 * Strategy Library — Detail. Renders a house entry's authored LibraryProfile + its computed tier
 * (docs/strategy-lab/strategy-factory/05_UX_SURFACES.md §3). Read-only in P1; the Clone action is
 * wired in P2. Only house catalog entries (created_by null + a `library` profile) are viewable here.
 */
class StrategyLibraryDetail extends Component
{
    public StrategyDefinition $strategy;

    public function mount(StrategyDefinition $strategy): void
    {
        abort_unless(
            $strategy->created_by === null && isset($strategy->metadata_json['library']),
            404,
        );

        $this->strategy = $strategy;
    }

    /**
     * Clone this house entry into a user-owned strategy and hand off to the Strategy Lab. A
     * sequential/Process clone lands straight in the Strategy Builder, hydrated and ready to edit
     * (docs/strategy-lab/strategy-factory/03 §5); a flat/systematic clone lands on the Lab detail,
     * where its rules are edited. The Action authorizes house-only + supported-family.
     */
    public function cloneStrategy(CloneLibraryStrategyAction $action)
    {
        $clone = $action->execute($this->strategy, auth()->user());

        return empty($clone->process_json)
            ? $this->redirectRoute('lab.strategy', ['strategy' => $clone->id], navigate: true)
            : $this->redirectRoute('lab.build', ['strategy' => $clone->id], navigate: true);
    }

    public function render(CatalogQuery $catalog, StrategyNarrator $narrator, ProcessNarrator $processNarrator, LearningAssetService $learning)
    {
        $entry = $catalog->find($this->strategy);
        $type = $entry->profile->illustrationType();

        $diagram = $entry->profile->hasIllustration() ? match ($type) {
            'oscillator' => OscillatorDiagram::fromIllustration($entry->profile->illustration()),
            'payoff' => PayoffDiagram::fromIllustration($entry->profile->illustration()),
            default => SetupDiagram::fromIllustration($entry->profile->illustration()),
        } : null;

        return view('livewire.library.strategy-library-detail', [
            'entry' => $entry,
            'profile' => $entry->profile,
            'instrument' => strtoupper((string) ($this->strategy->instrument_scope[0] ?? '')),
            'timeframe' => (string) $this->strategy->timeframe,
            'engine' => $this->engineRules($narrator, $processNarrator),
            'diagram' => $diagram,
            'diagramType' => $type,
            'relatedIds' => $this->relatedIds($entry->profile->similar(), $entry->profile->opposite()),
            'learningBySection' => $learning->publishedBySection($this->strategy),
            'canManageLearning' => (bool) auth()->user()?->can('manage-learning-assets'),
        ]);
    }

    /**
     * Map each related strategy name → its house-catalog id, so the Detail page can link to it.
     * Names that aren't seeded house entries are omitted (rendered as plain text).
     *
     * @param  string[]  $similar
     * @param  string[]  $opposite
     * @return array<string,int>
     */
    private function relatedIds(array $similar, array $opposite): array
    {
        $names = array_values(array_unique(array_merge($similar, $opposite)));
        if ($names === []) {
            return [];
        }

        return StrategyDefinition::query()
            ->whereNull('created_by')
            ->whereIn('name', $names)
            ->get(['id', 'name', 'metadata_json'])
            ->filter(fn (StrategyDefinition $s) => isset($s->metadata_json['library']))
            ->pluck('id', 'name')
            ->all();
    }

    /**
     * The "How TradeGenome runs this" panel — the compiled rules rendered via the same narrators the
     * Strategy Lab uses, so the authored Method prose sits beside the exact engine behaviour. Encyclopedia
     * entries (no ruleset, no process) return kind 'none' and the panel is hidden.
     *
     * @return array{kind:string,sequence:array<int,array{label:string,text:string,note:string}>,indicators:string[],entryMode:?string,entryLines:string[],exitLines:string[],direction:?string}
     */
    private function engineRules(StrategyNarrator $narrator, ProcessNarrator $processNarrator): array
    {
        $none = ['kind' => 'none', 'sequence' => [], 'indicators' => [], 'entryMode' => null, 'entryLines' => [], 'exitLines' => [], 'direction' => null];

        if (! empty($this->strategy->process_json)) {
            $process = StrategyProcess::fromArray($this->strategy->process_json);
            $direction = $process->direction->value;
            $sequence = [];
            foreach ($process->steps as $step) {
                if ($step->kind === StepKind::Exit) {
                    $sequence[] = ['label' => 'Risk', 'text' => $processNarrator->risk($step->risk ?? []), 'note' => $processNarrator->narrateRisk($step->risk ?? [])];

                    continue;
                }
                $label = match ($step->kind) {
                    StepKind::WaitFor => 'Wait for',
                    StepKind::Mark => 'Mark «'.($step->anchor ?: 'anchor').'»',
                    StepKind::EnterWhen => 'Enter when',
                    default => 'Step',
                };
                $sequence[] = [
                    'label' => $label,
                    'text' => $processNarrator->condition($step->condition ?? []),
                    'note' => $processNarrator->narrate($step->kind->value, $step->condition ?? [], $direction, $step->anchor),
                ];
            }

            return ['kind' => 'process', 'sequence' => $sequence, 'indicators' => array_map(
                fn ($i) => $i['name'].' = '.strtoupper((string) $i['fn']).(($i['period'] ?? null) ? '('.$i['period'].')' : ''),
                $process->indicators,
            ), 'entryMode' => null, 'entryLines' => [], 'exitLines' => [], 'direction' => $direction];
        }

        if (! empty($this->strategy->ruleset)) {
            $n = $narrator->narrate($this->strategy->ruleset);

            return ['kind' => 'ruleset', 'sequence' => [], 'indicators' => $n->indicators, 'entryMode' => $n->entryMode, 'entryLines' => $n->entryLines, 'exitLines' => $n->exitLines, 'direction' => $n->direction];
        }

        return $none;
    }
}
