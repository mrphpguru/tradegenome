<?php

namespace App\Domain\Validation\Library\Seeding;

use App\Domain\Validation\Library\Enums\ExecutionFamily;
use InvalidArgumentException;

/**
 * Validates a `metadata_json.library` profile at seed time — the single writer of house content
 * (docs/strategy-lab/strategy-factory/10 §4.4, ADR-005/007). Fails closed: a bad profile aborts the
 * seed for that entry with a precise message. Enforces required keys, controlled vocabularies, and
 * the CONTENT LINT (no forbidden vocabulary, no numeric performance claims in authored prose).
 */
final class LibraryProfileValidator
{
    private const DIFFICULTIES = ['beginner', 'intermediate', 'advanced'];

    /**
     * Forbidden in authored prose (mirrors the analytics/replay forbidden-vocabulary guards):
     * promotional, causal, or judgmental language that would smuggle in an unearned claim.
     */
    private const FORBIDDEN = [
        'guaranteed', 'guarantee', 'best strategy', 'always works', 'never loses', 'sure shot',
        'risk-free', 'foolproof', 'you should', 'must buy', 'proven to', 'holy grail',
    ];

    /** Authored-prose fields to lint (dotted paths under the library profile). */
    private const PROSE_PATHS = [
        'overview.summary', 'overview.market_logic', 'overview.best_conditions',
        'overview.worst_conditions', 'expectation.what_good_looks_like',
        'expectation.when_it_fails', 'expectation.when_it_shines',
    ];

    /**
     * @param  array<string,mixed>  $library  the `metadata_json.library` sub-array
     *
     * @throws InvalidArgumentException
     */
    public function validate(string $strategyName, array $library): void
    {
        $ctx = "Library profile for '{$strategyName}'";

        foreach (['schema_version', 'family', 'category', 'difficulty'] as $required) {
            if (! array_key_exists($required, $library) || $library[$required] === '' || $library[$required] === null) {
                throw new InvalidArgumentException("{$ctx}: missing required key '{$required}'.");
            }
        }
        if (($library['overview']['summary'] ?? '') === '') {
            throw new InvalidArgumentException("{$ctx}: missing required 'overview.summary'.");
        }
        if (ExecutionFamily::tryFrom((string) $library['family']) === null) {
            throw new InvalidArgumentException("{$ctx}: unknown family '{$library['family']}'.");
        }
        if (! in_array($library['difficulty'], self::DIFFICULTIES, true)) {
            throw new InvalidArgumentException("{$ctx}: difficulty must be one of ".implode(', ', self::DIFFICULTIES).'.');
        }

        $this->lint($ctx, $library);
    }

    /** @param array<string,mixed> $library */
    private function lint(string $ctx, array $library): void
    {
        foreach (self::PROSE_PATHS as $path) {
            $text = $this->dotted($library, $path);
            if ($text === null) {
                continue;
            }
            $lower = mb_strtolower($text);
            foreach (self::FORBIDDEN as $word) {
                if (str_contains($lower, $word)) {
                    throw new InvalidArgumentException("{$ctx}: forbidden vocabulary '{$word}' in {$path}.");
                }
            }
            if (preg_match('/\d+(\.\d+)?\s*%/', $text) === 1) {
                throw new InvalidArgumentException("{$ctx}: performance numbers are not allowed in authored prose ({$path}); use reference backtests.");
            }
        }
    }

    /** @param array<string,mixed> $data */
    private function dotted(array $data, string $path): ?string
    {
        $value = data_get($data, $path);

        return is_string($value) ? $value : null;
    }
}
