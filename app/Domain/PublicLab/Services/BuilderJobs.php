<?php

namespace App\Domain\PublicLab\Services;

use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Strategy\Support\RuleEngine;
use App\Domain\Strategy\Support\ViewerLink;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Throwable;

/**
 * The strategy builder's questions to Sentinel (SB-3 §4f): a chart preview of the rule on screen, or a draft from a
 * video link. Jobs go on the Redis list builder:jobs; Sentinel's builder job (publiclab/builder.py) writes the answer
 * to builder:result:<id> for 15 minutes. Both keys carry Laravel's Redis prefix, which the job reads from the same .env.
 */
class BuilderJobs
{
    public const JOBS = 'builder:jobs';

    public const RESULT = 'builder:result:';

    /** Stories kept a day by the builder job (publiclab/builder.py STORY), per version, signal, market, rule engine and story version. */
    public const STORY = 'builder:story:';

    /** The Story of a paper trade, made and kept fresh by Sentinel itself (alerts/stories.py STORY): read first. */
    public const PAPER_STORY = 'sentinel:story:';

    /** @return string|null the job id, or null when Redis can't be reached */
    public function preview(array $ir, int $user): ?string
    {
        return $this->push(['kind' => 'preview', 'user' => $user, 'ir' => $ir]);
    }

    /** The rule's option legs on the newest stored chain (multi-leg plan M2): strikes, premiums, the chain around ATM. */
    public function legs(array $ir, int $user): ?string
    {
        return $this->push(['kind' => 'legs', 'user' => $user, 'ir' => $ir]);
    }

    /**
     * The ₹ each trade of a finished option test needed at its entry (THE margin library, options/margin.py): ['margins' =>
     * list] when kept, else ['job' => id] to poll with result(), or null when Redis can't be reached.
     *
     * @param  list<array>  $legs  one entry per trade: its legs as the test stored them
     * @return array{margins?: list<?float>, job?: string}|null
     */
    public function margins(int $run, array $legs, string $underlying, int $user): ?array
    {
        $key = 'builder:margins:'.$run.':'.md5((string) json_encode([$legs, file_get_contents(base_path('config/margin_rules.json'))]));
        try {
            $hit = json_decode((string) Redis::get($key), true);
        } catch (Throwable) {
            return null;
        }
        if (is_array($hit['margins'] ?? null)) {
            return ['margins' => $hit['margins']];
        }
        $id = $this->push(['kind' => 'margins', 'user' => $user, 'underlying' => $underlying, 'trades' => $legs, 'keep' => $key]);

        return $id === null ? null : ['job' => $id];
    }

    /** Test a draft's reading set again (the factory, SB-4 P3); the verdict lands on the draft. */
    public function factory(int $draftId, int $user): ?string
    {
        return $this->push(['kind' => 'factory', 'user' => $user, 'draft_id' => $draftId]);
    }

    public function video(string $url, int $user): ?string
    {
        return $this->push(['kind' => 'video', 'user' => $user, 'url' => $url]);
    }

    /**
     * One tested or paper trade's Story (owner 24 Dec 2026: the rule's own indicators in each trade story, made by
     * Sentinel's builder job, never in a chart viewer). A story made before comes back at once: ['story' => answer];
     * otherwise ['job' => id] to poll with result(), or null when Redis can't be reached. $words: setup step id => the
     * builder's own start sentence (IrRenderer::plainStart), told in that step of the story.
     *
     * @return array{story?: array, job?: string}|null
     */
    public function story(int $version, int $confMs, ?string $market, int $user, array $words = []): ?array
    {
        try {
            $raw = Redis::get(self::paperStoryKey($version, $confMs, $market)) ?: Redis::get(self::storyKey($version, $confMs, $market));
        } catch (Throwable) {
            return null;
        }
        if (is_string($raw) && is_array($hit = json_decode($raw, true))) {
            return ['story' => $hit];
        }
        $id = $this->push(['kind' => 'story', 'user' => $user, 'version' => $version, 'conf_ms' => $confMs, 'market' => $market, 'words' => $words]);

        return $id === null ? null : ['job' => $id];
    }

    public static function storyKey(int $version, int $confMs, ?string $market): string
    {
        return self::STORY.$version.':'.$confMs.':'.($market ?? '').':'.RuleEngine::version().'.'.RuleEngine::storyVersion();
    }

    /** Sentinel's key names the market the trade is on; a link without one means the rule's own. */
    public static function paperStoryKey(int $version, int $confMs, ?string $market): string
    {
        $market ??= (string) (StrategyVersion::query()->find($version)?->ir['market'] ?? 'xau');

        return self::PAPER_STORY.$version.':'.$confMs.':'.ViewerLink::market($market).':'.RuleEngine::version().'.'.RuleEngine::storyVersion();
    }

    /** The answer, or null while Sentinel is still working on it. */
    public function result(string $id): ?array
    {
        try {
            $raw = Redis::get(self::RESULT.$id);
        } catch (Throwable) {
            return null;
        }

        return is_string($raw) ? json_decode($raw, true) : null;
    }

    protected function push(array $job): ?string
    {
        $job['id'] = (string) Str::ulid();
        try {
            Redis::rpush(self::JOBS, json_encode($job));
        } catch (Throwable) {
            return null;
        }

        return $job['id'];
    }
}
