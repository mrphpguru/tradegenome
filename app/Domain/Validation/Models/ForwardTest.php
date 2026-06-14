<?php

namespace App\Domain\Validation\Models;

use App\Domain\Validation\Enums\ForwardTestStatus;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A deployed forward test (Validation context, FT-1): a strategy paper-traded forward on
 * post-deployment candles, with its ruleset / cost model / in-sample baseline frozen at deploy.
 * The snapshot ledger is the durable performance record.
 */
class ForwardTest extends Model
{
    protected $fillable = [
        'user_id', 'strategy_definition_id', 'instrument', 'granularity',
        'ruleset_snapshot', 'cost_model', 'starting_capital', 'baseline',
        'warmup_bars', 'status', 'deployed_at', 'last_evaluated_at',
    ];

    protected function casts(): array
    {
        return [
            'ruleset_snapshot' => 'array',
            'cost_model' => 'array',
            'baseline' => 'array',
            'starting_capital' => 'decimal:2',
            'warmup_bars' => 'integer',
            'status' => ForwardTestStatus::class,
            'deployed_at' => 'immutable_datetime',
            'last_evaluated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<StrategyDefinition, $this> */
    public function strategy(): BelongsTo
    {
        return $this->belongsTo(StrategyDefinition::class, 'strategy_definition_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<ForwardTestSnapshot, $this> */
    public function snapshots(): HasMany
    {
        return $this->hasMany(ForwardTestSnapshot::class)->orderBy('as_of_date');
    }

    public function latestSnapshot(): ?ForwardTestSnapshot
    {
        // reorder() clears the relation's default ASC order — without it the appended DESC is
        // ignored (first ORDER BY column wins) and this returns the *earliest* snapshot.
        return $this->snapshots()->reorder('as_of_date', 'desc')->first();
    }

    public function deployedAt(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->deployed_at);
    }
}
