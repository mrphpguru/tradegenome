<?php

namespace App\Domain\PublicLab\Repositories\Eloquent;

use App\Domain\PublicLab\Enums\ChallengeChoice;
use App\Domain\PublicLab\Enums\LabRequestStatus;
use App\Domain\PublicLab\Models\LabChallengeAnswer;
use App\Domain\PublicLab\Models\LabPrediction;
use App\Domain\PublicLab\Models\LabRequestVote;
use App\Domain\PublicLab\Models\LabRuleFlag;
use App\Domain\PublicLab\Models\LabTestRequest;
use App\Domain\PublicLab\Repositories\Contracts\LabEngagementRepository;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class EloquentLabEngagementRepository implements LabEngagementRepository
{
    public function requestQueue(int $limit = 20): Collection
    {
        return LabTestRequest::query()
            ->whereIn('status', [LabRequestStatus::Queued, LabRequestStatus::Testing])
            ->orderByDesc('votes')->orderBy('id')
            ->limit($limit)->get();
    }

    public function submitRequest(string $url, string $visitor, ?string $creditName): LabTestRequest
    {
        $request = LabTestRequest::query()->firstOrCreate(
            ['url' => $url],
            ['visitor' => $visitor, 'credit_name' => $creditName, 'status' => LabRequestStatus::Queued, 'votes' => 0],
        );
        $this->vote($request->id, $visitor);

        return $request->refresh();
    }

    public function vote(int $requestId, string $visitor): bool
    {
        return DB::transaction(function () use ($requestId, $visitor) {
            $vote = LabRequestVote::query()->firstOrCreate(['lab_test_request_id' => $requestId, 'visitor' => $visitor]);
            if (! $vote->wasRecentlyCreated) {
                return false;
            }
            LabTestRequest::query()->whereKey($requestId)->increment('votes');

            return true;
        });
    }

    public function votedBy(string $visitor): array
    {
        return LabRequestVote::query()->where('visitor', $visitor)->pluck('lab_test_request_id')->map(fn ($id) => (int) $id)->all();
    }

    public function predict(string $strategyKey, string $visitor, bool $holdsUp, ?string $winBand): LabPrediction
    {
        return LabPrediction::query()->firstOrCreate(
            ['strategy_key' => $strategyKey, 'visitor' => $visitor],
            ['holds_up' => $holdsUp, 'win_band' => $winBand],
        );
    }

    public function predictionOf(string $strategyKey, string $visitor): ?LabPrediction
    {
        return LabPrediction::query()->where('strategy_key', $strategyKey)->where('visitor', $visitor)->first();
    }

    public function guessedBy(string $visitor): array
    {
        return LabPrediction::query()->where('visitor', $visitor)->pluck('strategy_key')->all();
    }

    public function predictionCrowd(string $strategyKey): array
    {
        $row = LabPrediction::query()->where('strategy_key', $strategyKey)
            ->selectRaw('count(*) as total, sum(case when holds_up then 1 else 0 end) as yes')->first();
        $total = (int) ($row->total ?? 0);

        return ['total' => $total, 'holds_up_pct' => $total ? round(100 * (int) $row->yes / $total, 1) : null];
    }

    public function answerChallenge(string $replayKey, string $visitor, ChallengeChoice $choice): void
    {
        LabChallengeAnswer::query()->firstOrCreate(['replay_key' => $replayKey, 'visitor' => $visitor], ['choice' => $choice]);
    }

    public function challengeCrowd(string $replayKey): array
    {
        $row = LabChallengeAnswer::query()->where('replay_key', $replayKey)
            ->selectRaw("count(*) as total, sum(case when choice = 'take' then 1 else 0 end) as took")->first();
        $total = (int) ($row->total ?? 0);

        return ['total' => $total, 'take_pct' => $total ? round(100 * (int) $row->took / $total, 1) : null];
    }

    public function flagRule(string $strategyKey, string $version, string $step, string $sourceSays, ?string $videoTime, ?string $creditName, string $visitor): LabRuleFlag
    {
        return LabRuleFlag::query()->create([
            'strategy_key' => $strategyKey, 'version' => $version, 'step' => $step, 'source_says' => $sourceSays,
            'video_time' => $videoTime, 'credit_name' => $creditName, 'visitor' => $visitor,
        ]);
    }

    public function flags(string $strategyKey): Collection
    {
        return LabRuleFlag::query()->where('strategy_key', $strategyKey)->latest('id')->limit(50)->get();
    }
}
