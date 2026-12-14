<?php

namespace App\Domain\Strategy\Models;

use App\Domain\Strategy\Enums\StrategyStage;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One stage decision on a rule version and market (mockup 115); the newest row is the current stage. */
class StrategyStageChange extends Model
{
    protected $fillable = ['strategy_version_id', 'market', 'stage', 'note', 'decided_by'];

    protected function casts(): array
    {
        return ['stage' => StrategyStage::class];
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(StrategyVersion::class, 'strategy_version_id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public static function current(int $versionId, string $market): ?self
    {
        return self::where('strategy_version_id', $versionId)->where('market', $market)->latest('id')->first();
    }
}
