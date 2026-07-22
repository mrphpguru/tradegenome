<?php

namespace App\Domain\Analyst\Evidence\ValueObjects;

use Carbon\CarbonImmutable;

/**
 * "Every piece of evidence explains itself" made structural — an observation cannot be constructed
 * without one. Answers: as of when, compared against what window, over how many sessions, with what
 * missing. An observation handed to a consumer with no database access is still self-describing.
 */
final readonly class Provenance
{
    public function __construct(
        public CarbonImmutable $asOf,
        public ?CarbonImmutable $windowFrom,
        public ?CarbonImmutable $windowTo,
        public DataCompleteness $completeness,
        public string $source,
        /** Sessions behind a historical comparison; null when the observation makes none. */
        public ?int $sampleSize = null,
    ) {}

    public function windowLabel(): string
    {
        if ($this->windowFrom === null || $this->windowTo === null) {
            return 'this session';
        }

        return $this->windowFrom->timezone('Asia/Kolkata')->format('g:i')
            .'–'.$this->windowTo->timezone('Asia/Kolkata')->format('g:i');
    }

    public function toArray(): array
    {
        return [
            'asOf' => $this->asOf->toIso8601String(),
            'windowFrom' => $this->windowFrom?->toIso8601String(),
            'windowTo' => $this->windowTo?->toIso8601String(),
            'completeness' => $this->completeness->toArray(),
            'source' => $this->source,
            'sampleSize' => $this->sampleSize,
        ];
    }

    public static function fromArray(array $data): self
    {
        return new self(
            CarbonImmutable::parse($data['asOf']),
            isset($data['windowFrom']) ? CarbonImmutable::parse($data['windowFrom']) : null,
            isset($data['windowTo']) ? CarbonImmutable::parse($data['windowTo']) : null,
            DataCompleteness::fromArray($data['completeness'] ?? []),
            $data['source'] ?? 'warehouse',
            $data['sampleSize'] ?? null,
        );
    }
}
