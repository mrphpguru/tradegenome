<?php

namespace Tests\Unit\Domain\Analytics;

use App\Domain\Analytics\Enums\MetricKey;
use App\Domain\Analytics\Metrics\AverageDisciplineScore;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Review\Models\ExecutionReview;
use App\Domain\Review\Models\ExecutionReviewVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Tests\TestCase;

class AverageDisciplineScoreTest extends TestCase
{
    public function test_key_is_average_discipline_score(): void
    {
        $this->assertSame(MetricKey::AverageDisciplineScore, (new AverageDisciplineScore)->key());
    }

    public function test_empty_collection(): void
    {
        $value = (new AverageDisciplineScore)->calculate(collect());
        $this->assertFalse($value->hasSamples());
        $this->assertSame('0', $value->value);
    }

    public function test_skips_unreviewed_and_null_discipline(): void
    {
        $value = (new AverageDisciplineScore)->calculate($this->fixture([
            ['discipline' => 4],
            ['discipline' => 2],
            ['discipline' => null],   // reviewed but field null
            ['no_review' => true],    // unreviewed
        ]));

        // mean of [4, 2] = 3.00
        $this->assertSame('3.00', $value->value);
        $this->assertSame(2, $value->sampleSize);
        $this->assertSame('score', $value->unit);
    }

    public function test_mean_of_full_set(): void
    {
        $value = (new AverageDisciplineScore)->calculate($this->fixture([
            ['discipline' => 5],
            ['discipline' => 4],
            ['discipline' => 4],
            ['discipline' => 3],
        ]));
        // mean = 4.00
        $this->assertSame('4.00', $value->value);
        $this->assertSame(4, $value->sampleSize);
    }

    private function fixture(array $specs): Collection
    {
        return collect($specs)->map(function (array $spec): StrategyExecution {
            $exec = new StrategyExecution([
                'user_id'             => 1,
                'strategy_version_id' => 1,
                'symbol'              => 'NIFTY',
                'market'              => 'nse',
                'direction'           => 'long',
                'status'              => 'closed',
                'planned_at'          => CarbonImmutable::parse('2026-05-10 09:00:00'),
                'opened_at'           => CarbonImmutable::parse('2026-05-10 09:15:00'),
                'closed_at'           => CarbonImmutable::parse('2026-05-10 15:00:00'),
            ]);

            if (! ($spec['no_review'] ?? false)) {
                $review = new ExecutionReview([
                    'user_id'               => 1,
                    'strategy_execution_id' => 0,
                    'strategy_version_id'   => 1,
                    'status'                => 'submitted',
                ]);
                $version = new ExecutionReviewVersion([
                    'execution_review_id' => 0,
                    'version_number'      => 1,
                    'discipline_score'    => $spec['discipline'] ?? null,
                ]);
                $review->setRelation('currentVersion', $version);
                $exec->setRelation('executionReview', $review);
            }

            return $exec;
        });
    }
}
