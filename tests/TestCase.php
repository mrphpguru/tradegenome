<?php

namespace Tests;

use App\Domain\MarketData\Time\MarketContextBinding;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Tests only ever touch the in-memory SQLite database (phpunit.xml). A cached config (`php artisan config:cache` on a
     * live machine) makes Laravel ignore phpunit.xml, and RefreshDatabase then wipes the REAL database — it did, on the
     * T40, 23 Nov 2026. So the app is checked before any test trait (RefreshDatabase) runs, and nothing starts otherwise.
     */
    public function createApplication()
    {
        $app = parent::createApplication();
        $conn = $app['config']->get('database.default');
        $db = $app['config']->get("database.connections.{$conn}.database");
        if ($conn !== 'sqlite' || $db !== ':memory:' || $app->configurationIsCached()) {
            fwrite(STDERR, "\nREFUSED: tests run only on the in-memory SQLite database (got {$conn} / {$db}"
                .($app->configurationIsCached() ? ', config is cached — never run tests on a live machine' : '').").\n");
            exit(1);
        }

        return $app;
    }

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
