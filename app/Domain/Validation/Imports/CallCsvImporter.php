<?php

namespace App\Domain\Validation\Imports;

use App\Domain\Validation\Enums\CallType;
use App\Domain\Validation\Models\Influencer;
use App\Domain\Validation\Models\InfluencerCall;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Bulk-imports manually-collected influencer calls from CSV rows (Validation context) — the
 * Option-A data path: more calls → higher confidence, using the unchanged Mode B pipeline.
 * Validates required fields, auto-creates missing influencers, skips duplicates (a call is
 * the same instrument+direction at the same instant for an influencer), and supports dry-run.
 * Writes raw call facts only; carries video_title/video_url into metadata_json. No scoring.
 */
final class CallCsvImporter
{
    public const REQUIRED = ['influencer_handle', 'instrument', 'direction', 'called_at', 'timeframe', 'source_url'];

    public const OPTIONAL = ['entry_zone', 'target', 'stop', 'call_type', 'confidence_note', 'video_title', 'video_url'];

    /**
     * @param  array<int, array<string, string|null>>  $rows  header-mapped CSV rows
     */
    public function import(array $rows, bool $dryRun = false): CallImportReport
    {
        $imported = 0;
        $skipped = 0;
        $created = 0;
        $invalid = [];
        $seen = [];
        $cache = [];

        foreach ($rows as $index => $row) {
            $rowNumber = $index + 2; // +1 for 0-index, +1 for the header line

            if (($reason = $this->validate($row)) !== null) {
                $invalid[] = ['row' => $rowNumber, 'reason' => $reason];

                continue;
            }

            $fingerprint = $this->fingerprint($row);
            if (isset($seen[$fingerprint])) {
                $skipped++; // duplicate within the file
                continue;
            }
            $seen[$fingerprint] = true;

            $handle = strtolower(trim((string) $row['influencer_handle']));

            if ($dryRun) {
                $this->isDuplicate($handle, $row) ? $skipped++ : $imported++;

                continue;
            }

            $influencer = $cache[$handle] ?? null;
            if ($influencer === null) {
                $influencer = Influencer::firstOrCreate(['handle' => $handle], ['name' => $handle, 'platform' => 'youtube']);
                $created += $influencer->wasRecentlyCreated ? 1 : 0;
                $cache[$handle] = $influencer;
            }

            if ($this->callExists($influencer, $row)) {
                $skipped++;

                continue;
            }

            $influencer->calls()->create($this->attributes($row));
            $imported++;
        }

        return new CallImportReport($imported, $skipped, $invalid, $created, $dryRun);
    }

    /** @return string|null reason the row is invalid, or null if valid */
    private function validate(array $row): ?string
    {
        foreach (self::REQUIRED as $column) {
            if (trim((string) ($row[$column] ?? '')) === '') {
                return "missing required field [{$column}]";
            }
        }

        if (! in_array(strtolower(trim((string) $row['direction'])), ['bull', 'bear'], true)) {
            return "invalid direction [{$row['direction']}] (expected bull|bear)";
        }

        try {
            CarbonImmutable::parse((string) $row['called_at']);
        } catch (Throwable) {
            return "invalid called_at [{$row['called_at']}]";
        }

        $callType = trim((string) ($row['call_type'] ?? ''));
        if ($callType !== '' && CallType::tryFrom(strtolower($callType)) === null) {
            return "invalid call_type [{$callType}]";
        }

        foreach (['entry_zone', 'target', 'stop'] as $numeric) {
            $value = trim((string) ($row[$numeric] ?? ''));
            if ($value !== '' && ! is_numeric($value)) {
                return "non-numeric {$numeric} [{$value}]";
            }
        }

        return null;
    }

    private function fingerprint(array $row): string
    {
        return implode('|', [
            strtolower(trim((string) $row['influencer_handle'])),
            strtoupper(trim((string) $row['instrument'])),
            strtolower(trim((string) $row['direction'])),
            CarbonImmutable::parse((string) $row['called_at'])->toIso8601String(),
        ]);
    }

    private function isDuplicate(string $handle, array $row): bool
    {
        $influencer = Influencer::where('handle', $handle)->first();

        return $influencer !== null && $this->callExists($influencer, $row);
    }

    private function callExists(Influencer $influencer, array $row): bool
    {
        return $influencer->calls()
            ->where('instrument', strtoupper(trim((string) $row['instrument'])))
            ->where('direction', strtolower(trim((string) $row['direction'])))
            ->where('called_at', CarbonImmutable::parse((string) $row['called_at']))
            ->exists();
    }

    /** @return array<string, mixed> */
    private function attributes(array $row): array
    {
        return [
            'instrument' => strtoupper(trim((string) $row['instrument'])),
            'direction' => strtolower(trim((string) $row['direction'])),
            'called_at' => CarbonImmutable::parse((string) $row['called_at']),
            'timeframe' => trim((string) $row['timeframe']),
            'source_url' => trim((string) $row['source_url']),
            'entry_zone' => $this->number($row['entry_zone'] ?? null),
            'target' => $this->number($row['target'] ?? null),
            'stop' => $this->number($row['stop'] ?? null),
            'call_type' => strtolower(trim((string) ($row['call_type'] ?? ''))) ?: CallType::Trade->value,
            'confidence_note' => $this->text($row['confidence_note'] ?? null),
            'metadata_json' => $this->metadata($row),
        ];
    }

    private function number(?string $value): ?float
    {
        $value = trim((string) $value);

        return $value === '' ? null : (float) $value;
    }

    private function text(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /** Carry the source video into metadata so a claim can later link claim → video → outcome. */
    private function metadata(array $row): ?array
    {
        $meta = array_filter([
            'video_title' => $this->text($row['video_title'] ?? null),
            'video_url' => $this->text($row['video_url'] ?? null),
        ], fn ($v) => $v !== null);

        return $meta === [] ? null : $meta;
    }
}
