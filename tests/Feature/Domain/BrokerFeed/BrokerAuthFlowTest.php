<?php

namespace Tests\Feature\Domain\BrokerFeed;

use App\Domain\BrokerFeed\DTOs\BrokerSessionData;
use App\Domain\BrokerFeed\Enums\BrokerProvider;
use App\Domain\BrokerFeed\Enums\BrokerSessionStatus;
use App\Domain\BrokerFeed\Exceptions\BrokerAuthException;
use App\Domain\BrokerFeed\Models\BrokerSession;
use App\Domain\BrokerFeed\Repositories\Contracts\BrokerSessionRepository;
use App\Domain\BrokerFeed\Services\BrokerFeedManager;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BrokerAuthFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('brokerfeed.default', 'smartapi');
        config()->set('brokerfeed.smartapi', [
            'base'        => 'https://smartapi.test',
            'api_key'     => 'TESTKEY',
            'client_code' => 'TESTCODE',
            'mpin'        => '1234',
            'totp_secret' => 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ',
        ]);

        $this->user = User::factory()->create();
    }

    private function manager(): BrokerFeedManager
    {
        return app(BrokerFeedManager::class);
    }

    private function loginOk(): void
    {
        Http::fake([
            '*loginByPassword' => Http::response([
                'status' => true, 'message' => 'SUCCESS', 'errorcode' => '',
                'data' => ['jwtToken' => 'JWT123', 'refreshToken' => 'REF123', 'feedToken' => 'FEED123'],
            ], 200),
        ]);
    }

    public function test_authenticate_stores_an_encrypted_active_session(): void
    {
        $this->loginOk();

        $session = $this->manager()->authenticate($this->user->id);

        $this->assertSame(BrokerSessionStatus::Active, $session->status);
        $this->assertSame('JWT123', $session->jwtToken);
        $this->assertSame('FEED123', $session->feedToken);

        $model = BrokerSession::query()->where('user_id', $this->user->id)->first();
        $this->assertNotNull($model);
        $this->assertSame('JWT123', $model->jwt_token);

        // Stored ciphertext must not equal the plaintext token.
        $raw = DB::table('broker_sessions')->where('id', $model->id)->value('jwt_token');
        $this->assertNotSame('JWT123', $raw);
    }

    public function test_login_sends_credentials_totp_and_private_key(): void
    {
        $this->loginOk();

        $this->manager()->authenticate($this->user->id);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'loginByPassword')
                && $request['clientcode'] === 'TESTCODE'
                && $request['password'] === '1234'
                && preg_match('/^\d{6}$/', (string) $request['totp']) === 1
                && $request->hasHeader('X-PrivateKey', 'TESTKEY');
        });
    }

    public function test_failed_login_marks_session_error_without_retry_storm(): void
    {
        Http::fake([
            '*loginByPassword' => Http::response([
                'status' => false, 'message' => 'Invalid totp', 'errorcode' => 'AB1050', 'data' => null,
            ], 200),
        ]);

        try {
            $this->manager()->authenticate($this->user->id);
            $this->fail('Expected BrokerAuthException.');
        } catch (BrokerAuthException $e) {
            // expected
        }

        $model = BrokerSession::query()->where('user_id', $this->user->id)->first();
        $this->assertSame(BrokerSessionStatus::Error, $model->status);
        $this->assertNotNull($model->last_error);

        Http::assertSentCount(1);
    }

    public function test_ensure_fresh_reuses_a_session_issued_today_without_relogin(): void
    {
        app(BrokerSessionRepository::class)->store(new BrokerSessionData(
            userId: $this->user->id,
            provider: BrokerProvider::SmartApi,
            clientCode: 'TESTCODE',
            jwtToken: 'EXISTING',
            refreshToken: 'REF',
            feedToken: 'FEED',
            status: BrokerSessionStatus::Active,
            issuedAt: CarbonImmutable::now(),
            expiresAt: null,
        ));

        Http::fake();

        $session = $this->manager()->ensureFresh($this->user->id);

        $this->assertSame('EXISTING', $session->jwtToken);
        Http::assertNothingSent();
    }

    public function test_ensure_fresh_refreshes_a_stale_session_via_generate_tokens(): void
    {
        app(BrokerSessionRepository::class)->store(new BrokerSessionData(
            userId: $this->user->id,
            provider: BrokerProvider::SmartApi,
            clientCode: 'TESTCODE',
            jwtToken: 'OLDJWT',
            refreshToken: 'OLDREF',
            feedToken: 'OLDFEED',
            status: BrokerSessionStatus::Active,
            issuedAt: CarbonImmutable::now()->subDay(),
            expiresAt: null,
        ));

        Http::fake([
            '*generateTokens' => Http::response([
                'status' => true, 'message' => 'SUCCESS', 'errorcode' => '',
                'data' => ['jwtToken' => 'NEWJWT', 'refreshToken' => 'NEWREF', 'feedToken' => 'NEWFEED'],
            ], 200),
        ]);

        $session = $this->manager()->ensureFresh($this->user->id);

        $this->assertSame('NEWJWT', $session->jwtToken);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'generateTokens'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'loginByPassword'));
    }

    public function test_session_is_scoped_to_its_user(): void
    {
        $other = User::factory()->create();
        $this->loginOk();

        $this->manager()->authenticate($this->user->id);

        $repo = app(BrokerSessionRepository::class);
        $this->assertNotNull($repo->current($this->user->id, BrokerProvider::SmartApi));
        $this->assertNull($repo->current($other->id, BrokerProvider::SmartApi));
    }
}
