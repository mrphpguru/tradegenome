<?php

namespace App\Domain\Seeds\Verifiers;

use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Services\AnalyticsService;
use App\Domain\Analytics\Support\PeriodFactory;
use App\Domain\Behavior\Enums\BehavioralSignalStatus;
use App\Domain\Behavior\Enums\BehavioralSignalTier;
use App\Domain\Behavior\Enums\BehavioralSignalType;
use App\Domain\Behavior\Models\BehavioralSignal;
use App\Domain\Evidence\Models\ExecutionEvidence;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Review\Models\ExecutionReviewVersion;
use App\Domain\Seeds\Clock\DeterministicClock;
use App\Domain\Seeds\Models\SeedProvenance;
use App\Domain\Seeds\Personas\AlicePersona;
use App\Domain\Seeds\Personas\BobPersona;
use App\Domain\Seeds\Personas\CarolPersona;
use App\Domain\Seeds\Personas\DavePersona;
use App\Domain\Seeds\Personas\EvePersona;
use App\Domain\Seeds\Personas\LegacyAnomalousTraderPersona;
use App\Domain\Seeds\Personas\LegacyCleanTraderPersona;
use App\Domain\Seeds\Sets\SeedRegistry;
use App\Domain\Seeds\Support\ProvenanceRecorder;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Models\Trade;
use App\Models\User;

final class GoldenSetVerifier
{
    public function __construct(
        private readonly SeedRegistry $registry,
        private readonly ProvenanceRecorder $recorder,
        private readonly AnalyticsService $analytics,
        private readonly PeriodFactory $periods,
        private readonly ReplayIntegrityChecker $replayIntegrity,
    ) {
    }

    /** @return array{ok: bool, failures: array<int, string>, checks: array<int, string>} */
    public function verify(): array
    {
        $failures = [];
        $checks = [];

        $expectedEmails = [
            AlicePersona::ID                  => 'alice@tradegenome.test',
            BobPersona::ID                    => 'bob@tradegenome.test',
            CarolPersona::ID                  => 'carol@tradegenome.test',
            DavePersona::ID                   => 'dave@tradegenome.test',
            EvePersona::ID                    => 'eve@tradegenome.test',
            LegacyCleanTraderPersona::ID      => 'legacy-clean-trader@tradegenome.test',
            LegacyAnomalousTraderPersona::ID  => 'legacy-anomalous-trader@tradegenome.test',
        ];

        foreach ($expectedEmails as $personaId => $email) {
            $user = User::query()->where('email', $email)->first();
            if ($user === null) {
                $failures[] = "Persona '{$personaId}' user missing (expected email {$email}).";
                continue;
            }
            $checks[] = "persona:{$personaId} present (user #{$user->id})";

            $provenance = SeedProvenance::query()
                ->where('entity_type', 'user')
                ->where('entity_id', $user->id)
                ->first();

            if ($provenance === null) {
                $failures[] = "Persona '{$personaId}' missing seed_provenance row.";
            }
        }

        $carol = User::query()->where('email', $expectedEmails[CarolPersona::ID])->first();
        if ($carol !== null) {
            $this->checkCarol($carol, $failures, $checks);
        }

        $alice = User::query()->where('email', $expectedEmails[AlicePersona::ID])->first();
        if ($alice !== null) {
            $this->checkAlice($alice, $failures, $checks);
        }

        $eve = User::query()->where('email', $expectedEmails[EvePersona::ID])->first();
        if ($eve !== null) {
            $this->checkEve($eve, $failures, $checks);
        }

        $legacyClean = User::query()->where('email', $expectedEmails[LegacyCleanTraderPersona::ID])->first();
        if ($legacyClean !== null) {
            $this->checkLegacyClean($legacyClean, $failures, $checks);
        }

        $legacyAnomalous = User::query()->where('email', $expectedEmails[LegacyAnomalousTraderPersona::ID])->first();
        if ($legacyAnomalous !== null) {
            $this->checkLegacyAnomalous($legacyAnomalous, $failures, $checks);
        }

        $this->checkReplayIntegrity($failures, $checks);

        return [
            'ok'       => $failures === [],
            'failures' => $failures,
            'checks'   => $checks,
        ];
    }

    /**
     * @param  array<int, string>  $failures
     * @param  array<int, string>  $checks
     */
    private function checkReplayIntegrity(array &$failures, array &$checks): void
    {
        $result = $this->replayIntegrity->check();

        if ($result['ok']) {
            $checks[] = "replay_integrity.checked={$result['checked']}";
            return;
        }

        foreach ($result['mismatches'] as $m) {
            $failures[] = "replay_integrity: execution#{$m['execution_id']} stored={$m['stored']} recomputed={$m['recomputed']} delta={$m['delta']}.";
        }
    }

    /**
     * @param  array<int, string>  $failures
     * @param  array<int, string>  $checks
     */
    private function checkCarol(User $carol, array &$failures, array &$checks): void
    {
        $closedCount = StrategyExecution::query()
            ->where('user_id', $carol->id)
            ->where('status', ExecutionStatus::Closed->value)
            ->count();

        if ($closedCount < 8) {
            $failures[] = "Carol has only {$closedCount} closed executions (need >=8: 4 averaging + 4 oversized).";
        } else {
            $checks[] = "carol.closed_executions={$closedCount}";
        }

        $avgLoserSignals = BehavioralSignal::query()
            ->where('user_id', $carol->id)
            ->where('type', BehavioralSignalType::AveragedLoser->value)
            ->count();
        if ($avgLoserSignals < 4) {
            $failures[] = "Carol has only {$avgLoserSignals} averaged_loser signals (need >=4).";
        } else {
            $checks[] = "carol.averaged_loser_signals={$avgLoserSignals}";
        }

        $oversizedSignals = BehavioralSignal::query()
            ->where('user_id', $carol->id)
            ->where('type', BehavioralSignalType::OversizedPosition->value)
            ->count();
        if ($oversizedSignals < 4) {
            $failures[] = "Carol has only {$oversizedSignals} oversized_position signals (need >=4).";
        } else {
            $checks[] = "carol.oversized_position_signals={$oversizedSignals}";
        }

        $lowDiscipline = ExecutionReviewVersion::query()
            ->whereHas('review', fn ($q) => $q->where('user_id', $carol->id))
            ->where('discipline_score', '<=', 2)
            ->count();
        if ($lowDiscipline < 8) {
            $failures[] = "Carol has only {$lowDiscipline} low-discipline reviews (need >=8).";
        } else {
            $checks[] = "carol.low_discipline_reviews={$lowDiscipline}";
        }

        $this->checkSignalRowInvariants($carol, 'carol', $failures, $checks);
        $this->checkProvenanceCoverage($carol, 'carol', $failures, $checks);

        $period = $this->personaPeriod();
        $scope = new Scope(userId: $carol->id);
        $behavior = $this->analytics->executionBehavior($period, $scope);

        if ($behavior->sampleSize !== $closedCount) {
            $failures[] = "executionBehavior.sampleSize for Carol is {$behavior->sampleSize}, expected {$closedCount}.";
        } else {
            $checks[] = "carol.analytics.sample={$behavior->sampleSize}";
        }

        $correlation = $this->analytics->signalCorrelation($period, $scope);
        foreach ([BehavioralSignalType::AveragedLoser, BehavioralSignalType::OversizedPosition] as $type) {
            $row = $correlation->row($type);
            if ($row === null) {
                $failures[] = "signalCorrelation has no row for {$type->value} despite seeded signals.";
            } else {
                $checks[] = "carol.analytics.signal_correlation.{$type->value}_present";
            }
        }

        $friction = $this->analytics->workflowFriction($period, $scope);
        if ($friction->totalEvents < 16) {
            $failures[] = "workflowFriction.totalEvents for Carol is {$friction->totalEvents}, expected >=16.";
        } else {
            $checks[] = "carol.analytics.workflow_events={$friction->totalEvents}";
        }
    }

    /**
     * @param  array<int, string>  $failures
     * @param  array<int, string>  $checks
     */
    private function checkAlice(User $alice, array &$failures, array &$checks): void
    {
        $closedCount = StrategyExecution::query()
            ->where('user_id', $alice->id)
            ->where('status', ExecutionStatus::Closed->value)
            ->count();

        if ($closedCount < 4) {
            $failures[] = "Alice has only {$closedCount} closed executions (need >=4).";
        } else {
            $checks[] = "alice.closed_executions={$closedCount}";
        }

        $scaledWinners = BehavioralSignal::query()
            ->where('user_id', $alice->id)
            ->where('type', BehavioralSignalType::ScaledWinner->value)
            ->count();
        if ($scaledWinners < 4) {
            $failures[] = "Alice has only {$scaledWinners} scaled_winner signals (need >=4).";
        } else {
            $checks[] = "alice.scaled_winner_signals={$scaledWinners}";
        }

        $highDiscipline = ExecutionReviewVersion::query()
            ->whereHas('review', fn ($q) => $q->where('user_id', $alice->id))
            ->where('discipline_score', '>=', 4)
            ->count();
        if ($highDiscipline < 4) {
            $failures[] = "Alice has only {$highDiscipline} high-discipline reviews (need >=4).";
        } else {
            $checks[] = "alice.high_discipline_reviews={$highDiscipline}";
        }

        $evidenceCount = ExecutionEvidence::query()
            ->where('user_id', $alice->id)
            ->count();
        if ($evidenceCount < 4) {
            $failures[] = "Alice has only {$evidenceCount} evidence rows (need >=4).";
        } else {
            $checks[] = "alice.evidence_rows={$evidenceCount}";
        }

        $this->checkSignalRowInvariants($alice, 'alice', $failures, $checks);
        $this->checkProvenanceCoverage($alice, 'alice', $failures, $checks);
    }

    /**
     * @param  array<int, string>  $failures
     * @param  array<int, string>  $checks
     */
    private function checkEve(User $eve, array &$failures, array &$checks): void
    {
        $strategyId = Strategy::query()->where('user_id', $eve->id)->value('id');
        if ($strategyId === null) {
            $failures[] = 'Eve has no strategy.';
            return;
        }

        $versionCount = StrategyVersion::query()->where('strategy_id', $strategyId)->count();
        if ($versionCount !== 3) {
            $failures[] = "Eve has {$versionCount} strategy versions (expected 3).";
        } else {
            $checks[] = 'eve.strategy_versions=3';
        }

        $closedCount = StrategyExecution::query()
            ->where('user_id', $eve->id)
            ->where('status', ExecutionStatus::Closed->value)
            ->count();
        if ($closedCount < 14) {
            $failures[] = "Eve has only {$closedCount} closed executions (need >=14).";
        } else {
            $checks[] = "eve.closed_executions={$closedCount}";
        }

        $versions = StrategyVersion::query()
            ->where('strategy_id', $strategyId)
            ->orderBy('version_number')
            ->get();

        $expectancies = [];
        foreach ($versions as $v) {
            $sum = StrategyExecution::query()
                ->where('strategy_version_id', $v->id)
                ->where('status', ExecutionStatus::Closed->value)
                ->sum('realized_pnl');
            $count = StrategyExecution::query()
                ->where('strategy_version_id', $v->id)
                ->where('status', ExecutionStatus::Closed->value)
                ->count();
            if ($count === 0) {
                $failures[] = "Eve strategy v{$v->version_number} has 0 closed executions.";
                continue;
            }
            $expectancies[$v->version_number] = (float) $sum / $count;
        }

        if (count($expectancies) === 3) {
            if ($expectancies[1] < $expectancies[2] && $expectancies[2] < $expectancies[3]) {
                $checks[] = 'eve.expectancy_monotonic_v1<v2<v3';
            } else {
                $exp = json_encode($expectancies);
                $failures[] = "Eve expectancy is not monotonically increasing v1<v2<v3: {$exp}.";
            }
        }

        $this->checkProvenanceCoverage($eve, 'eve', $failures, $checks);
    }

    /**
     * @param  array<int, string>  $failures
     * @param  array<int, string>  $checks
     */
    private function checkLegacyClean(User $user, array &$failures, array &$checks): void
    {
        $count = Trade::query()->where('user_id', $user->id)->count();
        if ($count !== 5) {
            $failures[] = "legacy_clean_trader has {$count} legacy trades (expected 5).";
        } else {
            $checks[] = 'legacy_clean.trades=5';
        }

        $modernCount = StrategyExecution::query()->where('user_id', $user->id)->count();
        if ($modernCount !== 0) {
            $failures[] = "legacy_clean_trader has {$modernCount} modern executions (expected 0).";
        } else {
            $checks[] = 'legacy_clean.modern_executions=0';
        }
    }

    /**
     * @param  array<int, string>  $failures
     * @param  array<int, string>  $checks
     */
    private function checkLegacyAnomalous(User $user, array &$failures, array &$checks): void
    {
        $count = Trade::query()->where('user_id', $user->id)->count();
        if ($count !== 5) {
            $failures[] = "legacy_anomalous_trader has {$count} legacy trades (expected 5).";
        } else {
            $checks[] = 'legacy_anomalous.trades=5';
        }

        $anomalies = SeedProvenance::query()
            ->where('entity_type', 'legacy_trade')
            ->where('seed_persona', 'legacy_anomalous_trader')
            ->whereNotNull('payload')
            ->get()
            ->filter(fn ($row) => ($row->payload['anomaly'] ?? null) !== null)
            ->count();

        if ($anomalies !== 5) {
            $failures[] = "legacy_anomalous_trader has {$anomalies} provenance-tagged anomalies (expected 5).";
        } else {
            $checks[] = 'legacy_anomalous.anomaly_provenance=5';
        }
    }

    /**
     * @param  array<int, string>  $failures
     * @param  array<int, string>  $checks
     */
    private function checkSignalRowInvariants(User $user, string $label, array &$failures, array &$checks): void
    {
        $signals = BehavioralSignal::query()->where('user_id', $user->id)->get();
        if ($signals->isEmpty()) {
            return;
        }

        $wrongStatus = $signals->where('status', '!=', BehavioralSignalStatus::Detected)->count();
        if ($wrongStatus > 0) {
            $failures[] = "{$label} has {$wrongStatus} signals with status != detected.";
        } else {
            $checks[] = "{$label}.signals.all_detected={$signals->count()}";
        }

        $wrongTier = $signals->where('tier', '!=', BehavioralSignalTier::Mechanical)->count();
        if ($wrongTier > 0) {
            $failures[] = "{$label} has {$wrongTier} signals with tier != mechanical.";
        } else {
            $checks[] = "{$label}.signals.all_mechanical_tier";
        }

        $nullHashes = $signals->whereNull('artifact_hash')->count();
        if ($nullHashes > 0) {
            $failures[] = "{$label} has {$nullHashes} signals with null artifact_hash.";
        }

        $hashes = $signals->pluck('artifact_hash')->filter()->values();
        if ($hashes->count() !== $hashes->unique()->count()) {
            $duplicates = $hashes->count() - $hashes->unique()->count();
            $failures[] = "{$label} has {$duplicates} duplicate artifact_hash values across signals.";
        } else {
            $checks[] = "{$label}.signals.artifact_hash_unique={$hashes->count()}";
        }
    }

    /**
     * @param  array<int, string>  $failures
     * @param  array<int, string>  $checks
     */
    private function checkProvenanceCoverage(User $user, string $label, array &$failures, array &$checks): void
    {
        $missing = $this->missingProvenance($user->id);
        if ($missing !== []) {
            $failures[] = "{$label} entities missing provenance: ".implode(', ', $missing);
        } else {
            $checks[] = "{$label}.provenance_coverage=complete";
        }
    }

    /** @return array<int, string> */
    private function missingProvenance(int $userId): array
    {
        $missing = [];

        $executionIds = StrategyExecution::query()->where('user_id', $userId)->pluck('id');
        foreach ($executionIds as $id) {
            if (! SeedProvenance::query()->where('entity_type', 'execution')->where('entity_id', $id)->exists()) {
                $missing[] = "execution#{$id}";
            }
        }

        $signalIds = BehavioralSignal::query()->where('user_id', $userId)->pluck('id');
        foreach ($signalIds as $id) {
            if (! SeedProvenance::query()->where('entity_type', 'signal')->where('entity_id', $id)->exists()) {
                $missing[] = "signal#{$id}";
            }
        }

        return $missing;
    }

    private function personaPeriod(): Period
    {
        $clock = DeterministicClock::default();
        return $this->periods->customRange(
            $clock->daysAgo(120),
            $clock->anchor->addDay(),
            'sd1-window',
        );
    }
}
