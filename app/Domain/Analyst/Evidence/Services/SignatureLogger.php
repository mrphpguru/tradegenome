<?php

namespace App\Domain\Analyst\Evidence\Services;

use App\Domain\Analyst\Evidence\DTOs\EvidenceSnapshot;
use App\Domain\Analyst\Evidence\DTOs\SnapshotDelta;
use Illuminate\Support\Facades\Log;

/**
 * Calibration telemetry. Every signature computation during a live session is recorded so the
 * signatures can be tuned afterwards — you cannot calibrate a signature you did not log, and an
 * expiry session that passes unlogged is simply spent.
 *
 * This is engineering telemetry. It is never surfaced to the trader and it is not evidence.
 *
 * Calibration question for every entry: "would an experienced expiry seller genuinely read this
 * line differently now than they did before?"
 */
final class SignatureLogger
{
    public function record(EvidenceSnapshot $snapshot, ?SnapshotDelta $delta = null, ?bool $invited = null): void
    {
        Log::channel(config('evidence.log_channel', 'stack'))->info('evidence.signature', [
            'subject' => $snapshot->subject->key(),
            'asOf' => $snapshot->asOf->toIso8601String(),
            'signatureVersion' => $snapshot->signatureVersion,
            'evidenceVersion' => $snapshot->evidenceVersion,
            'signature' => $snapshot->signature(),
            'changed' => $delta !== null ? array_map(fn ($k) => $k->value, $delta->changed) : null,
            'magnitude' => $delta?->magnitude,
            'invited' => $invited,
        ]);
    }
}
