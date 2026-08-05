<?php

namespace App\Domain\MarketData\Identity\Services;

use App\Domain\MarketData\Identity\Models\Instrument;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * I-1/I-2 planner: UPDATE instruments.canonical_key in place.
 * Numeric instrument_id never changes. Fact/map tables are id-keyed — zero row updates there.
 */
final class CanonicalKeyRekeyService
{
    public function __construct(private readonly CanonicalKeyBuilder $keys) {}

    /**
     * @return list<array{
     *   instrument_id:int,
     *   old_canonical_key:string,
     *   proposed_canonical_key:string,
     *   kind:string,
     *   product_id:int|null,
     *   active:bool,
     *   changed:bool
     * }>
     */
    public function manifest(?Collection $instruments = null): array
    {
        $rows = $instruments ?? Instrument::query()
            ->with(['underlying', 'segment', 'product.schedule', 'product.venue'])
            ->orderBy('id')
            ->get();

        $manifest = [];
        foreach ($rows as $instrument) {
            $proposed = $this->keys->forInstrument($instrument);
            $old = (string) $instrument->canonical_key;
            $manifest[] = [
                'instrument_id' => (int) $instrument->id,
                'old_canonical_key' => $old,
                'proposed_canonical_key' => $proposed,
                'kind' => (string) $instrument->kind,
                'product_id' => $instrument->product_id !== null ? (int) $instrument->product_id : null,
                'active' => (bool) $instrument->is_active,
                'changed' => $old !== $proposed,
            ];
        }

        return $manifest;
    }

    /**
     * Uniqueness + collision gates for a proposed manifest.
     *
     * @param  list<array{instrument_id:int, proposed_canonical_key:string}>  $manifest
     * @return array{ok:bool, errors:list<string>}
     */
    public function validate(array $manifest): array
    {
        $errors = [];
        $proposedByKey = [];

        foreach ($manifest as $row) {
            $key = $row['proposed_canonical_key'];
            $id = (int) $row['instrument_id'];
            if (isset($proposedByKey[$key])) {
                $errors[] = "Duplicate proposed key [{$key}] for ids {$proposedByKey[$key]} and {$id}";
            } else {
                $proposedByKey[$key] = $id;
            }
        }

        if ($proposedByKey === []) {
            return ['ok' => false, 'errors' => ['Manifest is empty.']];
        }

        $existing = DB::table('instruments')
            ->whereIn('canonical_key', array_keys($proposedByKey))
            ->get(['id', 'canonical_key']);

        foreach ($existing as $hit) {
            $owner = (int) $hit->id;
            $key = (string) $hit->canonical_key;
            $intended = $proposedByKey[$key] ?? null;
            if ($intended !== null && $intended !== $owner) {
                $errors[] = "Proposed key [{$key}] for id {$intended} already belongs to instrument_id {$owner}";
            }
        }

        return ['ok' => $errors === [], 'errors' => $errors];
    }

    /**
     * Apply re-key. Never creates rows. Returns counts.
     *
     * @return array{updated:int, unchanged:int}
     */
    public function apply(array $manifest, bool $dryRun = true): array
    {
        $gate = $this->validate($manifest);
        if (! $gate['ok']) {
            throw new InvalidArgumentException('Re-key validation failed: '.implode('; ', $gate['errors']));
        }

        $updated = 0;
        $unchanged = 0;

        if ($dryRun) {
            foreach ($manifest as $row) {
                $row['changed'] ? $updated++ : $unchanged++;
            }

            return ['updated' => $updated, 'unchanged' => $unchanged];
        }

        DB::transaction(function () use ($manifest, &$updated, &$unchanged) {
            foreach ($manifest as $row) {
                if (! $row['changed']) {
                    $unchanged++;

                    continue;
                }

                $affected = DB::table('instruments')
                    ->where('id', $row['instrument_id'])
                    ->where('canonical_key', $row['old_canonical_key'])
                    ->update([
                        'canonical_key' => $row['proposed_canonical_key'],
                        'updated_at' => now(),
                    ]);

                if ($affected !== 1) {
                    throw new InvalidArgumentException(
                        "Optimistic re-key miss for instrument_id {$row['instrument_id']} (old key changed under us)."
                    );
                }
                $updated++;
            }
        });

        return ['updated' => $updated, 'unchanged' => $unchanged];
    }
}
