<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Resolution;

/**
 * ResolutionDiagnostic is a deterministic, machine-readable record of a
 * resolution problem. Every unresolved reference produces one, with a stable
 * `code` and a message derived purely from the reference (so the same failure
 * always yields the same diagnostic).
 */
final class ResolutionDiagnostic
{
    public const UNRESOLVED_REFERENCE = 'unresolved_reference';

    public function __construct(
        private readonly string $code,
        private readonly string $message,
        private readonly Reference $reference,
    ) {}

    /**
     * The canonical "no resolver produced a symbol" diagnostic.
     */
    public static function unresolved(Reference $reference): self
    {
        return new self(
            self::UNRESOLVED_REFERENCE,
            sprintf('No resolver could resolve reference "%s".', $reference->label()),
            $reference,
        );
    }

    public function code(): string
    {
        return $this->code;
    }

    public function message(): string
    {
        return $this->message;
    }

    public function reference(): Reference
    {
        return $this->reference;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'message' => $this->message,
            'reference' => $this->reference->toArray(),
        ];
    }
}
