<?php

namespace App\Domain\PublicLab\Services;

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

    /** Test a draft's reading set again (the factory, SB-4 P3); the verdict lands on the draft. */
    public function factory(int $draftId, int $user): ?string
    {
        return $this->push(['kind' => 'factory', 'user' => $user, 'draft_id' => $draftId]);
    }

    public function video(string $url, int $user): ?string
    {
        return $this->push(['kind' => 'video', 'user' => $user, 'url' => $url]);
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
