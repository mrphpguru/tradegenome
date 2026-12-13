<?php

namespace App\Domain\PublicLab\Repositories\Eloquent;

use App\Domain\PublicLab\Enums\ChallengeChoice;
use App\Domain\PublicLab\Enums\LabCommentStatus;
use App\Domain\PublicLab\Enums\LabRequestStatus;
use App\Domain\PublicLab\Models\LabChallengeAnswer;
use App\Domain\PublicLab\Models\LabComment;
use App\Domain\PublicLab\Models\LabCommentMark;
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

    public function myRequests(string $visitor): array
    {
        $line = $this->requestQueue(500)->pluck('id')->all();
        $mine = LabTestRequest::query()->whereIn('status', [LabRequestStatus::Queued, LabRequestStatus::Testing])
            ->where(fn ($q) => $q->where('visitor', $visitor)->orWhereHas('voteRows', fn ($v) => $v->where('visitor', $visitor)))
            ->latest('id')->limit(10)->get();

        return $mine->map(fn (LabTestRequest $r) => ['request' => $r, 'position' => (int) array_search($r->id, $line, true) + 1])->values()->all();
    }

    public function requestFor(string $strategyKey): ?LabTestRequest
    {
        return LabTestRequest::query()->where('strategy_key', $strategyKey)->where('status', LabRequestStatus::Tested)
            ->orderByDesc('votes')->first();
    }

    public function recentlyTested(int $limit = 5): Collection
    {
        return LabTestRequest::query()->where('status', LabRequestStatus::Tested)->whereNotNull('strategy_key')
            ->latest('tested_at')->limit($limit)->get();
    }

    public function setRequestStatus(int $requestId, LabRequestStatus $status, ?string $strategyKey = null): void
    {
        $r = LabTestRequest::query()->findOrFail($requestId);
        $r->status = $status;
        $r->strategy_key = $status === LabRequestStatus::Tested ? $strategyKey : null;
        $r->tested_at = $status === LabRequestStatus::Tested ? now() : null;
        $r->save();
    }

    public function allRequests(int $limit = 200): Collection
    {
        return LabTestRequest::query()
            ->orderByRaw("case when status in ('queued', 'testing') then 0 else 1 end")
            ->orderByDesc('votes')->orderBy('id')->limit($limit)->get();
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

    public function answerChallenge(string $replayKey, string $visitor, ChallengeChoice $choice, ?float $stopMult = null, ?float $outcomeR = null, ?float $ruleR = null): void
    {
        LabChallengeAnswer::query()->firstOrCreate(['replay_key' => $replayKey, 'visitor' => $visitor],
            ['choice' => $choice, 'stop_mult' => $stopMult, 'outcome_r' => $outcomeR, 'rule_r' => $ruleR]);
    }

    public function challengeScore(string $visitor): array
    {
        $row = LabChallengeAnswer::query()->where('visitor', $visitor)->whereNotNull('rule_r')
            ->selectRaw("count(*) as calls,
                sum(case when (choice = 'take' and rule_r > 0) or (choice = 'skip' and rule_r <= 0) then 1 else 0 end) as ok,
                sum(case when choice = 'take' then 1 else 0 end) as taken,
                sum(case when choice = 'take' then outcome_r else 0 end) as taken_r")->first();

        return ['calls' => (int) ($row->calls ?? 0), 'right' => (int) ($row->ok ?? 0), 'taken' => (int) ($row->taken ?? 0), 'taken_r' => round((float) ($row->taken_r ?? 0), 2)];
    }

    public function challengeAnswered(string $replayKey, string $visitor): bool
    {
        return LabChallengeAnswer::query()->where('replay_key', $replayKey)->where('visitor', $visitor)->exists();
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

    public function postComment(string $strategyKey, ?int $entryMs, string $body, ?string $name, string $visitor): LabComment
    {
        return LabComment::query()->create([
            'strategy_key' => $strategyKey, 'entry_ms' => $entryMs, 'visitor' => $visitor, 'name' => $name, 'body' => $body,
            'status' => LabCommentStatus::Shown,
        ]);
    }

    public function comments(string $strategyKey, ?int $entryMs, int $limit = 50): Collection
    {
        return LabComment::query()->where('strategy_key', $strategyKey)
            ->when($entryMs === null, fn ($q) => $q->whereNull('entry_ms'), fn ($q) => $q->where('entry_ms', $entryMs))
            ->where('status', LabCommentStatus::Shown)
            ->orderByDesc('helpful')->orderByDesc('id')->limit($limit)->get();
    }

    public function tradeComments(string $strategyKey, int $limit = 10): Collection
    {
        return LabComment::query()->where('strategy_key', $strategyKey)->whereNotNull('entry_ms')
            ->where('status', LabCommentStatus::Shown)->orderByDesc('id')->limit($limit)->get();
    }

    public function commentCounts(string $strategyKey): array
    {
        $rows = LabComment::query()->where('strategy_key', $strategyKey)->where('status', LabCommentStatus::Shown)
            ->selectRaw('entry_ms, count(*) as n')->groupBy('entry_ms')->pluck('n', 'entry_ms');
        $byTrade = [];
        $own = 0;
        foreach ($rows as $ms => $n) {
            if ($ms === '' || $ms === null) {
                $own = (int) $n;
            } else {
                $byTrade[(int) $ms] = (int) $n;
            }
        }

        return ['strategy' => $own, 'trades' => array_sum($byTrade), 'by_trade' => $byTrade];
    }

    public function markComment(int $commentId, string $kind, string $visitor): bool
    {
        return DB::transaction(function () use ($commentId, $kind, $visitor) {
            $comment = LabComment::query()->lockForUpdate()->find($commentId);
            if (! $comment || $comment->status !== LabCommentStatus::Shown) {
                return false;
            }
            $mark = LabCommentMark::query()->firstOrCreate(['lab_comment_id' => $commentId, 'visitor' => $visitor, 'kind' => $kind]);
            if (! $mark->wasRecentlyCreated) {
                return false;
            }
            if ($kind === 'helpful') {
                $comment->increment('helpful');
            } else {
                $comment->reports++;
                if ($comment->reports >= LabComment::HIDE_AFTER_REPORTS) {
                    $comment->status = LabCommentStatus::Hidden;
                }
                $comment->save();
            }

            return true;
        });
    }

    public function commentsForReview(?string $status, int $limit = 100): Collection
    {
        return LabComment::query()->when($status, fn ($q) => $q->where('status', $status))
            ->orderByDesc('reports')->orderByDesc('id')->limit($limit)->get();
    }

    public function setCommentStatus(int $commentId, LabCommentStatus $status): void
    {
        LabComment::query()->whereKey($commentId)->update(['status' => $status]);
    }
}
