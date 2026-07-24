<?php

namespace Tests\Feature\Domain\BrokerFeed;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FyersConnectCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'fyers.sidecar_url' => 'http://fyers-sidecar.test',
            'fyers.sidecar_secret' => 'shhh',
        ]);
    }

    public function test_successful_totp_login_reports_success(): void
    {
        Http::fake([
            'http://fyers-sidecar.test/session/login' => Http::response(
                ['logged_in' => true, 'via' => 'totp', 'has_token' => true],
                200,
            ),
        ]);

        $this->artisan('fyers:connect')
            ->expectsOutputToContain('Fyers connected via totp')
            ->assertSuccessful();
    }

    public function test_failed_login_fails_the_command(): void
    {
        Http::fake([
            'http://fyers-sidecar.test/session/login' => Http::response(
                ['detail' => 'fyers TOTP login failed: verify_otp failed'],
                400,
            ),
        ]);

        $this->artisan('fyers:connect')->assertFailed();
    }
}
