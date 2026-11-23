<?php

namespace App\Domain\Strategy\Services;

use App\Domain\MarketData\Identity\Models\Instrument;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Sentinel's setup steps (its alert outbox, storage/bot-sentinel/alerts/<market>/fired.jsonl) into strategy_setup_steps
 * (doc 96 W2b, contracts/setup_step.schema.json). Append-only and idempotent: a step is stored once by its row id, a
 * stored step is never changed. Only strategy rows (the contract's list); alerts of other kinds stay in the file.
 */
final class SetupStepIngest
{
    private const CHUNK = 500;

    /** @var array<string, ?int> */
    private array $instruments = [];

    /** @return list<string> */
    public function strategies(): array
    {
        return $this->contract()['strategies'];
    }

    /** @return list<string> the market folders that have an outbox */
    public function markets(): array
    {
        $root = (string) config('sentinel.alerts_root');

        return collect(glob($root.'/*/fired.jsonl') ?: [])->map(fn ($p) => basename(dirname($p)))->sort()->values()->all();
    }

    /** @return list<array> the market's strategy rows as written (oldest first); a broken line is skipped and counted */
    public function rows(string $market, int &$broken = 0): array
    {
        $path = config('sentinel.alerts_root')."/{$market}/fired.jsonl";
        $out = [];
        $kinds = array_flip($this->strategies());
        foreach (is_file($path) ? file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [] as $line) {
            $r = json_decode($line, true);
            if (! is_array($r) || ! isset($r['id'], $r['kind'])) {
                $broken++;

                continue;
            }
            if (isset($kinds[$r['kind']])) {
                $out[] = $r;
            }
        }

        return $out;
    }

    /** @return array{market: string, read: int, inserted: int, broken: int} */
    public function ingest(string $market): array
    {
        $broken = 0;
        $rows = $this->rows($market, $broken);
        $known = DB::table('strategy_setup_steps')->where('market', $market)->pluck('source_id')->flip();
        $new = array_values(array_filter($rows, fn ($r) => ! isset($known[$r['id']])));
        $now = now();
        foreach (array_chunk($new, self::CHUNK) as $chunk) {
            DB::table('strategy_setup_steps')->insertOrIgnore(array_map(fn ($r) => $this->record($market, $r) + ['created_at' => $now, 'updated_at' => $now], $chunk));
        }

        return ['market' => $market, 'read' => count($rows), 'inserted' => count($new), 'broken' => $broken];
    }

    /**
     * The proof (doc 96: copied first, proven identical): every strategy row of the file is in the table with its exact
     * content, and the table holds nothing the file does not.
     *
     * @return array{market: string, file: int, table: int, missing: int, different: int, extra: int}
     */
    public function verify(string $market): array
    {
        $rows = collect($this->rows($market))->keyBy('id');
        $stored = DB::table('strategy_setup_steps')->where('market', $market)->get(['source_id', 'payload'])->keyBy('source_id');
        $missing = $rows->keys()->diff($stored->keys())->count();
        $extra = $stored->keys()->diff($rows->keys())->count();
        $different = $rows->filter(fn ($r, $id) => isset($stored[$id]) && json_decode($stored[$id]->payload, true) != $r)->count();

        return ['market' => $market, 'file' => $rows->count(), 'table' => $stored->count(), 'missing' => $missing, 'different' => $different, 'extra' => $extra];
    }

    private function record(string $market, array $r): array
    {
        $step = is_array($r['step'] ?? null) ? $r['step'] : [];
        $key = $r['card'] ?? null;
        $side = $key !== null && preg_match('/\|(long|short)\|/', $key, $m) ? $m[1] : null;

        return [
            'source_id' => (string) $r['id'],
            'market' => $market,
            'instrument_id' => $this->instrument($market),
            'strategy' => (string) $r['kind'],
            'setup_key' => $key,
            'side' => $side,
            'event' => isset($r['event']) ? mb_substr((string) $r['event'], 0, 40) : null,
            'step' => isset($step['name']) ? mb_substr((string) $step['name'], 0, 120) : null,
            'is_ready' => array_key_exists('ready', $step) ? (bool) $step['ready'] : null,
            'ends' => $step['end'] ?? null,
            'timeframe' => isset($r['tf']) ? mb_substr((string) $r['tf'], 0, 4) : null,
            'candle_at' => isset($r['at_ms']) ? CarbonImmutable::createFromTimestampMs((int) $r['at_ms'], 'UTC')->format('Y-m-d H:i:s') : null,
            'recorded_at' => CarbonImmutable::parse($r['at_utc'])->utc()->format('Y-m-d H:i:s'),
            'title' => mb_substr((string) $r['title'], 0, 255),
            'body' => (string) $r['text'],
            'payload' => json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
    }

    private function instrument(string $market): ?int
    {
        if (! array_key_exists($market, $this->instruments)) {
            $venue = json_decode((string) file_get_contents(base_path('contracts/venues/coindcx.json')), true);
            $m = collect($venue['markets'])->firstWhere('key', $market);
            $this->instruments[$market] = $m === null ? null
                : Instrument::query()->where('canonical_key', "{$venue['venue']['code']}:{$m['symbol']}:PERP")->value('id');
        }

        return $this->instruments[$market];
    }

    private function contract(): array
    {
        return json_decode((string) file_get_contents(base_path('contracts/setup_step.schema.json')), true);
    }
}
