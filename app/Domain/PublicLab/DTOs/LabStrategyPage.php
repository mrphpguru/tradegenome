<?php

namespace App\Domain\PublicLab\DTOs;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/** One public strategy page (strategy/<id>__<market>.json, contract v1; v2 and v3 only add fields). */
final readonly class LabStrategyPage
{
    /**
     * @param  list<array{step: string, part: ?string, title: ?string, text: string, at: ?string}>  $rules  v5: part + title (setup, entry, stop …)
     * @param  list<array{period: mixed, result: mixed}>  $evidence
     * @param  list<LabTrade>  $paperTrades
     * @param  list<LabTrade>  $backtestTrades  v3: every backtest trade before the lag, oldest first
     */
    public function __construct(
        public string $id,
        public string $version,
        public string $name,
        public string $idea,
        public ?string $timeframe,
        public string $status,
        public string $marketKey,
        public string $marketName,
        public string $venue,
        public ?array $source,
        public array $rules,
        public array $evidence,
        public LabStats $backtest,
        public LabStats $paper,
        public ?CarbonImmutable $paperSince,
        public CarbonImmutable $shownUntil,
        public array $paperTrades,
        public LabTag $tag,
        public CarbonImmutable $publishedAt,
        public ?array $verdict = null,
        public ?float $randomBeatenPct = null,
        public ?string $randomNote = null,
        public array $otherMarkets = [],
        public ?array $equityCurve = null,
        public array $versions = [],
        public ?array $stillFailsIf = null,
        public ?array $tryIt = null,
        public ?CarbonImmutable $nextSession = null,
        public array $backtestTrades = [],
        public ?array $whatIf = null,
        public ?array $paperWhatIf = null,
        public array $gallery = [],
        public ?array $cover = null,
        public ?array $why = null,
        public ?array $risk = null,
        public ?CarbonImmutable $rulesSince = null,
        public array $concepts = [],
        public bool $onPaper = true,
        public ?array $test = null,
    ) {}

    public static function fromArray(array $a): self
    {
        $p = $a['paper'] ?? [];

        return new self(
            (string) $a['id'],
            (string) $a['version'],
            (string) $a['name'],
            (string) ($a['idea'] ?? ''),
            $a['timeframe'] ?? null,
            (string) ($a['status'] ?? ''),
            (string) $a['market']['key'],
            (string) $a['market']['name'],
            (string) $a['market']['venue'],
            $a['source'] ?? null,
            array_values(array_map(fn ($r, $i) => ['step' => (string) ($r['step'] ?? $i + 1), 'part' => $r['part'] ?? null, 'title' => $r['title'] ?? null, 'text' => (string) ($r['text'] ?? ''), 'at' => $r['at'] ?? null], $a['rules'] ?? [], array_keys($a['rules'] ?? []))),
            array_values($a['evidence'] ?? []),
            LabStats::fromArray($a['backtest'] ?? null),
            LabStats::fromArray($p['stats'] ?? null),
            isset($p['since_ms']) ? CarbonImmutable::createFromTimestampMs((int) $p['since_ms'], 'UTC') : null,
            CarbonImmutable::createFromTimestampMs((int) ($p['shown_until_ms'] ?? 0), 'UTC'),
            array_values(array_map(LabTrade::fromArray(...), $p['trades'] ?? [])),
            LabTag::fromArray($a['tag']),
            CarbonImmutable::createFromTimestampMs((int) $a['published_ms'], 'UTC'),
            $a['verdict'] ?? null,
            isset($a['random_beaten_pct']) ? (float) $a['random_beaten_pct'] : null,
            $a['random_note'] ?? null,
            array_values($a['other_markets'] ?? []),
            $a['equity_curve'] ?? null,
            array_values($a['versions'] ?? []),
            $a['still_fails_if'] ?? null,
            $a['try_it'] ?? null,
            isset($a['next_session_ms']) ? CarbonImmutable::createFromTimestampMs((int) $a['next_session_ms'], 'UTC') : null,
            array_values(array_map(LabTrade::fromArray(...), array_filter($a['backtest_trades'] ?? [], fn ($t) => isset($t['entry_ms'])))),
            $a['what_if'] ?? null,
            $p['what_if'] ?? null,
            array_values(array_filter($a['gallery'] ?? [], fn ($g) => isset($g['part'], $g['light'], $g['dark']))),
            isset($a['cover']['og'], $a['cover']['thumb']) ? $a['cover'] : null,
            isset($a['why']['text'], $a['why']['groups']) && is_array($a['why']['groups']) ? $a['why'] : null,
            isset($a['risk']['trades']) ? $a['risk'] : null,
            isset($a['rules_since_ms']) ? CarbonImmutable::createFromTimestampMs((int) $a['rules_since_ms'], 'UTC') : null,
            array_values(array_filter($a['concepts'] ?? [], fn ($c) => is_string($c) && preg_match('~^[a-z0-9-]{1,40}$~', $c))),
            (bool) ($a['on_paper'] ?? true),
            isset($a['test']['from_ms'], $a['test']['to_ms']) ? $a['test'] : null,
        );
    }

    /** Contract v9: rules written and fixed, the queue's test not finished yet (no result on the page). */
    public function testing(): bool
    {
        return $this->status === 'testing';
    }

    /** Contract v9 test block dates in IST: the whole period (its end as the last day tested), and where the sealed part starts. */
    public function testDates(): ?array
    {
        if ($this->test === null) {
            return null;
        }
        $d = fn ($ms) => $ms === null ? null : CarbonImmutable::createFromTimestampMs((int) $ms, 'UTC')->timezone('Asia/Kolkata');

        return ['from' => $d($this->test['from_ms']), 'to' => $d($this->test['to_ms'] === null ? null : $this->test['to_ms'] - 1), 'sealed' => $d($this->test['sealed_from_ms'] ?? null)];
    }

    /** The rule sheet's parts in reading order (contract v5), with their plain headings. */
    public const RULE_PARTS = [
        'idea' => 'The idea', 'market_time' => 'Market and time', 'setup' => 'Setup', 'entry' => 'Entry',
        'stop' => 'Stop loss', 'target' => 'Target', 'management' => 'Managing the trade', 'exit' => 'Exit',
        'risk' => 'Risk per trade', 'filters' => 'When it skips a trade', 'costs' => 'Fees and slippage',
    ];

    /** @return list<array>  the gallery pictures of one rule part (contract v6) */
    public function picturesOf(string $part): array
    {
        return array_values(array_filter($this->gallery, fn ($g) => $g['part'] === $part));
    }

    /** True when a published file is one this strategy lists: a gallery picture or its cover (contract v6-v7). */
    public function listsPicture(string $file): bool
    {
        foreach ($this->gallery as $g) {
            if (in_array($file, [$g['light'], $g['dark']], true)) {
                return true;
            }
        }

        return $this->cover !== null && in_array($file, array_filter([$this->cover['og'], $this->cover['thumb'], $this->cover['crowd'] ?? null]), true);
    }

    /**
     * The picture story in rule order (owner 12 Dec 2026): setup, entry, management, target / exit, stop, each with
     * its rule sentence; plus the Win vs Loss pair (a winning exit and a stop-out) when both exist.
     *
     * @return array{slides: list<array>, win: ?array, loss: ?array}
     */
    public function pictureStory(): array
    {
        $order = array_flip(['setup', 'entry', 'management', 'target', 'exit', 'stop']);
        $slides = $this->gallery;
        usort($slides, fn ($a, $b) => ($order[$a['part']] ?? 9) <=> ($order[$b['part']] ?? 9));
        foreach ($slides as &$g) {
            $g['heading'] = self::RULE_PARTS[$g['part']] ?? ucfirst($g['part']);
            $g['rule'] = $g['rule_text'] ?? (collect($this->rules)->firstWhere('part', $g['part'])['text'] ?? null);
        }
        unset($g);
        $win = collect($slides)->first(fn ($g) => ($g['result'] ?? null) === 'win' && in_array($g['part'], ['target', 'exit', 'management'], true));
        $loss = collect($slides)->first(fn ($g) => ($g['result'] ?? null) === 'loss' && $g['part'] === 'stop');

        return ['slides' => $slides, 'win' => $win, 'loss' => $loss];
    }

    /** A rule step's plain name for flags and corrections: "Stop loss" (v5) or "step 2" (flat list). */
    public function stepName(string $step): string
    {
        foreach ($this->rules as $r) {
            if ($r['step'] === $step && $r['part'] !== null) {
                return self::RULE_PARTS[$r['part']] ?? ($r['title'] ?: 'step '.$step);
            }
        }

        return 'step '.$step;
    }

    /** @return list<array{part: string, heading: string, steps: list<array>}>|null  null for an old flat rule list */
    public function ruleSections(): ?array
    {
        if (! array_filter($this->rules, fn ($r) => $r['part'] !== null)) {
            return null;
        }
        $out = [];
        foreach ($this->rules as $r) {
            $part = $r['part'] ?? 'other';
            $out[$part] ??= ['part' => $part, 'heading' => self::RULE_PARTS[$part] ?? ($r['title'] ?: 'More'), 'steps' => []];
            $out[$part]['steps'][] = $r;
        }
        $order = array_flip(array_keys(self::RULE_PARTS));
        uasort($out, fn ($a, $b) => ($order[$a['part']] ?? 99) <=> ($order[$b['part']] ?? 99));

        return array_values($out);
    }

    /**
     * The verdict as a simple badge (owner 12 Dec 2026: ✅ / ❌ / 👀). Words stay past facts about the test, never a promise.
     *
     * @return array{text: string, tone: string, basis: string, words: string}|null
     */
    /** The answer to "does it hold up?" by the verdict: true / false, null when the test has no yes-or-no answer. */
    public function heldUp(): ?bool
    {
        return match ($this->verdict['code'] ?? null) {
            'held_up', 'only_in', 'gained_in_test' => true,
            'did_not_hold_up', 'lost_in_test' => false,
            default => null,
        };
    }

    /** Hours left in the 48-hour open review of the current rules (doc 111 §10.16), null once it is over. */
    public function reviewHoursLeft(?CarbonImmutable $now = null): ?int
    {
        if (! $this->rulesSince) {
            return null;
        }
        $left = ($now ?? CarbonImmutable::now())->diffInHours($this->rulesSince->addHours(48), false);

        return $left > 0 ? (int) ceil($left) : null;
    }

    /** The tile's title for the "where the result came from" drawer, by verdict (doc 111 §10.9). */
    public function whyTitle(): string
    {
        return match ($this->verdict['code'] ?? null) {
            'held_up', 'only_in' => 'Why it held up',
            'did_not_hold_up' => 'Why it did not hold up',
            default => 'Where the result came from',
        };
    }

    public static function badge(?array $verdict): ?array
    {
        if (! $verdict) {
            return null;
        }
        $code = $verdict['code'] ?? null;
        $words = (string) ($verdict['words'] ?? '');
        $text = match ($code) {
            'held_up' => '✅ Held up in our test',
            'did_not_hold_up' => '❌ Did not hold up',
            'watching' => '👀 Watching on paper',
            'only_in' => '🔸 Held up only in this market',
            'mixed' => '〰 Mixed result',
            'gained_in_test' => '📈 Gained after fees',
            'lost_in_test' => '📉 Lost after fees',
            default => Str::limit($words, 32),
        };
        if (! empty($verdict['short']) && mb_strlen((string) $verdict['short']) <= 40) {
            $text = (string) $verdict['short'];
        }
        $long = in_array($code, ['held_up', 'did_not_hold_up', 'watching'], true) ? '' : $words;

        return ['text' => $text, 'tone' => self::tone($code), 'basis' => (string) ($verdict['basis'] ?? ''), 'words' => $long];
    }

    /** Rupees the Indian way (₹1,00,000), whole rupees: the ₹1 lakh what-if is a past test, never a forecast. */
    public static function rupees(int|float|null $v, bool $sign = false): string
    {
        if ($v === null) {
            return '—';
        }
        $n = (int) round($v);
        $txt = (new \NumberFormatter('en_IN', \NumberFormatter::DECIMAL))->format(abs($n));

        return ($sign ? ($n > 0 ? '+' : ($n < 0 ? '−' : '')) : ($n < 0 ? '−' : '')).'₹'.$txt;
    }

    /** The DS-1 badge tone of a verdict code (contract v2): a past fact, coloured by sign only. */
    public static function tone(?string $code): string
    {
        return match ($code) {
            'held_up', 'gained_in_test' => 'yes',
            'did_not_hold_up', 'lost_in_test' => 'no',
            default => 'only',
        };
    }

    /** A YouTube link to the moment a rule step comes from ("4:12" → &t=252s); other sources link as they are. */
    public function sourceAt(?string $at): ?string
    {
        $url = $this->source['url'] ?? null;
        if (! $url || ! $at || ! preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $at, $m)) {
            return $url;
        }
        $secs = isset($m[3]) ? $m[1] * 3600 + $m[2] * 60 + $m[3] : $m[1] * 60 + $m[2];

        return str_contains($url, 'youtu') ? $url.(str_contains($url, '?') ? '&' : '?').'t='.$secs.'s' : $url;
    }

    /** The trade (paper or backtest) whose replay the publisher wrote for this entry time; null when none is public. */
    public function replayable(int $entryMs): ?LabTrade
    {
        foreach ([...$this->paperTrades, ...$this->backtestTrades] as $t) {
            if ($t->replay !== null && $t->entryMs() === $entryMs) {
                return $t;
            }
        }

        return null;
    }

    /** @return list<LabTrade> every trade with a public replay, paper first */
    public function replayableTrades(): array
    {
        return array_values(array_filter([...$this->paperTrades, ...$this->backtestTrades], fn ($t) => $t->replay !== null));
    }

    public function key(): string
    {
        return $this->id.'__'.$this->marketKey;
    }
}
