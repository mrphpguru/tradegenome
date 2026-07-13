<?php

namespace App\Domain\MarketData\Services;

use App\Domain\Dataset\Models\MarketCandle;
use App\Domain\MarketData\Acquisition\Models\DataGap;
use App\Domain\MarketData\Models\CaptureCompletenessDaily;
use App\Domain\MarketData\Models\OptionChainCapture;
use Carbon\CarbonImmutable;

/**
 * Scheduler health for the Operations Center — is the every-minute pipeline actually
 * firing? Laravel's scheduler doesn't persist runs, so each job is judged by the
 * freshest artifact it writes (a capture row, a candle, a completeness score). During
 * an open market the two minute-jobs must be fresh; otherwise they read idle. Also
 * surfaces the two config gates that silently disable whole workstreams. Read-only.
 */
final class SchedulerHealth
{
    /** A minute-cadence job with nothing fresher than this while a market is open is stalled. */
    public const STALE_MINUTES = 6;

    public function __construct(private readonly MarketSession $session) {}

    /**
     * @return array{healthy: bool, asOf: CarbonImmutable, anyMarketOpen: bool, gates: array<string, bool>, jobs: array<int, array<string, mixed>>}
     */
    public function snapshot(): array
    {
        $now = CarbonImmutable::now('Asia/Kolkata');
        $anyOpen = $this->session->isOpen('nse', $now) || $this->session->isOpen('mcx', $now);

        $captureAt = $this->toIst(OptionChainCapture::query()->max('captured_at'));
        $candleAt = $this->toIst(MarketCandle::query()->where('granularity', 'm1')->max('ts'));
        $scoreAt = $this->toIst(CaptureCompletenessDaily::query()->max('created_at'));
        $gapAt = $this->toIst(DataGap::query()->max('detected_at'));

        $jobs = [
            $this->minuteJob('market:capture-chains', 'Option-chain capture', $captureAt, $now, $anyOpen),
            $this->minuteJob('candles:sync-live', 'Candle sync', $candleAt, $now, $anyOpen),
            $this->dailyJob('capture:completeness', 'Completeness scorer', $scoreAt, $now),
            $this->dailyJob('market:gap-scan', 'Gap scan', $gapAt, $now),
        ];

        return [
            'healthy' => collect($jobs)->doesntContain(fn ($j) => $j['status'] === 'stalled'),
            'asOf' => $now,
            'anyMarketOpen' => $anyOpen,
            'gates' => [
                'capture.enabled' => (bool) config('marketdata.capture.enabled'),
                'sync.enabled' => (bool) config('marketdata.sync.enabled'),
            ],
            'jobs' => $jobs,
        ];
    }

    private function minuteJob(string $command, string $label, ?CarbonImmutable $lastAt, CarbonImmutable $now, bool $anyOpen): array
    {
        $age = $lastAt ? (int) abs(round($lastAt->diffInMinutes($now))) : null;
        $status = match (true) {
            ! $anyOpen => 'idle',
            $lastAt === null || $age > self::STALE_MINUTES => 'stalled',
            default => 'firing',
        };

        return [
            'command' => $command, 'label' => $label, 'cadence' => 'every minute · Mon–Fri',
            'lastAt' => $lastAt, 'age' => $age, 'status' => $status,
        ];
    }

    private function dailyJob(string $command, string $label, ?CarbonImmutable $lastAt, CarbonImmutable $now): array
    {
        $ranToday = $lastAt !== null && $lastAt->isSameDay($now);

        return [
            'command' => $command, 'label' => $label, 'cadence' => 'daily · Mon–Fri',
            'lastAt' => $lastAt, 'age' => null,
            'status' => $lastAt === null ? 'idle' : ($ranToday ? 'firing' : 'waiting'),
        ];
    }

    private function toIst(mixed $value): ?CarbonImmutable
    {
        return $value ? CarbonImmutable::parse($value)->timezone('Asia/Kolkata') : null;
    }
}
