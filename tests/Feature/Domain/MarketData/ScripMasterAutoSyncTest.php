<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Identity\Services\FuturesIdentityRegistrar;
use App\Domain\MarketData\Services\ScripMasterSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Scheduled instrument-master sync, and the record that proves it ran.
 *
 * The gap these close: only Kotak was scheduled, so SmartAPI and Fyers refreshed solely when a
 * human clicked — both were twelve days stale before anyone noticed. And the scheduled path wrote
 * no result at all, so the page showed a provider as never-synced even when the schedule had just
 * refreshed it.
 */
class ScripMasterAutoSyncTest extends TestCase
{
    use RefreshDatabase;

    /** Not a real provider: the recording path is under test, not any importer or its network calls. */
    private const PROVIDER = "__test__";

    /** All three providers are on the schedule now, not just Kotak. */
    public function test_every_provider_is_scheduled(): void
    {
        $scheduled = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->map(fn ($e) => $e->command ?? '')
            ->implode("\n");

        $this->assertStringContainsString('instruments:sync-kotak', $scheduled);
        $this->assertStringContainsString('--provider=smartapi --auto', $scheduled);
        $this->assertStringContainsString('--provider=fyers --auto', $scheduled);
        $this->assertStringContainsString('market:seed-futures-identity --no-policies', $scheduled);
    }

    /** An automatic run is recorded separately, so a manual click cannot masquerade as one. */
    public function test_an_automatic_run_is_recorded_apart_from_a_manual_one(): void
    {
        $sync = app(ScripMasterSyncService::class);

        // A bogus provider key fails fast inside the service and still records. The RECORDING is
        // what is under test; invoking a real importer would download a provider's entire scrip
        // master over the network, which is neither this test's subject nor its business.
        $sync->sync(self::PROVIDER, ScripMasterSyncService::TRIGGER_MANUAL);

        $this->assertNull($sync->lastAutomatic(self::PROVIDER),
            'a manual sync must leave no trace of automation');

        $this->assertSame('manual', Cache::get(ScripMasterSyncService::RESULT_KEY.self::PROVIDER)['trigger']);

        $sync->sync(self::PROVIDER, ScripMasterSyncService::TRIGGER_AUTO);

        $auto = $sync->lastAutomatic(self::PROVIDER);
        $this->assertNotNull($auto, 'the scheduled run leaves its own marker');
        $this->assertArrayHasKey('at', $auto);
        $this->assertSame('auto', Cache::get(ScripMasterSyncService::RESULT_KEY.self::PROVIDER)['trigger']);
    }

    /** A later manual click must not erase the evidence that the schedule is alive. */
    public function test_a_manual_run_does_not_erase_the_automatic_marker(): void
    {
        $sync = app(ScripMasterSyncService::class);

        $sync->sync(self::PROVIDER, ScripMasterSyncService::TRIGGER_AUTO);
        $autoAt = $sync->lastAutomatic(self::PROVIDER)['at'];

        $sync->sync(self::PROVIDER, ScripMasterSyncService::TRIGGER_MANUAL);

        $this->assertSame($autoAt, $sync->lastAutomatic(self::PROVIDER)['at'],
            'the automatic marker survives a manual sync');
    }

    /**
     * The rule that makes scheduling futures identity safe: identity must never imply collection.
     *
     * The registrar also creates collection policies, which is why it was never scheduled. With
     * --no-policies it registers identity and nothing else, so an unattended run cannot switch on
     * collection for an asset someone merely added to config.
     */
    public function test_scheduled_futures_identity_creates_no_collection_policy(): void
    {
        $before = DB::table('collection_policies')->count();

        app(FuturesIdentityRegistrar::class)->register(null, false, createPolicies: false);

        $this->assertSame($before, DB::table('collection_policies')->count());
    }

    /** And the command exposes it, so the scheduler is not relying on a default. */
    public function test_the_command_accepts_no_policies(): void
    {
        $before = DB::table('collection_policies')->count();

        Artisan::call('market:seed-futures-identity', ['--no-policies' => true, '--dry' => true]);

        $this->assertSame($before, DB::table('collection_policies')->count());
    }
}
