<?php

namespace App\Domain\Strategy\Models;

use App\Domain\Strategy\Enums\SearchStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One "Find a better version" (mockup 129): Sentinel tries many settings of a version and reports what survived. */
class StrategySearch extends Model
{
    protected $fillable = ['strategy_version_id', 'market', 'status', 'plan', 'result', 'tests', 'learn_from', 'learn_to', 'exam_from', 'exam_to',
        'saved_version_id', 'error', 'requested_by', 'started_at', 'finished_at'];

    protected function casts(): array
    {
        return [
            'status' => SearchStatus::class,
            'plan' => 'array',
            'result' => 'array',
            'learn_from' => 'immutable_date',
            'learn_to' => 'immutable_date',
            'exam_from' => 'immutable_date',
            'exam_to' => 'immutable_date',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
        ];
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(StrategyVersion::class, 'strategy_version_id');
    }

    public function savedVersion(): BelongsTo
    {
        return $this->belongsTo(StrategyVersion::class, 'saved_version_id');
    }

    /** The winning combination: setting id => place of its value in the plan; null when nothing survived. */
    public function winner(): ?array
    {
        $w = $this->result['winner'] ?? null;

        return $w === null ? null : array_column($this->result['tests'][$w]['c'], 1, 0);
    }

    public static function folder(): string
    {
        return storage_path('bot-sentinel/strategy-searches');
    }

    public function planFile(): string
    {
        return self::folder().'/plan-'.$this->id.'.json';
    }

    /** @return list<string> everything this search may have left in the folder */
    public function files(): array
    {
        return [$this->planFile(), ...array_map(fn ($k) => self::folder()."/{$k}-{$this->id}.json", ['progress', 'search'])];
    }

    /** What the running search has done so far (Sentinel publiclab/progress.py); empty when it is not running. */
    public function progress(): array
    {
        $file = self::folder().'/progress-'.$this->id.'.json';

        return is_file($file) ? (json_decode((string) @file_get_contents($file), true) ?: []) : [];
    }
}
