<?php

namespace App\Domain\Seeds\Sets;

use App\Domain\Seeds\Clock\DeterministicClock;
use App\Domain\Seeds\Contracts\CanonicalPersona;
use App\Domain\Seeds\Models\SeedProvenance;
use App\Domain\Seeds\Support\EnvironmentGuard;
use App\Domain\Seeds\Support\ProvenanceRecorder;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final class GoldenAnalyticalSet
{
    public const SEED_EMAIL_DOMAIN = '@tradegenome.test';
    public const SCENARIO_TAG = 'golden_set';

    public function __construct(
        private readonly SeedRegistry $registry,
        private readonly ProvenanceRecorder $recorder,
    ) {
    }

    public function apply(?DeterministicClock $clock = null): array
    {
        EnvironmentGuard::assertNotProduction();

        $clock ??= DeterministicClock::default();
        $summary = [];

        DB::transaction(function () use ($clock, &$summary): void {
            foreach ($this->registry->personas() as $persona) {
                $user = $this->ensureUser($persona, $clock->daysAgo(90));
                $summary[$persona->id()] = [
                    'user_id' => $user->id,
                    'scenarios' => [],
                ];

                foreach ($persona->scenariosFor($clock) as $scenario) {
                    $scenario->build($user, $clock);
                    $summary[$persona->id()]['scenarios'][] = $scenario->id();
                }
            }
        });

        return $summary;
    }

    public function reset(): int
    {
        EnvironmentGuard::assertNotProduction();

        $removed = 0;

        DB::transaction(function () use (&$removed): void {
            $userIds = User::query()
                ->where('email', 'like', '%'.self::SEED_EMAIL_DOMAIN)
                ->pluck('id');

            foreach ($userIds as $userId) {
                SeedProvenance::query()
                    ->where('entity_type', 'user')
                    ->where('entity_id', $userId)
                    ->delete();
            }

            $removed = User::query()
                ->whereIn('id', $userIds)
                ->delete();

            SeedProvenance::query()
                ->where('seed_source', ProvenanceRecorder::SOURCE)
                ->delete();
        });

        return $removed;
    }

    private function ensureUser(CanonicalPersona $persona, CarbonImmutable $createdAt): User
    {
        $existing = User::query()->where('email', $persona->email())->first();

        if ($existing !== null) {
            return $existing;
        }

        $user = User::query()->create([
            'name'       => $persona->name(),
            'email'      => $persona->email(),
            'password'   => Hash::make('password'),
            'timezone'   => DeterministicClock::TIMEZONE,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        $this->recorder->record(
            $user,
            scenario: self::SCENARIO_TAG,
            persona: $persona->id(),
            payload: ['archetype' => $persona->name()],
            seededAt: $createdAt,
        );

        return $user;
    }
}
