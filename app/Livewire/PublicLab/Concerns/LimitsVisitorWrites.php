<?php

namespace App\Livewire\PublicLab\Concerns;

use App\Domain\PublicLab\Support\Visitor;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Visitor writes (guesses, votes, requests, flags, challenge answers) go through /livewire/update, which the /lab
 * route throttle never sees: they are limited here, per visitor and per address. The address limit is wide because
 * Indian mobile networks put many phones behind one address (CGNAT); reading pages is never limited by it.
 */
trait LimitsVisitorWrites
{
    public const WRITES_PER_VISITOR = 20;

    public const WRITES_PER_ADDRESS = 300;

    protected function writeAllowed(): bool
    {
        $request = request();

        return RateLimiter::attempt('lab-write:v:'.Visitor::id($request), self::WRITES_PER_VISITOR, fn () => true, 60)
            && RateLimiter::attempt('lab-write:ip:'.$request->ip(), self::WRITES_PER_ADDRESS, fn () => true, 60);
    }
}
