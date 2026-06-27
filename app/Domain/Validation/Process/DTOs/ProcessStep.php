<?php

namespace App\Domain\Validation\Process\DTOs;

use App\Domain\Validation\Process\Enums\StepKind;

/**
 * One step in a Strategy Process (docs/strategy-lab/STRATEGY_BUILDER.md). A step is a node in the
 * strategy's state machine; its `condition` is the guard on the transition out of it. The payload
 * fields are deliberately the same nested-array shapes the existing ruleset DSL uses, so a Process
 * compiles to a ruleset with no lossy translation:
 *   - condition: a `{all|any: [...]}` tree (EnterWhen trigger, WaitFor guard, Exit signal)
 *   - risk:      `{stop:…, target:…, time:…}` (Exit only)
 *   - anchor:    the name a Mark step captures (e.g. "rejection") — Phase 2
 */
final readonly class ProcessStep
{
    /**
     * @param  array<string,mixed>|null  $condition
     * @param  array<string,mixed>|null  $risk
     */
    public function __construct(
        public StepKind $kind,
        public ?array $condition = null,
        public ?array $risk = null,
        public ?string $anchor = null,
    ) {}

    public static function waitFor(array $condition): self
    {
        return new self(StepKind::WaitFor, condition: $condition);
    }

    public static function mark(string $anchor, array $condition): self
    {
        return new self(StepKind::Mark, condition: $condition, anchor: $anchor);
    }

    public static function enterWhen(array $condition): self
    {
        return new self(StepKind::EnterWhen, condition: $condition);
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind->value,
            'condition' => $this->condition,
            'risk' => $this->risk,
            'anchor' => $this->anchor,
        ];
    }

    /** @param array<string,mixed> $a */
    public static function fromArray(array $a): self
    {
        return new self(
            kind: StepKind::from((string) $a['kind']),
            condition: $a['condition'] ?? null,
            risk: $a['risk'] ?? null,
            anchor: $a['anchor'] ?? null,
        );
    }

    public static function exit(?array $condition = null, ?array $risk = null): self
    {
        return new self(StepKind::Exit, condition: $condition, risk: $risk);
    }
}
