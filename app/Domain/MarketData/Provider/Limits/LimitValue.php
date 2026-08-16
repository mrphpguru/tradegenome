<?php

namespace App\Domain\MarketData\Provider\Limits;

/**
 * One declared limit: a number, where it came from, and why.
 *
 * A bare number cannot express "we have never checked this", and that gap is how an unverified
 * guess becomes an assumed fact. Here an unknown limit is a first-class value with a null figure —
 * so a caller must decide what to do about not knowing, rather than reading a default as truth.
 */
final readonly class LimitValue
{
    private function __construct(
        public ?float $value,
        public LimitSource $source,
        public ?string $note = null,
    ) {}

    public static function vendorDocumented(float $value, ?string $note = null): self
    {
        return new self($value, LimitSource::VendorDocumented, $note);
    }

    public static function internalDocumented(float $value, ?string $note = null): self
    {
        return new self($value, LimitSource::InternalDocumented, $note);
    }

    public static function observed(float $value, ?string $note = null): self
    {
        return new self($value, LimitSource::Observed, $note);
    }

    public static function assumed(float $value, ?string $note = null): self
    {
        return new self($value, LimitSource::Assumed, $note);
    }

    /** Not established. Deliberately carries no number — a default here would be an invention. */
    public static function unknown(?string $note = null): self
    {
        return new self(null, LimitSource::Unknown, $note);
    }

    public function isKnown(): bool
    {
        return $this->value !== null;
    }

    /**
     * The figure, or the caller's fallback when unknown.
     *
     * The fallback is the CALLER's policy, never the provider's — which is the point of forcing it
     * to be passed in at the point of use rather than defaulted inside the model.
     */
    public function valueOr(float $fallback): float
    {
        return $this->value ?? $fallback;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['value' => $this->value, 'source' => $this->source->value, 'note' => $this->note];
    }
}
