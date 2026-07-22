<?php

namespace App\Domain\Analyst\Evidence\ValueObjects;

use Carbon\CarbonImmutable;

/**
 * What evidence is about. Deliberately NOT user-scoped: two traders looking at 24800 CE at the
 * same instant receive the identical snapshot. The evidence is impersonal; only the reading is
 * personal. That separation is what makes snapshots cacheable, comparable and backtestable.
 */
final readonly class EvidenceSubject
{
    public function __construct(
        public string $underlying,
        public CarbonImmutable $expiry,
        public float $strike,
        public string $right,   // CE | PE
    ) {}

    public static function make(string $underlying, string $expiry, float $strike, string $right): self
    {
        return new self($underlying, CarbonImmutable::parse($expiry), $strike, strtoupper($right));
    }

    public function isCall(): bool
    {
        return $this->right === 'CE';
    }

    /** Stable identity across consumers — the join key. */
    public function key(): string
    {
        return sprintf('%s|%s|%s|%s', $this->underlying, $this->expiry->toDateString(), $this->strikeLabel(), $this->right);
    }

    public function equals(self $other): bool
    {
        return $this->key() === $other->key();
    }

    public function strikeLabel(): string
    {
        return rtrim(rtrim(number_format($this->strike, 2, '.', ''), '0'), '.');
    }

    public function label(): string
    {
        return number_format($this->strike, 0).' '.$this->right;
    }

    public function toArray(): array
    {
        return [
            'underlying' => $this->underlying,
            'expiry' => $this->expiry->toDateString(),
            'strike' => $this->strike,
            'right' => $this->right,
        ];
    }

    public static function fromArray(array $data): self
    {
        return self::make($data['underlying'], $data['expiry'], (float) $data['strike'], $data['right']);
    }
}
