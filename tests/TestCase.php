<?php

namespace Tests;

use App\Domain\MarketData\Time\MarketContextBinding;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Tests get a LIVE market context by default, mirroring what EstablishMarketContext does for
     * every web request.
     *
     * Without this, `Livewire::test()` and direct read-model tests bypass HTTP middleware and would
     * hit MarketContextBindingException — not because anything is wrong, but because nothing had
     * declared the instant. Defaulting to LIVE keeps the existing suite meaningful while leaving
     * REPLAY where it belongs: something a test has to ask for explicitly, never something it can
     * drift into.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(MarketContextBinding::class)->bindLive();
    }
}
