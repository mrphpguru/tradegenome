<?php

namespace App\Domain\Seeds\Clock;

use Carbon\CarbonImmutable;

final class DeterministicClock
{
    public const ANCHOR = '2026-05-15 09:00:00';
    public const TIMEZONE = 'Asia/Kolkata';

    public const SESSION_OPEN_HOUR = 9;
    public const SESSION_OPEN_MINUTE = 15;
    public const SESSION_CLOSE_HOUR = 15;
    public const SESSION_CLOSE_MINUTE = 30;

    public function __construct(public readonly CarbonImmutable $anchor)
    {
    }

    public static function default(): self
    {
        return new self(CarbonImmutable::parse(self::ANCHOR, self::TIMEZONE));
    }

    public static function withAnchor(string $anchor): self
    {
        return new self(CarbonImmutable::parse($anchor, self::TIMEZONE));
    }

    public function daysAgo(int $days): CarbonImmutable
    {
        return $this->anchor->subDays($days);
    }

    public function dayOffsetAt(int $dayOffset, int $hour, int $minute): CarbonImmutable
    {
        return $this->anchor
            ->addDays($dayOffset)
            ->setTime($hour, $minute, 0);
    }

    public function nextTradingDay(CarbonImmutable $from): CarbonImmutable
    {
        $candidate = $from->addDay();

        while ($candidate->isWeekend()) {
            $candidate = $candidate->addDay();
        }

        return $candidate;
    }

    public function sessionOpen(int $dayOffset): CarbonImmutable
    {
        return $this->skipWeekend(
            $this->dayOffsetAt($dayOffset, self::SESSION_OPEN_HOUR, self::SESSION_OPEN_MINUTE),
        );
    }

    public function sessionClose(int $dayOffset): CarbonImmutable
    {
        return $this->skipWeekend(
            $this->dayOffsetAt($dayOffset, self::SESSION_CLOSE_HOUR, self::SESSION_CLOSE_MINUTE),
        );
    }

    private function skipWeekend(CarbonImmutable $moment): CarbonImmutable
    {
        $hour = $moment->hour;
        $minute = $moment->minute;

        while ($moment->isWeekend()) {
            $moment = $moment->addDay();
        }

        return $moment->setTime($hour, $minute, 0);
    }
}
