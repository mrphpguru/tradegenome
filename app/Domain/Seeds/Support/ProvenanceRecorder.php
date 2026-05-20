<?php

namespace App\Domain\Seeds\Support;

use App\Domain\Behavior\Models\BehavioralSignal;
use App\Domain\Evidence\Models\ExecutionEvidence;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Models\TradeLeg;
use App\Domain\Journal\Models\JournalEntry;
use App\Domain\Review\Models\ExecutionReview;
use App\Domain\Review\Models\ExecutionReviewVersion;
use App\Domain\Seeds\Models\SeedProvenance;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Models\Trade;
use App\Domain\WorkflowEvents\Models\WorkflowEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final class ProvenanceRecorder
{
    public const SOURCE = 'sd1';
    public const VERSION = '1.0';

    private const ENTITY_ALIASES = [
        User::class                   => 'user',
        Strategy::class               => 'strategy',
        StrategyVersion::class        => 'strategy_version',
        StrategyExecution::class      => 'execution',
        TradeLeg::class               => 'leg',
        BehavioralSignal::class       => 'signal',
        ExecutionReview::class        => 'review',
        ExecutionReviewVersion::class => 'review_version',
        JournalEntry::class           => 'journal',
        WorkflowEvent::class          => 'workflow_event',
        ExecutionEvidence::class      => 'evidence',
        Trade::class                  => 'legacy_trade',
    ];

    public function record(
        Model $model,
        string $scenario,
        ?string $persona = null,
        array $payload = [],
        ?CarbonImmutable $seededAt = null,
    ): SeedProvenance {
        $alias = self::ENTITY_ALIASES[$model::class] ?? null;

        if ($alias === null) {
            throw new InvalidArgumentException(
                'No provenance alias registered for '.$model::class.'. Add one to ProvenanceRecorder::ENTITY_ALIASES.',
            );
        }

        if ($model->getKey() === null) {
            throw new InvalidArgumentException('Cannot record provenance for an unsaved model.');
        }

        return SeedProvenance::query()->updateOrCreate(
            [
                'entity_type' => $alias,
                'entity_id'   => $model->getKey(),
            ],
            [
                'seed_source'   => self::SOURCE,
                'seed_persona'  => $persona,
                'seed_scenario' => $scenario,
                'seed_version'  => self::VERSION,
                'payload'       => $payload ?: null,
                'seeded_at'     => $seededAt ?? CarbonImmutable::now(),
            ],
        );
    }

    public function aliasFor(string $modelClass): ?string
    {
        return self::ENTITY_ALIASES[$modelClass] ?? null;
    }

    /** @return array<class-string<Model>, string> */
    public function aliases(): array
    {
        return self::ENTITY_ALIASES;
    }
}
