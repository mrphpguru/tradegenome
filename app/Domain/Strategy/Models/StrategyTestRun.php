<?php

namespace App\Domain\Strategy\Models;

use App\Domain\Strategy\Enums\TestRunStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One "Test now" of a stored rule version (mockup 115): queued by the owner, run by Sentinel's bench on the T40. */
class StrategyTestRun extends Model
{
    public const OFFICIAL = 'official';

    public const EXPLORE = 'explore';

    /** One single change of a version, measured on its own (mockup 128): never a result of the strategy, so no query sees it unless it asks. */
    public const CHANGE = 'change';

    /** The days of a finished final exam, trade by trade (owner 27 Dec 2026): shown apart from the backtest, so no query of results sees it either. */
    public const EXAM = 'exam';

    private const SCOPE = 'results';

    protected static function booted(): void
    {
        static::addGlobalScope(self::SCOPE, fn (Builder $q) => $q->whereNotIn($q->qualifyColumn('kind'), [self::CHANGE, self::EXAM]));
    }

    /** @return Builder<self> every run, the single-change checks and the exam days too */
    public static function withChanges(): Builder
    {
        return static::withoutGlobalScope(self::SCOPE);
    }

    protected $fillable = ['strategy_version_id', 'market', 'second_market', 'period', 'kind', 'from_date', 'to_date',
        'status', 'result', 'error', 'requested_by', 'started_at', 'finished_at', 'change'];

    protected function casts(): array
    {
        return [
            'from_date' => 'immutable_date',
            'to_date' => 'immutable_date',
            'status' => TestRunStatus::class,
            'result' => 'array',
            'change' => 'array',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
        ];
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(StrategyVersion::class, 'strategy_version_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function isOfficial(): bool
    {
        return $this->kind === self::OFFICIAL;
    }
}
