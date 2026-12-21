<?php

namespace App\Livewire\Admin;

use App\Domain\MarketData\Sessions\SessionCatalog;
use App\Domain\PublicLab\Actions\SaveBuiltRule;
use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\PublicLab\Models\RulePieceRequest;
use App\Domain\Strategy\Actions\QueueTestRun;
use App\Domain\StrategyCompiler\Blocks\IrDoctor;
use App\Domain\StrategyCompiler\Blocks\IrRenderer;
use App\Domain\StrategyCompiler\Blocks\IrValidator;
use App\Domain\StrategyCompiler\Blocks\LevelRegistry;
use App\Domain\StrategyCompiler\Blocks\MarketPacks;
use App\Domain\StrategyCompiler\Blocks\OptionCatalog;
use App\Domain\StrategyCompiler\Blocks\RulePicture;
use App\Domain\StrategyCompiler\Blocks\Vocabulary;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;
use Throwable;

/**
 * The strategy builder skeleton (mockup 117, crypto first): a rule made from the existing rule blocks (SB-3,
 * contracts/strategy_vocabulary.json) with dropdowns and numbers, its plain words and checks shown as it is built,
 * saved as a rule draft for the usual Approve → Test now → Paper flow. SB-3 §4f (16 Dec 2026): the rule's examples on
 * the chart beside it (Sentinel's builder job, about 2 s after a change) and a new draft straight from a video link.
 */
#[Layout('components.app-layout')]
class StrategyBuilder extends Component
{
    private const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    public const ZONES = ['Europe/London' => 'London', 'America/New_York' => 'New York', 'Asia/Kolkata' => 'India (IST)',
        'Asia/Tokyo' => 'Tokyo', 'UTC' => 'UTC'];

    private const SAMPLE = 'contracts/samples/strategy_ir_v1_london_pullback.json';

    #[Url(as: 'draft')]
    public ?int $draftId = null;

    public array $ir = [];

    public string $start = '';

    /** A new rule takes its key from its name; a loaded one keeps its key, so it stays the same strategy. */
    public bool $autoKey = true;

    public string $missing = '';

    /** The rule the chart beside the form was last told about (BuilderChart, SB-3 §4f). */
    public ?string $sentHash = null;

    /**
     * The first screen (owner 20 Dec 2026: "one builder but different view for different market"): 'market' = pick the
     * pack (NSE, MCX, Crypto), the asset, what to trade and the timeframe from config/market_packs.json; 'build' = the
     * builder for that market. A saved draft opens straight on 'build'. 'trade' (owner 20 Dec 2026, Opstra-style tester):
     * for options / hybrid on NSE and MCX, step 2 is what you trade (templates, legs, payoff, the chain as a pop-up);
     * crypto goes straight to the steps.
     */
    public string $stage = 'market';

    public string $pickPack = '';

    public string $pickAsset = '';

    public string $pickTrade = '';

    public string $pickTf = '';

    public string $pickName = '';

    public function mount(): void
    {
        abort_unless(auth()->user()?->isSuperAdmin() === true, 403);
        $draft = $this->draftId ? LabRuleDraft::find($this->draftId) : null;
        $this->draftId = $draft?->id;
        $this->ir = is_array($draft?->ir) ? array_replace($this->blank(), $draft->ir) : $this->blank();
        $this->autoKey = ! is_array($draft?->ir);
        $this->stage = $draft ? 'build' : 'market';
    }

    public function choosePack(string $id): void
    {
        $pack = MarketPacks::pack($id);
        if ($pack === null) {
            return;
        }
        $this->pickPack = $id;
        $this->pickTrade = '';
        $asset = MarketPacks::firstBuilt($pack) ?? $pack['assets'][0];
        $this->chooseAsset($asset['id']);
        $this->pickTf = in_array($this->pickTf, MarketPacks::timeframes(), true) ? $this->pickTf : MarketPacks::defaultTf();
    }

    public function chooseAsset(string $id): void
    {
        $asset = MarketPacks::asset($this->pickPack, $id);
        if ($asset === null) {
            return;
        }
        $this->pickAsset = $id;
        $this->pickTrade = in_array($this->pickTrade, $asset['trades'], true) ? $this->pickTrade : $asset['trades'][0];
    }

    public function chooseTrade(string $id): void
    {
        if (in_array($id, MarketPacks::asset($this->pickPack, $this->pickAsset)['trades'] ?? [], true)) {
            $this->pickTrade = $id;
        }
    }

    public function chooseTf(string $tf): void
    {
        if (in_array($tf, MarketPacks::timeframes(), true)) {
            $this->pickTf = $tf;
        }
    }

    /** The name a rule gets when none is typed, e.g. "NIFTY 50 options 15M"; it can be renamed later. */
    public function autoName(): string
    {
        $asset = MarketPacks::asset($this->pickPack, $this->pickAsset);
        $trade = MarketPacks::trades()[$this->pickTrade]['name'] ?? '';

        return $asset === null ? '' : trim($asset['name'].' '.mb_strtolower($trade).' '.strtoupper($this->pickTf));
    }

    /** Market screen → builder. Steps already made stay; option legs start again, as the market may have changed. */
    public function startBuilding(): void
    {
        $pack = MarketPacks::pack($this->pickPack);
        $asset = MarketPacks::asset($this->pickPack, $this->pickAsset);
        if ($pack === null || $asset === null || $asset['status'] !== 'built' || $asset['market'] === null
            || ! in_array($this->pickTrade, $asset['trades'], true) || ! in_array($this->pickTf, MarketPacks::timeframes(), true)) {
            return;
        }
        $same = ($this->ir['market'] ?? null) === $asset['market'];
        $this->ir = ($this->ir['setup'] ?? []) !== [] ? $this->ir : $this->blank();
        $this->ir['market'] = $asset['market'];
        $this->ir['tf'] = $this->pickTf;
        $this->ir['tz'] = $pack['tz'];
        $this->ir['days'] = $pack['days'];
        $name = trim($this->pickName);
        if ($name !== '' || ($this->ir['name'] ?? '') === '') {
            $this->ir['name'] = $name !== '' ? $name : $this->autoName();
        }
        if (in_array($this->pickTrade, ['options', 'hybrid'], true)) {
            if (! $same || $this->tradeOf($this->ir) !== $this->pickTrade) {
                $this->useTemplate($this->pickTrade === 'hybrid' ? 'future_protective_put' : 'buy_one');
            }
        } else {
            $this->tradeChart();
        }
        $this->normalize();
        $this->stage = in_array($this->pickTrade, ['options', 'hybrid'], true) ? 'trade' : 'start';
    }

    /** What you trade → when should the trade start (mockup 120, owner 21 Dec 2026). */
    public function toRule(): void
    {
        $this->normalize();
        $this->stage = 'start';
    }

    public function toStart(): void
    {
        $this->stage = 'start';
    }

    /** When should the trade start → when to exit (the rule page). */
    public function toExits(): void
    {
        $this->normalize();
        $this->stage = 'build';
    }

    /**
     * The Start of mockup 120: 'time' (at a clock time), 'indicator' (an EMA or RSI cross), else 'custom' (steps made on
     * the rule page or read from a video, shown as words and kept).
     */
    public static function startOf(array $ir): string
    {
        $setup = $ir['setup'] ?? [];
        if (count($setup) !== 1) {
            return $setup === [] ? 'none' : 'custom';
        }
        $s = $setup[0];

        return match (true) {
            $s['block'] === 'at_time' && isset($s['window']['from']) && (int) ($s['params']['after_min'] ?? 0) === 0 => 'time',
            in_array($s['block'], ['ema', 'rsi'], true) && empty($s['params']['patterns']) && empty($s['params']['min_away_atr']) && empty($s['params']['cross_bars']) => 'indicator',
            default => 'custom',
        };
    }

    /** One tap on a Start tile: the start becomes that one simple step (the earlier steps are replaced). */
    public function startKind(string $kind): void
    {
        $vocabulary = app(Vocabulary::class);
        $tf = $this->ir['tf'] ?? '15m';
        $nse = ($this->ir['tz'] ?? '') === 'Asia/Kolkata';
        if ($kind === 'time') {
            $this->ir['setup'] = [['id' => 't', 'block' => 'at_time', 'window' => ['from' => $nse ? '09:20' : '08:00', 'to' => '23:59'],
                'params' => ['after_min' => 0, 'tf' => in_array($tf, ['1m', '3m', '5m', '15m'], true) ? $tf : '5m']]];
            $this->ir['direction_from'] = null;
        } elseif ($kind === 'indicator' || in_array($kind, ['ema', 'rsi'], true)) {
            $block = $kind === 'rsi' ? 'rsi' : 'ema';
            $params = $this->defaults($vocabulary->block($block));
            $params['tf'] = $tf;
            $params += ['period' => 20];
            $params['condition'] = 'cross_with_direction';
            $day = SessionCatalog::namedWindows($this->ir['market'] ?? null)[0]['id'] ?? null;
            $this->ir['setup'] = [['id' => 's', 'block' => $block, 'window' => $nse && $day ? ['session' => $day] : ['from' => '00:00', 'to' => '23:59'], 'params' => $params]];
            $this->ir['direction_from'] = 's';
        } else {
            return;
        }
        $this->normalize();
    }

    /** The days pill: a preset (Mon–Fri, every day) or one weekday. */
    public function setDays(string $preset): void
    {
        $this->ir['days'] = match ($preset) {
            'weekdays' => ['mon', 'tue', 'wed', 'thu', 'fri'],
            'all' => self::DAYS,
            default => in_array($preset, self::DAYS, true) ? [$preset] : ($this->ir['days'] ?? ['mon', 'tue', 'wed', 'thu', 'fri']),
        };
    }

    /** A "Don't trade when" switch: on with its usual number, or off. */
    public function toggleGuard(string $key): void
    {
        $on = ['max_losses' => 2, 'wait_after_stop_min' => 15, 'skip_expiry' => 'week'];
        if (! array_key_exists($key, $on)) {
            return;
        }
        if (isset($this->ir['day_limits'][$key])) {
            unset($this->ir['day_limits'][$key]);
        } elseif ($key !== 'skip_expiry' || OptionCatalog::underlyingOfMarket($this->ir['market'] ?? null) !== null) {
            $this->ir['day_limits'][$key] = $on[$key];
        }
        $this->normalize();
    }

    /**
     * A block's words as a sentence of text and settings (mockup 120: "[15m] close is [above] [EMA 20]"): the
     * template's optional parts and its "Label: " are left out; each {setting} becomes a pill.
     *
     * @return list<array{text?: string, param?: string}>
     */
    public static function sentence(array $def): array
    {
        $tpl = preg_replace('/\{\w+\?[^{}]*(?:\{\w+\}[^{}]*)*\}/', '', (string) ($def['short'] ?? $def['words']));
        $tpl = preg_replace('/^'.preg_quote((string) $def['label'], '/').':\s*/', '', $tpl);
        $out = [];
        foreach (preg_split('/(\{\w+\})/', $tpl, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $part) {
            $out[] = preg_match('/^\{(\w+)\}$/', $part, $m) && isset($def['params'][$m[1]]) ? ['param' => $m[1]] : ['text' => $part];
        }

        return $out;
    }

    public function toTrade(): void
    {
        if (self::tradeOf($this->ir) !== null) {
            $this->stage = 'trade';
        }
    }

    public function flipLeg(int $i): void
    {
        if (isset($this->ir['position']['legs'][$i])) {
            $this->ir['position']['legs'][$i]['side'] = $this->ir['position']['legs'][$i]['side'] === 'buy' ? 'sell' : 'buy';
            unset($this->ir['position']['template']);
            $this->normalize();
        }
    }

    public function legLots(int $i, int $by): void
    {
        if (isset($this->ir['position']['legs'][$i])) {
            $this->ir['position']['legs'][$i]['lots'] = max(1, min(100, (int) $this->ir['position']['legs'][$i]['lots'] + $by));
            $this->normalize();
        }
    }

    /** One select for an expiry: "week:0" = this week's, "month:1" = next month's (option_rules.json expiries). */
    public function legExpiry(int $i, string $value): void
    {
        [$rule, $n] = array_pad(explode(':', $value, 2), 2, '0');
        if (isset($this->ir['position']['legs'][$i]) && OptionCatalog::rule('expiries', $rule) !== null) {
            $this->ir['position']['legs'][$i]['expiry'] = ['rule' => $rule, 'n' => (int) $n];
            unset($this->ir['position']['template']);
            $this->normalize();
        }
    }

    /** 'options' (option legs only), 'hybrid' (a future with option legs) or null (the chart's own trade). */
    public static function tradeOf(array $ir): ?string
    {
        if (($ir['position']['instrument'] ?? null) !== 'options') {
            return null;
        }
        $kinds = array_column($ir['position']['legs'] ?? [], 'kind');

        return in_array('FUT', $kinds, true) && count(array_diff($kinds, ['FUT'])) > 0 ? 'hybrid' : 'options';
    }

    /** Back to the market screen, on the rule's own pack and asset. */
    public function changeMarket(): void
    {
        $of = MarketPacks::ofMarket($this->ir['market'] ?? null);
        if ($of !== null) {
            $this->pickPack = $of['pack']['id'];
            $this->pickAsset = $of['asset']['id'];
            $chart = array_values(array_diff($of['asset']['trades'], ['options']));
            $this->pickTrade = $this->tradeOf($this->ir) ?? ($chart[0] ?? $of['asset']['trades'][0]);
            $this->pickTrade = in_array($this->pickTrade, $of['asset']['trades'], true) ? $this->pickTrade : $of['asset']['trades'][0];
            $this->pickTf = in_array($this->ir['tf'] ?? '', MarketPacks::timeframes(), true) ? $this->ir['tf'] : MarketPacks::defaultTf();
        }
        $this->pickName = (string) ($this->ir['name'] ?? '');
        $this->stage = 'market';
    }

    public function updatedStart(string $value): void
    {
        if ($value === 'blank') {
            $this->draftId = null;
            $this->ir = $this->blank();
            $this->autoKey = true;
        } elseif ($value === 'sample') {
            $this->draftId = null;
            $this->ir = json_decode((string) file_get_contents(base_path(self::SAMPLE)), true);
            $this->autoKey = false;
        } elseif (preg_match('/^draft:(\d+)$/', $value, $m) && ($d = LabRuleDraft::find((int) $m[1])) && is_array($d->ir)) {
            $this->draftId = $d->id;
            $this->ir = array_replace($this->blank(), $d->ir);
            $this->autoKey = false;
        }
        $this->start = '';
        $this->stage = 'build';
    }

    public function updated(string $property): void
    {
        if (str_starts_with($property, 'ir')) {
            $this->normalize();
        }
    }

    /**
     * Where each plain-words line comes from, for a draft read from a video: 'video' (with its moment), 'choice' (the
     * AI's reading where the video is vague), 'changed' (no longer what the AI read from the video) or 'ours'.
     *
     * @return array<string, array{kind: string, at?: string, url?: string, note?: string}>
     */
    private function origins(?LabRuleDraft $draft): array
    {
        if ($draft === null || ! $draft->source_url || $draft->model === 'builder') {
            return [];
        }
        $ai = json_decode((string) $draft->raw, true)['ir'] ?? $draft->ir;
        $marks = (array) $draft->marks;
        $out = [];
        $parts = ['market' => null, 'entry' => 'entry', 'stop' => 'stop', 'target' => 'target'];
        foreach ($this->ir['setup'] as $i => $step) {
            $parts["setup{$i}"] = "setup[{$i}]";
        }
        foreach ($parts as $line => $path) {
            $now = $path === null ? [$this->ir['market'], $this->ir['tf'], $this->ir['days'], $this->ir['max_trades_per_day'] ?? 1]
                : data_get($this->ir, str_replace(['[', ']'], ['.', ''], $path));
            $was = $path === null ? [$ai['market'] ?? null, $ai['tf'] ?? null, $ai['days'] ?? null, $ai['max_trades_per_day'] ?? 1]
                : data_get($ai, str_replace(['[', ']'], ['.', ''], $path));
            $choice = collect((array) $draft->choices)->first(fn ($c) => $path !== null && str_starts_with((string) ($c['at'] ?? ''), $path));
            $at = $path !== null ? ($marks[$path] ?? null) : null;
            $out[$line] = match (true) {
                ($choice['auto'] ?? false) => ['kind' => 'added', 'note' => (string) $choice['question']],
                $now != $was => ['kind' => 'changed'],
                $choice !== null => ['kind' => 'choice', 'note' => (string) ($choice['question'] ?? '')],
                $at !== null => ['kind' => 'video', 'at' => $at, 'url' => $draft->source_url.(str_contains($draft->source_url, '?') ? '&' : '?').'t='.self::seconds($at)],
                default => ['kind' => 'ours'],
            };
        }

        return $out;
    }

    private static function seconds(string $at): int
    {
        return array_reduce(explode(':', $at), fn ($s, $p) => $s * 60 + (int) $p, 0);
    }

    private function picture(): ?array
    {
        try {
            return ($this->ir['setup'] ?? []) === [] ? null : app(RulePicture::class)->picture($this->ir);
        } catch (Throwable) {
            return null;
        }
    }

    /** "Open" on a factory reading (SB-4 P3): that reading's rule into the builder; saving makes it the draft's rule. */
    #[On('builder-open-reading')]
    public function openReading(string $key): void
    {
        $d = $this->draftId ? LabRuleDraft::find($this->draftId) : null;
        if ($d === null) {
            return;
        }
        $readings = $d->readings ?? app(\App\Domain\PublicLab\Actions\BuildReadingSet::class)($d->ir ?? [], [], [], 'The saved rule');
        $r = collect($readings)->firstWhere('key', $key);
        if ($r !== null) {
            $this->ir = array_replace($this->blank(), $r['ir']);
            $this->normalize();
        }
    }

    /** "Fix it for me" on a check (owner 17 Dec 2026): the doctor's edits for check $k of the rule as it is now. */
    public function fix(int $k, IrValidator $validator, IrDoctor $doctor): void
    {
        $fix = $doctor->diagnose($this->ir, $validator->validate($this->ir))[$k]['fix'] ?? null;
        if ($fix !== null) {
            $this->ir = $doctor->apply($this->ir, $fix);
            $this->normalize();
        }
    }

    public function addStep(string $block, Vocabulary $vocabulary): void
    {
        $def = $vocabulary->block($block);
        if ($def === null || $def['role'] !== 'setup' || count($this->ir['setup']) >= 8) {
            return;
        }
        $step = ['id' => $this->nextId(), 'block' => $block, 'params' => $this->defaults($def)];
        // a first step looks for its candle between times: the market's own trading day where it has one (NSE), else 08:00–09:00
        $first = (MarketPacks::ofMarket($this->ir['market'] ?? null)['pack']['id'] ?? null) === 'nse'
            && ($day = SessionCatalog::namedWindows($this->ir['market'] ?? null)[0]['id'] ?? null) !== null
            ? ['session' => $day] : ['from' => '08:00', 'to' => '09:00'];
        if ($def['needs_window'] ?? false) {
            $step += ($def['kind'] === 'event' && $this->ir['setup'] !== []) ? ['within_bars' => 3] : ['window' => $first];
        } elseif ($def['kind'] === 'event' && $this->ir['setup'] === []) {
            $step['window'] = $first;
        }
        $this->ir['setup'][] = $step;
        if (($this->ir['direction_from'] ?? null) === null && in_array('direction', $def['outputs'], true)) {
            $this->ir['direction_from'] = $step['id'];
        }
    }

    public function removeStep(int $i): void
    {
        $id = $this->ir['setup'][$i]['id'] ?? null;
        array_splice($this->ir['setup'], $i, 1);
        if (($this->ir['direction_from'] ?? null) === $id) {
            $this->ir['direction_from'] = null;
        }
    }

    public function moveStep(int $i, int $by): void
    {
        $j = $i + $by;
        if (isset($this->ir['setup'][$i], $this->ir['setup'][$j])) {
            [$this->ir['setup'][$i], $this->ir['setup'][$j]] = [$this->ir['setup'][$j], $this->ir['setup'][$i]];
        }
    }

    /** Tick or untick one choice of a list setting (the EMA's candle shapes); an empty list is left out. */
    public function toggleChoice(string $path, string $value): void
    {
        if (! preg_match('/^ir\.setup\.(\d+)\.params\.(\w+)$/', $path, $m) || ! isset($this->ir['setup'][(int) $m[1]])) {
            return;
        }
        $now = (array) ($this->ir['setup'][(int) $m[1]]['params'][$m[2]] ?? []);
        $this->ir['setup'][(int) $m[1]]['params'][$m[2]] = in_array($value, $now, true) ? array_values(array_diff($now, [$value])) : [...$now, $value];
        $this->normalize();
    }

    public function timing(int $i, string $mode): void
    {
        if (! isset($this->ir['setup'][$i])) {
            return;
        }
        $step = &$this->ir['setup'][$i];
        unset($step['window'], $step['within_bars']);
        match ($mode) {
            'within' => $step['within_bars'] = 3,
            'window' => $step['window'] = ['from' => '08:00', 'to' => '09:00'],
            'session' => $step['window'] = ['session' => SessionCatalog::namedWindows($this->ir['market'] ?? null)[0]['id'] ?? 'asia'],
            default => null,  // 'before': checked on the candle that finished the step before (EMA)
        };
    }

    /** "+ Add another way in" (owner 21 Dec 2026): a new empty Buy-if, Sell-if or Trade-if box. */
    public function addWay(string $side): void
    {
        if (! in_array($side, ['long', 'short', 'any'], true) || count($this->ir['ways'] ?? []) >= 6) {
            return;
        }
        $this->ir['ways'][] = ['side' => $side, 'all' => []];
        if ($side !== 'any') {
            $this->ir['side'] = 'both';  // the boxes decide buy or sell
        }
    }

    public function removeWay(int $w): void
    {
        if (isset($this->ir['ways'][$w])) {
            array_splice($this->ir['ways'], $w, 1);
            if ($this->ir['ways'] === []) {
                unset($this->ir['ways']);
            }
        }
    }

    /** "+ and also…": one more line in a box (every line of a box must be true). */
    public function addLine(int $w, string $block, Vocabulary $vocabulary): void
    {
        $def = $vocabulary->block($block);
        if ($def === null || $def['role'] !== 'only_if' || ! isset($this->ir['ways'][$w]) || count($this->ir['ways'][$w]['all']) >= 6) {
            return;
        }
        $this->ir['ways'][$w]['all'][] = ['block' => $block, 'params' => $this->defaults($def)];
        $this->normalize();
    }

    public function removeLine(int $w, int $i): void
    {
        if (isset($this->ir['ways'][$w]['all'][$i])) {
            array_splice($this->ir['ways'][$w]['all'], $i, 1);
        }
    }

    public function addPart(string $part, Vocabulary $vocabulary): void
    {
        $block = ['manage' => 'manage', 'exit' => 'time_exit'][$part] ?? null;
        $max = ['manage' => 4, 'exit' => 2][$part] ?? 0;
        if ($block === null || count($this->ir[$part] ?? []) >= $max) {
            return;
        }
        $this->ir[$part][] = ['block' => $block, 'params' => $this->defaults($vocabulary->block($block))];
        $this->normalize();
    }

    public function removePart(string $part, int $i): void
    {
        if (in_array($part, ['manage', 'exit'], true) && isset($this->ir[$part][$i])) {
            array_splice($this->ir[$part], $i, 1);
        }
    }

    /**
     * What the rule trades (multi-leg plan M2, mockup 119 "What you trade"): the chart itself, or option legs from the
     * option libraries (SC-1 R19). Every choice comes from config/option_rules.json / positions.json via OptionCatalog.
     */
    public function tradeChart(): void
    {
        unset($this->ir['position']);
        if (($this->ir['stop']['params']['at'] ?? null) === 'none') {
            $this->ir['stop']['params'] = ['at' => 'signal_candle', 'offset_pts' => 0];
        }
        $this->normalize();
    }

    public function useTemplate(string $id): void
    {
        $und = OptionCatalog::underlyingOfMarket($this->ir['market'] ?? null);
        $t = OptionCatalog::template($id);
        if ($und === null || $t === null) {
            return;
        }
        $this->ir['position'] = ['instrument' => 'options', 'underlying' => $und['id'], 'template' => $t['id'], 'legs' => $t['legs'],
            'exits' => $this->ir['position']['exits'] ?? []];
        $this->normalize();
    }

    /** A leg from the chain pop-up (B / S on a price) or "+ Add a leg": strikes always as a rule, never a fixed number. */
    #[On('builder-add-leg')]
    public function addLeg(string $side = 'buy', string $kind = 'CE', int $n = 0, string $expiry = 'week', int $en = 0): void
    {
        $und = OptionCatalog::underlyingOfMarket($this->ir['market'] ?? null);
        if ($und === null || count($this->ir['position']['legs'] ?? []) >= OptionCatalog::MAX_LEGS) {
            return;
        }
        $this->ir['position'] ??= ['instrument' => 'options', 'underlying' => $und['id'], 'legs' => [], 'exits' => []];
        $kind = in_array($kind, OptionCatalog::KINDS, true) ? $kind : 'CE';
        $this->ir['position']['legs'][] = ['side' => in_array($side, ['buy', 'sell'], true) ? $side : 'buy', 'kind' => $kind, 'lots' => 1,
            'strike' => ['rule' => 'atm', 'n' => max(-40, min(40, $n))],
            'expiry' => $kind === 'FUT' ? ['rule' => 'month', 'n' => 0] : ['rule' => $expiry, 'n' => max(0, $en)]];
        unset($this->ir['position']['template']);
        $this->normalize();
    }

    /** Several legs picked in the chain pop-up at once (owner 20 Dec 2026: "allow multiple selection"). */
    #[On('builder-add-legs')]
    public function addLegs(array $legs = []): void
    {
        foreach (array_slice($legs, 0, OptionCatalog::MAX_LEGS) as $lg) {
            if (is_array($lg)) {
                $this->addLeg((string) ($lg['side'] ?? 'buy'), (string) ($lg['kind'] ?? 'CE'), (int) ($lg['n'] ?? 0),
                    (string) ($lg['expiry'] ?? 'week'), (int) ($lg['en'] ?? 0));
            }
        }
    }

    public function removeLeg(int $i): void
    {
        if (isset($this->ir['position']['legs'][$i])) {
            array_splice($this->ir['position']['legs'], $i, 1);
            unset($this->ir['position']['template']);
            if ($this->ir['position']['legs'] === []) {
                $this->tradeChart();
            }
        }
    }

    public function addPositionExit(string $kind): void
    {
        if (in_array($kind, OptionCatalog::EXITS, true) && count($this->ir['position']['exits'] ?? []) < 4) {
            $this->ir['position']['exits'][] = ['kind' => $kind, 'value' => str_contains($kind, 'pct') ? 50 : 3000];
        }
    }

    public function removePositionExit(int $i): void
    {
        if (isset($this->ir['position']['exits'][$i])) {
            array_splice($this->ir['position']['exits'], $i, 1);
        }
    }

    /** "Ask for this piece" on a line of the draft: 'n' = a rule the AI said doesn't fit, 't' = a transcript line. */
    public function askLine(string $kind, int $i): void
    {
        $draft = $this->draftId ? LabRuleDraft::find($this->draftId) : null;
        $line = match ($kind) {
            'n' => ['text' => $draft?->not_fitting[$i] ?? null],
            't' => $draft?->transcript[$i] ?? null,
            default => null,
        };
        if (is_string($line['text'] ?? null)) {
            $this->askPiece($line['text'], $line['at'] ?? null);
        }
    }

    /** "Ask for this piece": a rule the blocks can't say yet goes on the list, with its video time, once. */
    public function askPiece(?string $text = null, ?string $at = null): void
    {
        $text = trim((string) ($text ?? $this->missing));
        if (mb_strlen($text) < 5) {
            $this->addError('missing', 'Say in a few words what the missing piece does.');

            return;
        }
        RulePieceRequest::firstOrCreate(
            ['lab_rule_draft_id' => $this->draftId, 'text' => mb_substr($text, 0, 2000)],
            ['video_at' => $at !== null && preg_match('/^\d{1,3}:[0-5]\d$/', $at) ? $at : null, 'asked_by' => auth()->id()],
        );
        $this->missing = '';
        $this->resetErrorBag('missing');
    }

    public function save(SaveBuiltRule $save)
    {
        $this->normalize();
        $draft = $save($this->ir, $this->draftId ? LabRuleDraft::find($this->draftId) : null);

        return $this->redirectRoute('system.lab-requests', ['draft' => $draft->id]);
    }

    public function render(Vocabulary $vocabulary, IrValidator $validator, IrRenderer $renderer)
    {
        if (($hash = md5((string) json_encode($this->ir))) !== $this->sentHash) {
            $this->sentHash = $hash;
            $this->dispatch('builder-rule', ir: $this->ir)->to(BuilderChart::class);
            $this->dispatch('builder-rule', ir: $this->ir)->to(BuilderPayoff::class);
        }
        $errors = $validator->validate($this->ir);
        try {
            $lines = $renderer->lines($this->ir);
            $trigger = $renderer->trigger($this->ir);
        } catch (Throwable) {
            $lines = [];
            $trigger = null;
        }
        $blocks = $vocabulary->all()['blocks'];

        return view('livewire.admin.strategy-builder', [
            'blocks' => $blocks,
            'setupBlocks' => array_filter($blocks, fn ($b) => $b['role'] === 'setup'),
            'trigger' => $trigger,
            'levelOptions' => LevelRegistry::options($this->ir['market'] ?? null, false, []),
            'ruleJson' => json_encode(array_intersect_key($this->ir, array_flip(['market', 'tf', 'tz', 'days', 'max_trades_per_day', 'day_limits', 'side',
                'direction_from', 'setup', 'ways'])), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'checkExamples' => $this->examples($blocks, $renderer),
            'markets' => array_map(fn ($m) => $m[0], QueueTestRun::MARKETS),
            'timeframes' => $vocabulary->timeframes(),
            'days' => self::DAYS,
            'zones' => self::ZONES,
            'sessions' => SessionCatalog::namedWindows($this->ir['market'] ?? null),
            'checks' => app(IrDoctor::class)->diagnose($this->ir, $errors),
            'lines' => $lines,
            'pic' => $this->picture(),
            'draft' => $draft = ($this->draftId ? LabRuleDraft::find($this->draftId) : null),
            'origins' => $this->origins($draft),
            'drafts' => LabRuleDraft::query()->whereNotNull('ir')->latest('id')->limit(20)->get(['id', 'summary', 'status', 'ir']),
            'asked' => RulePieceRequest::query()->latest('id')->limit(30)->get(),
            'refs' => fn (int $before, array $needs = [], bool $whole = true) => $this->refOptions($blocks, $before, $needs, $whole),
            'optionsUnderlying' => OptionCatalog::underlyingOfMarket($this->ir['market'] ?? null),
            'optionTemplates' => OptionCatalog::templates(),
            'strikeRules' => OptionCatalog::rules('strikes'),
            'expiryRules' => OptionCatalog::rules('expiries'),
            'priceModes' => OptionCatalog::priceModes(),
            'packs' => MarketPacks::packs(),
            'packTrades' => MarketPacks::trades(),
            'packTfs' => MarketPacks::timeframes(),
            'here' => MarketPacks::ofMarket($this->ir['market'] ?? null),
        ]);
    }

    /** "1H RSI(14) is above 45": each check's words with its usual settings (the picker's second tap). */
    private function examples(array $blocks, IrRenderer $renderer): array
    {
        $out = [];
        foreach ($blocks as $k => $def) {
            if ($def['role'] === 'only_if') {
                try {
                    $out[$k] = $renderer->words(['block' => $k, 'params' => $this->defaults($def)], $this->ir);
                } catch (Throwable) {
                    $out[$k] = '';
                }
            }
        }

        return $out;
    }

    /**
     * Earlier steps a setting can point at: the whole step (when it gives what the setting needs) and each output.
     *
     * @return array<string, string> value => label
     */
    private function refOptions(array $blocks, int $before, array $needs = [], bool $wholeStep = true): array
    {
        $out = [];
        foreach (array_slice($this->ir['setup'], 0, $before) as $n => $step) {
            $def = $blocks[$step['block']] ?? null;
            if ($def === null) {
                continue;
            }
            $name = 'Step '.($n + 1).' · '.$def['label'];
            $marks = $step['block'] === 'marks';  // SB-4: any marked level, then the one a sweep / break used
            if ($wholeStep && $needs !== [] && array_diff($needs, $def['outputs']) === []) {
                $out[$step['id']] = $marks ? $name.' · any marked level' : $name;
            }
            foreach ($def['outputs'] as $o) {
                $out[$step['id'].'.'.$o] = $name.' · '.($marks ? 'the used level’s ' : '').self::outputLabel($o);
            }
        }
        if (array_diff($needs, ['high', 'low', 'range']) === []) {  // the global levels (config/levels.json, SB-4 P1)
            $out += LevelRegistry::options($this->ir['market'] ?? null, $wholeStep, $needs);
        }

        return $out;
    }

    public static function outputLabel(string $o): string
    {
        return ['far' => 'far side', 'near' => 'near side', 'candle' => 'its candle', 'mid' => 'middle', 'extreme' => 'extreme'][$o] ?? $o;
    }

    /** One enum value in plain words, without the numbers it fills in from other settings. */
    public static function choiceWords(array $spec, string $value): string
    {
        $w = trim(preg_replace('/\s*\{[^}]*\}\s*/', ' … ', $spec['words'][$value] ?? str_replace('_', ' ', $value)));

        return preg_match('/[a-z]{3}/', $w) ? $w : (['r' => 'a multiple of R', 'level' => 'a level from a step'][$value] ?? str_replace('_', ' ', $value));
    }

    private function blank(): array
    {
        return [
            'ir_version' => 1,
            'vocabulary_version' => app(Vocabulary::class)->version(),
            'key' => '',
            'name' => '',
            'market' => 'xau',
            'tf' => '15m',
            'tz' => 'Europe/London',
            'days' => ['mon', 'tue', 'wed', 'thu', 'fri'],
            'max_trades_per_day' => 1,
            'side' => 'both',
            'direction_from' => null,
            'setup' => [],
            'entry' => ['block' => 'order', 'params' => ['type' => 'stop', 'at' => 'signal_candle', 'offset_pts' => 0, 'valid_bars' => 2]],
            'stop' => ['block' => 'stop', 'params' => ['at' => 'signal_candle', 'offset_pts' => 0]],
            'target' => ['block' => 'target', 'params' => ['kind' => 'r', 'r' => 2]],
            'manage' => [],
            'exit' => [],
        ];
    }

    private function defaults(array $def): array
    {
        $p = [];
        foreach ($def['params'] as $name => $s) {
            if (array_key_exists('default', $s)) {
                $p[$name] = $s['default'];
            } elseif (($s['required'] ?? false) && $s['type'] === 'enum') {
                $p[$name] = $s['values'][0];
            } elseif (($s['required'] ?? false) && $s['type'] === 'timeframes') {
                $p[$name] = [$this->ir['tf'] ?? '15m'];
            } elseif (($s['required'] ?? false) && $s['type'] === 'marks') {
                $p[$name] = ['lvl:prev_day'];  // every market has one; the person ticks the sessions they want
            }
        }

        return $p;
    }

    private function nextId(): string
    {
        $used = array_column($this->ir['setup'], 'id');
        foreach (range('a', 'z') as $c) {
            if (! in_array($c, $used, true)) {
                return $c;
            }
        }

        return 's'.count($used);
    }

    /** Casts what the form sends back to the types the blocks expect, and keeps only the settings that apply. */
    private function normalize(): void
    {
        $vocabulary = app(Vocabulary::class);
        $ir = &$this->ir;
        $ir['name'] = trim((string) ($ir['name'] ?? ''));
        if ($this->autoKey || ($ir['key'] ?? '') === '') {
            $key = rtrim(Str::limit(Str::slug($ir['name']), 49, ''), '-');
            $ir['key'] = strlen($key) >= 2 ? $key : 'rule';
        }
        $ir['max_trades_per_day'] = is_numeric($ir['max_trades_per_day'] ?? null) ? (int) $ir['max_trades_per_day'] : 1;
        $ir['days'] = array_values(array_intersect(self::DAYS, (array) ($ir['days'] ?? [])));
        $day = [];
        foreach (['max_losses', 'max_consecutive_losses', 'wait_after_stop_min'] as $k) {
            $v = $ir['day_limits'][$k] ?? null;
            if ($v !== null && $v !== '') {
                $day[$k] = is_numeric($v) ? (int) $v : $v;
            }
        }
        $after = array_filter((array) ($ir['day_limits']['after_losses'] ?? []), fn ($v) => $v !== null && $v !== '');
        if ($after !== []) {
            $day['after_losses'] = array_map(fn ($v) => is_numeric($v) ? (int) $v : $v, $after);
        }
        if (in_array($ir['day_limits']['skip_expiry'] ?? null, ['week', 'month'], true)) {
            $day['skip_expiry'] = $ir['day_limits']['skip_expiry'];
        }
        if ($day === []) {
            unset($ir['day_limits']);
        } else {
            $ir['day_limits'] = $day;
        }
        if (($ir['direction_from'] ?? '') === '') {
            $ir['direction_from'] = null;
        }
        foreach ($ir['setup'] as &$step) {
            if (isset($step['window']['session']) && array_key_exists('minutes', $step['window'])) {
                $m = $step['window']['minutes'];
                if ($m === '' || $m === null) {
                    unset($step['window']['minutes']);
                } elseif (is_numeric($m)) {
                    $step['window']['minutes'] = (int) $m;
                }
            }
        }
        unset($step);
        foreach ($ir['setup'] as &$step) {
            if (isset($step['within_bars'])) {
                $step['within_bars'] = is_numeric($step['within_bars']) ? (int) $step['within_bars'] : $step['within_bars'];
            }
            $step['params'] = $this->cast($vocabulary->block($step['block']) ?? ['params' => []], $step['params'] ?? [], $step['block']);
        }
        unset($step);
        foreach ($ir['ways'] ?? [] as $w => $way) {
            foreach ($way['all'] ?? [] as $k => $b) {
                $ir['ways'][$w]['all'][$k]['params'] = $this->cast($vocabulary->block($b['block']) ?? ['params' => []], $b['params'] ?? [], $b['block']);
            }
        }
        foreach (['entry', 'stop', 'target'] as $part) {
            $ir[$part]['params'] = $this->cast($vocabulary->block($ir[$part]['block']) ?? ['params' => []], $ir[$part]['params'] ?? [], $ir[$part]['block']);
        }
        foreach (['manage', 'exit'] as $part) {
            foreach ($ir[$part] as &$b) {
                $b['params'] = $this->cast($vocabulary->block($b['block']) ?? ['params' => []], $b['params'] ?? [], $b['block']);
            }
            unset($b);
        }
        $this->normalizePosition();
    }

    /** Legs as the option libraries expect them: numbers as numbers, each rule's own setting only (SC-1 R19). */
    private function normalizePosition(): void
    {
        $ir = &$this->ir;
        if (($ir['position']['instrument'] ?? null) !== 'options') {
            unset($ir['position']);
            $ir['ir_version'] = 1;

            return;
        }
        $und = OptionCatalog::underlyingOfMarket($ir['market'] ?? null);
        if ($und === null) {  // the market changed to one without options: back to trading the chart
            $this->tradeChart();

            return;
        }
        $ir['ir_version'] = 2;
        $ir['position']['underlying'] = $und['id'];
        $num = fn ($v) => is_numeric($v) ? $v + 0 : $v;
        foreach ($ir['position']['legs'] as &$lg) {
            $lg['lots'] = is_numeric($lg['lots'] ?? null) ? (int) $lg['lots'] : ($lg['lots'] ?? 1);
            foreach (['strike' => 'strikes', 'expiry' => 'expiries'] as $k => $group) {
                $r = OptionCatalog::rule($group, (string) ($lg[$k]['rule'] ?? ''));
                if ($r === null) {
                    continue;
                }
                $keep = ['rule' => $r['id']];
                foreach (array_filter([$r['param'] ?? null, $r['extra'] ?? null]) as $spec) {
                    $v = $lg[$k][$spec['key']] ?? $spec['default'];
                    $keep[$spec['key']] = $v === '' ? $spec['default'] : ($spec['type'] === 'int' && is_numeric($v) ? (int) $v : $num($v));
                }
                $lg[$k] = $keep;
            }
            if (($lg['kind'] ?? null) === 'FUT') {
                unset($lg['strike']);
            } elseif (! isset($lg['strike'])) {
                $lg['strike'] = ['rule' => 'atm', 'n' => 0];
            }
        }
        unset($lg);
        foreach ($ir['position']['exits'] ?? [] as $j => $x) {
            $ir['position']['exits'][$j]['value'] = $num($x['value'] ?? 0);
        }
        if (($ir['position']['prices'] ?? 'intraday') === 'intraday') {
            unset($ir['position']['prices']);
        }
    }

    private function cast(array $def, array $params, string $block): array
    {
        $conditional = IrValidator::CONDITIONAL[$block] ?? null;
        $needed = IrValidator::needed($block, $params);
        $out = [];
        foreach ($def['params'] as $name => $s) {
            if (! array_key_exists($name, $params)) {
                continue;
            }
            if ($conditional && in_array($name, $conditional[1], true) && $name !== $needed) {
                continue;
            }
            $v = $params[$name];
            if ($v === '' || $v === null) {
                continue;
            }
            $out[$name] = match ($s['type']) {
                'int' => is_numeric($v) ? (int) $v : $v,
                'number' => is_numeric($v) ? $v + 0 : $v,
                'bool' => (bool) $v,
                'timeframes' => array_values(array_intersect(app(Vocabulary::class)->timeframes(), (array) $v)),
                'enums' => array_values(array_intersect($s['values'], (array) $v)),
                'marks' => array_values(array_unique(array_map('strval', (array) $v))),
                default => $v,
            };
            if (in_array($s['type'], ['enums', 'marks'], true) && $out[$name] === []) {
                unset($out[$name]);
            }
        }

        return $out;
    }
}
