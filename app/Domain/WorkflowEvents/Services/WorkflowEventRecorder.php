<?php

namespace App\Domain\WorkflowEvents\Services;

use App\Domain\WorkflowEvents\Models\WorkflowEvent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Throwable;

/**
 * Fire-and-forget recorder for workflow events.
 *
 * Contract: record() MUST NEVER throw. Any storage failure is swallowed and
 * logged at debug level so a broken telemetry table cannot interrupt the
 * trader's actual workflow. Callers should record AFTER their domain
 * transaction commits — never inside it.
 */
class WorkflowEventRecorder
{
    /** Allowed event types. Keep this list intentionally small. */
    public const EVENTS = [
        'execution.planned',
        'execution.opened',
        'execution.leg_added',
        'execution.closed',
        'execution.cancelled',
        'execution.abandoned',
        'execution.voided',
        'execution.action_failed',
        'execution.replay_mutated',
        'workspace.viewed',
        'journal.saved',
    ];

    public function record(
        string $eventType,
        ?int $userId = null,
        ?Model $subject = null,
        array $context = [],
    ): void {
        try {
            $userId ??= auth()->id();
            if ($userId === null) {
                // Anonymous events aren't useful for per-trader friction analysis.
                return;
            }

            if (! in_array($eventType, self::EVENTS, true)) {
                // Reject unknown types so the allowlist stays meaningful.
                return;
            }

            WorkflowEvent::create([
                'user_id'      => $userId,
                'event_type'   => $eventType,
                'subject_type' => $subject ? $this->subjectTypeFor($subject) : null,
                'subject_id'   => $subject?->getKey(),
                'context'      => $context !== [] ? $context : null,
                'session_hash' => $this->sessionHash(),
                'happened_at'  => Carbon::now(),
            ]);
        } catch (Throwable $e) {
            // The whole point of this recorder is that telemetry failures must
            // never break a trader action. The log itself could fail (e.g. in
            // unit tests with no booted app), so swallow that too.
            try {
                Log::debug('WorkflowEventRecorder swallowed error', [
                    'event_type' => $eventType,
                    'error'      => $e->getMessage(),
                ]);
            } catch (Throwable) {
                // intentional
            }
        }
    }

    private function subjectTypeFor(Model $subject): string
    {
        // Map model class to a short logical name (execution / journal / etc.)
        // rather than leaking PHP class FQNs.
        return match (true) {
            $subject instanceof \App\Domain\Execution\Models\StrategyExecution => 'execution',
            $subject instanceof \App\Domain\Journal\Models\JournalEntry        => 'journal',
            $subject instanceof \App\Domain\Execution\Models\TradeLeg          => 'leg',
            default                                                            => class_basename($subject),
        };
    }

    private function sessionHash(): ?string
    {
        try {
            $id = Session::getId();

            return $id ? hash('sha256', $id) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
