<?php

namespace App\Domain\PublicLab\DTOs;

/** The delay label every public item carries (doc 111 §6): venue lag, SEBI link for Indian markets, disclaimer. */
final readonly class LabTag
{
    public function __construct(
        public string $label,
        public int $lagDays,
        public ?string $ruleLink,
        public string $disclaimer,
    ) {}

    public static function fromArray(array $a): self
    {
        return new self((string) $a['label'], (int) $a['lag_days'], $a['rule_link'] ?? null, (string) $a['disclaimer']);
    }
}
