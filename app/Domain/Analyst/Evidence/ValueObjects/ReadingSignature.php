<?php

namespace App\Domain\Analyst\Evidence\ValueObjects;

use App\Domain\Analyst\Evidence\Enums\ObservationState;

/**
 * The coarse semantic reduction of how an observation READS — the meaning, not the numbers.
 * Distance's signature is which band it occupies relative to today's range, not "181". Premium's is
 * the shape of its decay, not "₹7".
 *
 * Two snapshots differ materially iff their signatures differ. Because a signature is defined at
 * the level of what an observation says, it cannot honestly be expressed as a threshold on a field
 * — there is deliberately no rule here that fires on "premium moved ₹2".
 *
 * INVARIANT: a signature is a pure function of its own observation's facts and never reads the
 * warehouse. That is what allows stored observations to be re-signed under a new signatureVersion
 * without recompiling them from market data. See EVIDENCE_PLATFORM.md §9.
 */
final readonly class ReadingSignature
{
    public function __construct(
        public ObservationState $state,
        /** @var array<string, string|int|bool|null> coarse, semantic components */
        public array $components,
    ) {}

    public static function unknown(): self
    {
        return new self(ObservationState::Unknown, []);
    }

    public function equals(self $other): bool
    {
        return $this->state === $other->state && $this->components === $other->components;
    }

    /**
     * How many components read differently — used ONLY to order competing invitations, never to
     * explain one to the trader.
     */
    public function distanceFrom(self $other): int
    {
        if ($this->state !== $other->state) {
            return 1 + count(array_diff_assoc($this->components, $other->components));
        }

        return count(array_diff_assoc($this->components, $other->components));
    }

    public function toArray(): array
    {
        return ['state' => $this->state->value, 'components' => $this->components];
    }

    public static function fromArray(array $data): self
    {
        return new self(ObservationState::from($data['state']), $data['components'] ?? []);
    }
}
