<?php

namespace App\Domain\MarketData\ControlCenter;

/**
 * Something the operator must understand before applying a change.
 *
 * The levels are ordered by what they demand, not by how alarming they sound — a warning that
 * cannot change the outcome is noise, and noise is why warnings get ignored.
 */
final readonly class PolicyWarning
{
    /** The configuration cannot work. No acknowledgement makes it work. */
    public const BLOCKING = 'blocking';

    /** Data will be permanently lost. Requires typing the scope name. */
    public const IRREVERSIBLE = 'irreversible';

    /** Pushes projected volume past the platform budget. Requires an explicit acknowledgement. */
    public const BUDGET = 'budget';

    /** Worth knowing, does not gate the action. */
    public const ADVISORY = 'advisory';

    public function __construct(
        public string $level,
        public string $title,
        public string $detail,
    ) {}

    public static function blocking(string $title, string $detail): self
    {
        return new self(self::BLOCKING, $title, $detail);
    }

    public static function irreversible(string $title, string $detail): self
    {
        return new self(self::IRREVERSIBLE, $title, $detail);
    }

    public static function budget(string $title, string $detail): self
    {
        return new self(self::BUDGET, $title, $detail);
    }

    public static function advisory(string $title, string $detail): self
    {
        return new self(self::ADVISORY, $title, $detail);
    }

    /** Tailwind accent for the preview panel. */
    public function toneClass(): string
    {
        return match ($this->level) {
            self::BLOCKING => 'border-rose-300 bg-rose-50 text-rose-800 dark:border-rose-800 dark:bg-rose-500/10 dark:text-rose-300',
            self::IRREVERSIBLE => 'border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-800 dark:bg-amber-500/10 dark:text-amber-300',
            self::BUDGET => 'border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-800 dark:bg-amber-500/10 dark:text-amber-300',
            default => 'border-gray-200 bg-gray-50 text-gray-700 dark:border-gray-700 dark:bg-gray-800/50 dark:text-gray-300',
        };
    }

    /** @return array<string, string> */
    public function toArray(): array
    {
        return ['level' => $this->level, 'title' => $this->title, 'detail' => $this->detail];
    }
}
