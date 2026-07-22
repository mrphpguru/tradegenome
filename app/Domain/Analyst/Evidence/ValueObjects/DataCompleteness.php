<?php

namespace App\Domain\Analyst\Evidence\ValueObjects;

/**
 * How much of the window the warehouse actually holds. Carried on every observation so a thin
 * reading announces itself rather than passing as a full one.
 */
final readonly class DataCompleteness
{
    public function __construct(
        public int $observedMinutes,
        public int $expectedMinutes,
        /** @var list<string> human-readable gap spans, e.g. "2:31–2:38" */
        public array $gaps = [],
    ) {}

    public static function full(int $minutes): self
    {
        return new self($minutes, $minutes);
    }

    public static function none(): self
    {
        return new self(0, 0);
    }

    public function ratio(): float
    {
        return $this->expectedMinutes > 0
            ? min(1.0, $this->observedMinutes / $this->expectedMinutes)
            : 0.0;
    }

    public function isComplete(): bool
    {
        return $this->gaps === [] && $this->ratio() >= 0.95;
    }

    /** The worst completeness across a set — a snapshot is only as complete as its thinnest part. */
    public static function worstOf(self ...$parts): self
    {
        $worst = null;
        foreach ($parts as $part) {
            if ($worst === null || $part->ratio() < $worst->ratio()) {
                $worst = $part;
            }
        }

        return $worst ?? self::none();
    }

    public function toArray(): array
    {
        return ['observedMinutes' => $this->observedMinutes, 'expectedMinutes' => $this->expectedMinutes, 'gaps' => $this->gaps];
    }

    public static function fromArray(array $data): self
    {
        return new self((int) ($data['observedMinutes'] ?? 0), (int) ($data['expectedMinutes'] ?? 0), $data['gaps'] ?? []);
    }
}
