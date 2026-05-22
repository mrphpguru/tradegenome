<?php

namespace Tests\Feature\Domain\Seeds;

use App\Domain\Behavior\Enums\BehavioralSignalType;
use App\Domain\Behavior\Models\BehavioralSignal;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Review\Models\ExecutionReviewVersion;
use App\Domain\Seeds\Models\SeedProvenance;
use App\Domain\Seeds\Personas\AlicePersona;
use App\Domain\Seeds\Personas\BobPersona;
use App\Domain\Seeds\Personas\CarolPersona;
use App\Domain\Seeds\Personas\DavePersona;
use App\Domain\Seeds\Personas\EvePersona;
use App\Domain\Seeds\Sets\GoldenAnalyticalSet;
use App\Domain\Seeds\Verifiers\GoldenSetVerifier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GoldenAnalyticalSetTest extends TestCase
{
    use RefreshDatabase;

    public function test_apply_creates_all_five_personas(): void
    {
        app(GoldenAnalyticalSet::class)->apply();

        foreach ([AlicePersona::ID, BobPersona::ID, CarolPersona::ID, DavePersona::ID, EvePersona::ID] as $id) {
            $email = $id.'@tradegenome.test';
            $this->assertNotNull(
                User::query()->where('email', $email)->first(),
                "Persona '{$id}' user missing.",
            );
        }
    }

    public function test_carol_satisfies_averaging_loser_invariants(): void
    {
        app(GoldenAnalyticalSet::class)->apply();
        $carol = User::query()->where('email', 'carol@tradegenome.test')->firstOrFail();

        $this->assertGreaterThanOrEqual(
            3,
            StrategyExecution::query()->where('user_id', $carol->id)->where('status', ExecutionStatus::Closed->value)->count(),
        );

        $this->assertGreaterThanOrEqual(
            3,
            BehavioralSignal::query()
                ->where('user_id', $carol->id)
                ->where('type', BehavioralSignalType::AveragedLoser->value)
                ->count(),
        );

        $this->assertGreaterThanOrEqual(
            3,
            ExecutionReviewVersion::query()
                ->whereHas('review', fn ($q) => $q->where('user_id', $carol->id))
                ->where('discipline_score', '<=', 2)
                ->count(),
        );
    }

    public function test_every_seeded_entity_has_provenance_row(): void
    {
        app(GoldenAnalyticalSet::class)->apply();
        $carol = User::query()->where('email', 'carol@tradegenome.test')->firstOrFail();

        $executionIds = StrategyExecution::query()->where('user_id', $carol->id)->pluck('id');
        foreach ($executionIds as $id) {
            $this->assertDatabaseHas('seed_provenance', [
                'entity_type' => 'execution',
                'entity_id'   => $id,
                'seed_source' => 'sd1',
            ]);
        }
    }

    public function test_apply_is_deterministic_across_runs(): void
    {
        app(GoldenAnalyticalSet::class)->apply();

        $firstSnapshot = StrategyExecution::query()
            ->orderBy('planned_at')
            ->get(['planned_at', 'opened_at', 'closed_at', 'symbol', 'realized_pnl'])
            ->map(fn ($e) => [
                $e->planned_at->toIso8601String(),
                $e->opened_at?->toIso8601String(),
                $e->closed_at?->toIso8601String(),
                $e->symbol,
                (string) $e->realized_pnl,
            ])
            ->toArray();

        app(GoldenAnalyticalSet::class)->reset();
        app(GoldenAnalyticalSet::class)->apply();

        $secondSnapshot = StrategyExecution::query()
            ->orderBy('planned_at')
            ->get(['planned_at', 'opened_at', 'closed_at', 'symbol', 'realized_pnl'])
            ->map(fn ($e) => [
                $e->planned_at->toIso8601String(),
                $e->opened_at?->toIso8601String(),
                $e->closed_at?->toIso8601String(),
                $e->symbol,
                (string) $e->realized_pnl,
            ])
            ->toArray();

        $this->assertSame($firstSnapshot, $secondSnapshot);
    }

    public function test_reset_wipes_only_seed_users(): void
    {
        $real = User::factory()->create(['email' => 'someone@real.example']);

        app(GoldenAnalyticalSet::class)->apply();
        $removed = app(GoldenAnalyticalSet::class)->reset();

        $this->assertGreaterThan(0, $removed);
        $this->assertNotNull(User::query()->find($real->id));
        $this->assertSame(0, User::query()->where('email', 'like', '%@tradegenome.test')->count());
        $this->assertSame(0, SeedProvenance::query()->count());
    }

    public function test_verifier_passes_after_apply(): void
    {
        app(GoldenAnalyticalSet::class)->apply();

        $result = app(GoldenSetVerifier::class)->verify();

        $this->assertTrue($result['ok'], 'Verifier failed: '.implode(' | ', $result['failures']));
        $this->assertNotEmpty($result['checks']);
    }

    public function test_verifier_reports_signal_invariant_breakage(): void
    {
        app(GoldenAnalyticalSet::class)->apply();

        BehavioralSignal::query()
            ->whereHas('user', fn ($q) => $q->where('email', 'carol@tradegenome.test'))
            ->first()
            ->update(['artifact_hash' => null]);

        $result = app(GoldenSetVerifier::class)->verify();

        $this->assertFalse($result['ok']);
        $this->assertNotEmpty(array_filter(
            $result['failures'],
            fn (string $f) => str_contains($f, 'null artifact_hash'),
        ));
    }

    public function test_replay_integrity_passes_for_all_seeded_closed_executions(): void
    {
        app(GoldenAnalyticalSet::class)->apply();

        $result = app(\App\Domain\Seeds\Verifiers\ReplayIntegrityChecker::class)->check();

        $this->assertTrue($result['ok'], 'Replay integrity failed: '.json_encode($result['mismatches']));
        $this->assertGreaterThan(0, $result['checked']);
    }

    public function test_verifier_reports_replay_mismatch(): void
    {
        app(GoldenAnalyticalSet::class)->apply();

        $carolId = User::query()->where('email', 'carol@tradegenome.test')->value('id');
        \App\Domain\Execution\Models\StrategyExecution::query()
            ->where('user_id', $carolId)
            ->where('status', \App\Domain\Execution\Enums\ExecutionStatus::Closed->value)
            ->first()
            ->update(['realized_pnl' => '99999.99']);

        $result = app(GoldenSetVerifier::class)->verify();

        $this->assertFalse($result['ok']);
        $this->assertNotEmpty(array_filter(
            $result['failures'],
            fn (string $f) => str_contains($f, 'replay_integrity'),
        ));
    }

    public function test_verifier_reports_count_breakage(): void
    {
        app(GoldenAnalyticalSet::class)->apply();

        $carolId = User::query()->where('email', 'carol@tradegenome.test')->value('id');
        \App\Domain\Execution\Models\StrategyExecution::query()
            ->where('user_id', $carolId)
            ->whereHas('strategyVersion.strategy', fn ($q) => $q->where('name', 'Gold Intraday Momentum'))
            ->delete();

        $result = app(GoldenSetVerifier::class)->verify();

        $this->assertFalse($result['ok']);
        $this->assertNotEmpty(array_filter(
            $result['failures'],
            fn (string $f) => str_contains($f, 'oversized_position') || str_contains($f, 'closed_executions'),
        ));
    }
}
