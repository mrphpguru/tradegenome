<?php

namespace App\Domain\Validation\Library\DTOs;

use App\Domain\Validation\Library\Enums\ExecutionFamily;

/**
 * The typed view of a house strategy's authored library content — `metadata_json.library`
 * (docs/strategy-lab/strategy-factory/01_CONTENT_MODEL.md + 10 §4). Authored, never computed; holds
 * no performance numbers (ADR-005). `fromArray()` is tolerant of missing optional sections so a thin
 * entry (Identity + Overview only) still renders.
 */
final readonly class LibraryProfile
{
    /**
     * @param  array<string,mixed>  $overview
     * @param  array<string,mixed>  $applicability
     * @param  array<string,mixed>  $method
     * @param  array<string,mixed>  $risk
     * @param  array<string,mixed>  $expectation
     * @param  array<int,array<string,mixed>>  $examples
     * @param  array<string,mixed>  $relationships
     * @param  string[]  $tags
     * @param  array<string,mixed>  $provenance
     */
    public function __construct(
        public int $schemaVersion,
        public ExecutionFamily $family,
        public string $category,
        public string $difficulty,
        public array $overview = [],
        public array $applicability = [],
        public array $method = [],
        public array $risk = [],
        public array $expectation = [],
        public array $examples = [],
        public array $relationships = [],
        public array $tags = [],
        public array $provenance = [],
        public array $illustration = [],
    ) {}

    /** @param array<string,mixed> $a the `metadata_json.library` sub-array */
    public static function fromArray(array $a): self
    {
        return new self(
            schemaVersion: (int) ($a['schema_version'] ?? 1),
            family: ExecutionFamily::from((string) $a['family']),
            category: (string) ($a['category'] ?? ''),
            difficulty: (string) ($a['difficulty'] ?? 'intermediate'),
            overview: $a['overview'] ?? [],
            applicability: $a['applicability'] ?? [],
            method: $a['method'] ?? [],
            risk: $a['risk'] ?? [],
            expectation: $a['expectation'] ?? [],
            examples: $a['examples'] ?? [],
            relationships: $a['relationships'] ?? [],
            tags: $a['tags'] ?? [],
            provenance: $a['provenance'] ?? [],
            illustration: $a['illustration'] ?? [],
        );
    }

    /** @return array<string,mixed> the setup-diagram spec (candles + levels), or [] if none. */
    public function illustration(): array
    {
        return $this->illustration;
    }

    public function hasIllustration(): bool
    {
        $i = $this->illustration;
        if (! empty($i['candles']) || ! empty($i['lines'])) {
            return true;
        }

        return (($i['type'] ?? null) === 'oscillator' && ! empty($i['rsi']))
            || (($i['type'] ?? null) === 'payoff' && ! empty($i['payoff']));
    }

    /** Which renderer draws the setup diagram: 'price' (candles/lines), 'oscillator' (RSI), or 'payoff'. */
    public function illustrationType(): string
    {
        $type = $this->illustration['type'] ?? 'price';

        return in_array($type, ['price', 'oscillator', 'payoff'], true) ? $type : 'price';
    }

    public function summary(): string
    {
        return (string) ($this->overview['summary'] ?? '');
    }

    /** @return string[] */
    public function markets(): array
    {
        return array_values(array_filter((array) ($this->applicability['markets'] ?? [])));
    }

    /** @return string[] */
    public function worksRegimes(): array
    {
        return array_values(array_filter((array) ($this->applicability['regimes']['works'] ?? [])));
    }

    // ── Method ─────────────────────────────────────────────────────────────────────

    /** @return string[] */
    public function requiredIndicators(): array
    {
        return $this->list($this->method['required_indicators'] ?? []);
    }

    /** @return string[] */
    public function requiredPriceAction(): array
    {
        return $this->list($this->method['required_price_action'] ?? []);
    }

    /** @return string[] */
    public function setupRules(): array
    {
        return $this->list($this->method['setup_rules'] ?? []);
    }

    /** @return string[] */
    public function entryLong(): array
    {
        return $this->list($this->method['entry_rules']['long'] ?? []);
    }

    /** @return string[] */
    public function entryShort(): array
    {
        return $this->list($this->method['entry_rules']['short'] ?? []);
    }

    /** @return string[] */
    public function confirmationRules(): array
    {
        return $this->list($this->method['confirmation_rules'] ?? []);
    }

    /** @return string[] */
    public function filtersAvoidIf(): array
    {
        return $this->list($this->method['filters_avoid_if'] ?? []);
    }

    public function hasMethod(): bool
    {
        return $this->setupRules() || $this->entryLong() || $this->entryShort()
            || $this->confirmationRules() || $this->filtersAvoidIf() || $this->requiredIndicators();
    }

    // ── Risk & management ──────────────────────────────────────────────────────────

    public function stopLoss(): ?string
    {
        return $this->scalar($this->risk['stop_loss'] ?? null);
    }

    public function target(): ?string
    {
        return $this->scalar($this->risk['target'] ?? null);
    }

    /** @return string[] */
    public function tradeManagement(): array
    {
        return $this->list($this->risk['trade_management'] ?? []);
    }

    /** @return string[] */
    public function exitRules(): array
    {
        return $this->list($this->risk['exit_rules'] ?? []);
    }

    public function hasRisk(): bool
    {
        return $this->stopLoss() !== null || $this->target() !== null || $this->tradeManagement() || $this->exitRules();
    }

    // ── Expectation ────────────────────────────────────────────────────────────────

    /** @return string[] */
    public function commonMistakes(): array
    {
        return $this->list($this->expectation['common_mistakes'] ?? []);
    }

    public function whenItFails(): ?string
    {
        return $this->scalar($this->expectation['when_it_fails'] ?? null);
    }

    public function whenItShines(): ?string
    {
        return $this->scalar($this->expectation['when_it_shines'] ?? null);
    }

    public function hasExpectation(): bool
    {
        return $this->commonMistakes() || $this->whenItFails() !== null || $this->whenItShines() !== null;
    }

    // ── Relationships ──────────────────────────────────────────────────────────────

    /** @return string[] */
    public function similar(): array
    {
        return $this->list($this->relationships['similar'] ?? []);
    }

    /** @return string[] */
    public function opposite(): array
    {
        return $this->list($this->relationships['opposite'] ?? []);
    }

    /** @param mixed $value @return string[] */
    private function list($value): array
    {
        return array_values(array_filter(array_map(
            fn ($v) => is_string($v) ? $v : null,
            is_array($value) ? $value : [],
        )));
    }

    /** @param mixed $value */
    private function scalar($value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
