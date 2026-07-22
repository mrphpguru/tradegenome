<?php

namespace App\Domain\Analyst\Evidence\Repositories;

use App\Domain\Analyst\Evidence\Contracts\EvidenceReadLog;
use App\Domain\Analyst\Evidence\DTOs\EvidenceRead;
use App\Domain\Analyst\Evidence\DTOs\EvidenceSnapshot;
use App\Domain\Analyst\Evidence\Models\EvidenceReadRecord;
use App\Domain\Analyst\Evidence\ValueObjects\EvidenceSubject;
use Carbon\CarbonImmutable;

/**
 * Append-only reading store. Every query scopes by user_id — a reading is personal, unlike the
 * evidence it holds.
 */
final class EloquentEvidenceReadLog implements EvidenceReadLog
{
    public function record(int $userId, EvidenceSnapshot $snapshot, CarbonImmutable $readAt): EvidenceRead
    {
        $subject = $snapshot->subject;

        $record = EvidenceReadRecord::create([
            'user_id' => $userId,
            'subject_key' => $subject->key(),
            'underlying' => $subject->underlying,
            'expiry_date' => $subject->expiry->toDateString(),
            'strike' => $subject->strike,
            'right' => $subject->right,
            'snapshot' => $snapshot->toArray(),
            'evidence_version' => $snapshot->evidenceVersion,
            'signature_version' => $snapshot->signatureVersion,
            // Normalise at the boundary: callers legitimately hand us IST (the trader's clock), and
            // Eloquent would otherwise persist that wall time as if it were UTC.
            'read_at' => $readAt->utc(),
        ]);

        return new EvidenceRead($userId, $subject, $snapshot, $readAt, $record->id);
    }

    public function latestFor(int $userId, EvidenceSubject $subject): ?EvidenceRead
    {
        $record = EvidenceReadRecord::query()
            ->where('user_id', $userId)
            ->where('subject_key', $subject->key())
            ->orderByDesc('read_at')
            ->orderByDesc('id')
            ->first();

        return $record !== null ? $this->hydrate($record) : null;
    }

    public function readingsIn(int $userId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return EvidenceReadRecord::query()
            ->where('user_id', $userId)
            ->whereBetween('read_at', [$from, $to])
            ->orderByDesc('read_at')
            ->get()
            ->map(fn (EvidenceReadRecord $r) => $this->hydrate($r))
            ->all();
    }

    public function subjectsReadIn(int $userId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return EvidenceReadRecord::query()
            ->where('user_id', $userId)
            ->whereBetween('read_at', [$from, $to])
            ->get(['underlying', 'expiry_date', 'strike', 'right', 'subject_key'])
            ->unique('subject_key')
            ->map(fn (EvidenceReadRecord $r) => EvidenceSubject::make(
                $r->underlying,
                $r->expiry_date->toDateString(),
                (float) $r->strike,
                $r->right,
            ))
            ->values()
            ->all();
    }

    private function hydrate(EvidenceReadRecord $record): EvidenceRead
    {
        return new EvidenceRead(
            userId: (int) $record->user_id,
            subject: EvidenceSubject::make($record->underlying, $record->expiry_date->toDateString(), (float) $record->strike, $record->right),
            snapshot: EvidenceSnapshot::fromArray($record->snapshot),
            readAt: CarbonImmutable::parse($record->read_at),
            id: $record->id,
        );
    }
}
