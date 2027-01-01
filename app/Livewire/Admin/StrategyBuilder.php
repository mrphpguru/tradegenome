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
use App\Domain\StrategyCompiler\Blocks\OpenFor;
use App\Domain\StrategyCompiler\Blocks\OptionCatalog;
use App\Domain\StrategyCompiler\Blocks\PerpRules;
use App\Domain\StrategyCompiler\Blocks\RulePicture;
use App\Domain\StrategyCompiler\Blocks\MarkCatalog;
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
    use Concerns\EditsLegRules;

    private const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    public const ZONES = ['Europe/London' => 'London', 'America/New_York' => 'New York', 'Asia/Kolkata' => 'India (IST)',
        'Asia/Tokyo' => 'Tokyo', 'UTC' => 'UTC'];

    private const SAMPLE = 'contracts/samples/strategy_ir_v1_london_pullback.json';

    #[Url(as: 'draft')]
    public ?int $draftId = null;

    /** The backtest this page has shown running: when it ends, the waiting screen opens into its profit line. */
    #[\Livewire\Attributes\Locked]
    public ?int $watchedRun = null;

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

    /** MCX contract size (owner 22 Dec 2026: "gold has many, consider all"): GOLD, GOLDM, GOLDPETAL …; '' = no sizes. */
    public string $pickSize = '';

    /** Step 4 "Count money on" (owner 21 Dec 2026): inr (whole trade in ₹, the default), pct (% of premium), pts (chart points). */
    public string $money = 'inr';

    public function mount(): void
    {
        abort_unless(auth()->user()?->isSuperAdmin() === true, 403);
        $draft = $this->draftId ? LabRuleDraft::find($this->draftId) : null;
        $this->draftId = $draft?->id;
        $this->ir = is_array($draft?->ir) ? array_replace($this->blank(), $draft->ir) : $this->blank();
        $this->autoKey = ! is_array($draft?->ir);
        if ($draft === null) {
            $this->stage = 'market';
        } else {
            $this->openSaved($draft);
        }
    }

    /**
     * A rule saved from the builder (?draft=N, "Edit", or "Or start from") opens on Step 5 "Your trade, start to end": its story with a
     * Change link per step, in the step-by-step builder, never the old all-in-one page (owner 21 Dec 2026: "it is old").
     */
    private function openSaved(?LabRuleDraft $draft = null): void
    {
        if ($draft !== null && ($draft->source_url || $draft->model !== 'builder')) {
            if (isset($this->ir['source']['instrument']['pack'])) {  // owner 28 Dec 2026: a video draft walks the steps from screen 1, filled from the video
                $this->restorePicks();
                $this->stage = 'market';

                return;
            }
            $this->stage = 'build';  // an older AI / video draft keeps the full page: its video words and our-choice marks live there

            return;
        }
        $this->restorePicks();
        $this->money = self::moneyOf($this->ir);
        $this->legOpen = 'saved';
        $this->stage = 'review';
    }

    /** The market screen's picks (pack, asset, trade, timeframe, name) read back from the rule itself. */
    private function restorePicks(): void
    {
        $of = MarketPacks::ofMarket($this->ir['market'] ?? null);
        if ($of !== null) {
            $this->pickPack = $of['pack']['id'];
            $this->pickAsset = $of['asset']['id'];
            $chart = array_values(array_diff($of['asset']['trades'], ['options']));
            $this->pickTrade = $this->tradeOf($this->ir) ?? ($chart[0] ?? $of['asset']['trades'][0]);
            $this->pickTrade = in_array($this->pickTrade, $of['asset']['trades'], true) ? $this->pickTrade : $of['asset']['trades'][0];
            $this->pickTf = in_array($this->ir['tf'] ?? '', MarketPacks::timeframes(), true) ? $this->ir['tf'] : MarketPacks::defaultTf();
            $this->pickSize = (string) ($this->ir['position']['size'] ?? '');
            $this->fitSize();
        }
        $this->pickName = (string) ($this->ir['name'] ?? '');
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
        $this->pickSize = '';
        $this->fitSize();
    }

    public function chooseTrade(string $id): void
    {
        if (in_array($id, MarketPacks::asset($this->pickPack, $this->pickAsset)['trades'] ?? [], true)) {
            $this->pickTrade = $id;
            $this->fitSize();
        }
    }

    public function chooseSize(string $id): void
    {
        if (in_array($id, array_column($this->sizes(), 'id'), true)) {
            $this->pickSize = $id;
        }
    }

    /**
     * The contract sizes the picked asset can trade for the picked trade (MCX, owner 22 Dec 2026: "price is same for mini and
     * main, only lot size differs"): every size for futures, only sizes with listed options for options and hybrid.
     *
     * @return list<array<string, mixed>>
     */
    public function sizes(): array
    {
        $asset = MarketPacks::asset($this->pickPack, $this->pickAsset);
        $und = $asset ? OptionCatalog::underlyingOfMarket($asset['market'] ?? null) : null;

        return array_values(array_filter($und['sizes'] ?? [], fn ($z) => $this->pickTrade === 'futures' || ($z['options'] ?? true)));
    }

    private function fitSize(): void
    {
        $ids = array_column($this->sizes(), 'id');
        $this->pickSize = $ids === [] ? '' : (in_array($this->pickSize, $ids, true) ? $this->pickSize : $ids[0]);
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

        $size = collect($this->sizes())->firstWhere('id', $this->pickSize)['name'] ?? $asset['name'] ?? '';

        return $asset === null ? '' : trim($size.' '.mb_strtolower($trade).' '.strtoupper($this->pickTf));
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
        $keep = $same && ($this->ir['setup'] ?? []) !== [];  // back from "Change market" on the same market: its days and clock stay
        $this->ir = ($this->ir['setup'] ?? []) !== [] ? $this->ir : $this->blank();
        $this->ir['market'] = $asset['market'];
        $this->ir['tf'] = $this->pickTf;
        $this->clockCandles();
        if (! $keep) {
            $this->ir['tz'] = $pack['tz'];
            $this->ir['days'] = $pack['days'];
        }
        $name = trim($this->pickName);
        if ($name !== '' || ($this->ir['name'] ?? '') === '') {
            $this->ir['name'] = $name !== '' ? $name : $this->autoName();
        }
        $this->fitSize();
        $futLegs = $this->pickTrade === 'futures' && $this->pickSize !== '';  // MCX futures: one future with the signal, in its size
        if (in_array($this->pickTrade, ['options', 'hybrid'], true) || $futLegs) {
            if (! $same || $this->tradeOf($this->ir) !== $this->pickTrade) {
                $this->useTemplate(['hybrid' => 'future_protective_put', 'futures' => 'future_signal'][$this->pickTrade] ?? 'buy_one');
            }
            if ($this->pickSize !== '' && isset($this->ir['position'])) {
                $this->ir['position']['size'] = $this->pickSize;
            }
        } else {
            $this->tradeChart();
        }
        if ($pack['id'] === 'crypto') {  // the crypto How much step (owner 23 Dec 2026): sized from config/perp_rules.json
            $this->ir['money'] = is_array($this->ir['money'] ?? null) && PerpRules::errors($this->ir['money']) === [] ? $this->ir['money'] : PerpRules::defaults();
        } else {
            unset($this->ir['money']);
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

    /**
     * When should the trade start → When to exit? (Step 4, owner 21 Dec 2026). The first visit of an options rule with no
     * exits yet gets the agreed defaults: profit ₹3,000, loss ₹2,000, out 15 minutes before the session ends.
     */
    public function toExits(): void
    {
        $this->normalize();
        if ($this->draftId === null && self::tradeOf($this->ir) !== null && ($this->ir['position']['exits'] ?? []) === [] && ($this->ir['exit'] ?? []) === []
            && self::legMode($this->ir) === 'off') {
            $this->ir['position']['exits'] = [['kind' => 'profit_inr', 'value' => 3000], ['kind' => 'loss_inr', 'value' => 2000]];
            if (($at = $this->closeTime()) !== null) {
                $this->ir['exit'] = [['block' => 'time_exit', 'params' => ['at' => $at]]];
            }
            if (($this->ir['stop']['params']['at'] ?? null) !== 'points') {
                $this->ir['stop']['params'] = ['at' => 'none', 'offset_pts' => 0];
            }
            if (($this->ir['target']['params']['kind'] ?? null) !== 'points') {
                $this->ir['target']['params'] = ['kind' => 'none'];
            }
            $this->normalize();
        }
        $this->money = self::moneyOf($this->ir);
        $this->stage = 'exit';
    }

    /** "It has been open for": a number with its unit (owner 28 Dec 2026: minutes, days, weeks or months). */
    public function openFor(mixed $n, string $unit): void
    {
        $k = array_search('time_in_trade', array_column($this->ir['exit'] ?? [], 'block'), true);
        if ($k !== false && (int) $n > 0) {
            $this->ir['exit'][$k]['params']['minutes'] = OpenFor::minutes((int) $n, $unit);
        }
    }

    /** When to exit → Step 5 "Your trade, start to end" (owner 21 Dec 2026). */
    public function toReview(): void
    {
        $this->normalize();
        $this->stage = 'review';
    }

    /** A crypto rule (owner 23 Dec 2026): its own six steps, Market · Start · Which way · How much · Exit · Check. NSE and MCX keep theirs. */
    public static function isCrypto(array $ir): bool
    {
        return (MarketPacks::ofMarket($ir['market'] ?? null)['pack']['id'] ?? null) === 'crypto';
    }

    /** Whether a step of the rule gives this output (its block's outputs, contracts/strategy_vocabulary.json). */
    public static function makes(array $ir, string $output): bool
    {
        $blocks = app(Vocabulary::class)->all()['blocks'];

        return collect($ir['setup'] ?? [])->contains(fn ($st) => in_array($output, $blocks[$st['block']]['outputs'] ?? [], true));
    }

    /**
     * The stops a chart rule can use: the signal candle, the swing and the trend line or level only when a step gives them (a
     * rule whose stop has no price never trades). The one already chosen always stays in the list.
     *
     * @return list<string>
     */
    public static function stopChoices(array $ir): array
    {
        $needs = ['signal_candle' => 'candle', 'line' => 'line', 'swing' => 'swing'];
        $now = $ir['stop']['params']['at'] ?? null;

        return array_values(array_filter(['signal_candle', 'line', 'swing', 'points', 'atr', 'level'],
            fn ($at) => $at === $now || ! isset($needs[$at]) || self::makes($ir, $needs[$at])));
    }

    /** The targets a chart rule can use: parts of the last move only after a Fibonacci pullback. The one chosen always stays. */
    public static function targetChoices(array $ir): array
    {
        $now = $ir['target']['params']['kind'] ?? null;

        return array_values(array_filter(['r', 'move_end', 'move_127', 'move_162', 'points', 'level'],
            fn ($k) => $k === $now || ! str_starts_with($k, 'move_') || IrValidator::hasMove($ir['setup'] ?? [])));
    }

    /** The stop for a start with no signal candle: ATR from entry, its usual multiple from the vocabulary. */
    public static function atrStop(): array
    {
        return ['at' => 'atr', 'atr_mult' => app(Vocabulary::class)->block('stop')['params']['atr_mult']['default'], 'offset_pts' => 0];
    }

    /** Crypto Step 3 "Buy, sell, or both?". */
    public function toWay(): void
    {
        if (self::isCrypto($this->ir)) {
            $this->normalize();
            $this->stage = 'way';
        }
    }

    /** Crypto Step 4 "How much goes into one trade?": the money settings from config/perp_rules.json. */
    public function toSize(): void
    {
        if (self::isCrypto($this->ir)) {
            $this->normalize();
            if (! is_array($this->ir['money'] ?? null)) {
                $this->ir['money'] = PerpRules::defaults();
            }
            $this->stage = 'size';
        }
    }

    /**
     * Which way the trade goes (crypto Step 3): 'signal' = the start's own direction (an EMA or RSI cross up buys, down
     * sells), 'long' / 'short' = one side only, 'own' = Buy if / Sell if boxes; 'none' = not chosen yet.
     */
    public static function wayOf(array $ir): string
    {
        $setup = $ir['setup'] ?? [];

        return match (true) {
            array_filter($ir['ways'] ?? [], fn ($w) => ($w['side'] ?? null) !== 'any') !== [] => 'own',
            in_array($ir['side'] ?? 'both', ['long', 'short'], true) => $ir['side'],
            ($ir['direction_from'] ?? null) !== null && in_array($ir['direction_from'], array_column($setup, 'id'), true) => 'signal',
            default => 'none',
        };
    }

    public function setWay(string $mode): void
    {
        $setup = $this->ir['setup'] ?? [];
        $blocks = app(Vocabulary::class)->all()['blocks'];
        $signal = collect($setup)->first(fn ($st) => in_array('direction', $blocks[$st['block']]['outputs'] ?? [], true));
        if ($mode === 'signal' && $signal === null) {
            return;  // a clock start has no up or down
        }
        match ($mode) {
            'signal' => [$this->ir['side'], $this->ir['direction_from']] = ['both', $signal['id']],
            'long', 'short' => $this->ir['side'] = $mode,
            'own' => $this->ir['side'] = 'both',
            default => null,
        };
        $gates = array_values(array_filter($this->ir['ways'] ?? [], fn ($w) => ($w['side'] ?? null) === 'any'));  // crypto's Only if stays
        if ($mode === 'own') {
            if (count($this->ir['ways'] ?? []) === count($gates)) {
                $this->ir['ways'] = array_merge([['side' => 'long', 'all' => []], ['side' => 'short', 'all' => []]], $gates);
            }
        } elseif (in_array($mode, ['signal', 'long', 'short'], true)) {
            $this->ir['ways'] = $gates;
            if ($gates === []) {
                unset($this->ir['ways']);
            }
        }
        $this->normalize();
    }

    public function setSizeMode(string $mode): void
    {
        if (isset(PerpRules::all()['size_modes'][$mode]) && is_array($this->ir['money'] ?? null)) {
            $this->ir['money']['size'] = ['mode' => $mode, 'value' => PerpRules::sizeDefault($mode, $this->ir['money']['wallet'])];
        }
    }

    public function setWallet(string $wallet): void
    {
        if (PerpRules::wallet($wallet) !== null && is_array($this->ir['money'] ?? null)) {
            $mode = $this->ir['money']['size']['mode'] ?? 'fixed';
            $this->ir['money'] = ['wallet' => $wallet, 'size' => ['mode' => $mode, 'value' => PerpRules::sizeDefault($mode, $wallet)],
                'leverage' => $this->ir['money']['leverage'] ?? PerpRules::all()['leverage']['default'],
                'test_wallet' => PerpRules::wallet($wallet)['test_wallet_default']];
        }
    }

    public function setLeverage(int $x): void
    {
        if (in_array($x, PerpRules::all()['leverage']['choices'], true) && is_array($this->ir['money'] ?? null)) {
            $this->ir['money']['leverage'] = $x;
        }
    }

    /** A red point on Step 5: back to the step that owns it. */
    public function goStep(string $step, ?string $focus = null): void
    {
        if ($focus !== null && preg_match('/^p-ir-[a-z0-9-]+$/', $focus)) {
            $this->dispatch('builder-focus', id: $focus);  // the page scrolls to that setting and lights it up
        }
        match ($step) {
            'market' => $this->changeMarket(),
            'trade' => $this->toTrade(),
            'start' => $this->toStart(),
            'way' => $this->toWay(),
            'size' => $this->toSize(),
            'exit' => $this->toExits(),
            'review' => $this->toReview(),
            default => null,
        };
    }

    /**
     * ① Save ② Backtest in one tap (Step 5): the rule is saved as a draft, approved as a version (the same rule twice =
     * the same version) and its official test is queued on its own market. Nothing runs while any check is red.
     */
    public function saveAndTest(SaveBuiltRule $save, \App\Domain\PublicLab\Actions\DecideRuleDraft $decide, QueueTestRun $queue): void
    {
        $this->normalize();
        $this->resetErrorBag('review');
        $errors = app(IrValidator::class)->validate($this->ir);
        if (trim((string) ($this->ir['name'] ?? '')) === '') {
            array_unshift($errors, 'Give it a name.');
        }
        foreach (app(\App\Domain\StrategyCompiler\Blocks\IrClashes::class)->of($this->ir) as $c) {
            $errors[] = $c['text'];
        }
        if ($errors !== []) {
            $this->addError('review', 'Not saved yet: '.implode(' ', array_map(fn ($m) => rtrim((string) $m, '.').'.', array_slice($errors, 0, 3))));

            return;
        }
        try {
            $draft = $this->savedDraft();  // the same rule saved before: that draft and version, never a copy
            if ($draft === null) {
                $draft = $save($this->ir, $this->draftId ? LabRuleDraft::find($this->draftId) : null);
            }
            app(\App\Domain\PublicLab\Actions\RetireRuleDraft::class)->restore($draft);  // worked on again: back in the list
            $this->draftId = $draft->id;
            $version = $draft->status === \App\Domain\PublicLab\Enums\LabDraftStatus::Approved ? $draft->version : $decide->approve($draft, auth()->user());
            $market = (string) $this->ir['market'];
            $has = \App\Domain\Strategy\Models\StrategyTestRun::where('strategy_version_id', $version->id)->where('market', $market)
                ->where('kind', \App\Domain\Strategy\Models\StrategyTestRun::OFFICIAL)->where('status', '!=', 'failed')->get()
                ->contains(fn ($r) => \App\Domain\Strategy\Support\RuleEngine::counts($r));
            if (! $has) {
                $queue($version, $market, 'all', auth()->user());
            }
        } catch (\InvalidArgumentException $e) {
            $this->addError('review', $e->getMessage());
        }
    }

    /**
     * The approved draft of exactly this rule, if it was saved before: compared by content hash (the database's JSON
     * column reorders keys, so a plain JSON compare never matched on MySQL and every click saved a new copy).
     */
    private function savedDraft(): ?LabRuleDraft
    {
        $hash = app(\App\Domain\StrategyCompiler\Blocks\IrHasher::class)->hash($this->ir);
        $mine = $this->draftId ? LabRuleDraft::find($this->draftId) : null;
        if ($mine && $mine->status === \App\Domain\PublicLab\Enums\LabDraftStatus::Approved && $mine->version?->ir_hash === $hash) {
            return $mine;
        }
        $version = \App\Domain\Strategy\Models\StrategyVersion::where('ir_hash', $hash)
            ->whereHas('strategy', fn ($q) => $q->where('user_id', auth()->id()))->latest('id')->first();

        return $version ? LabRuleDraft::where('strategy_version_id', $version->id)->where('status', \App\Domain\PublicLab\Enums\LabDraftStatus::Approved)->oldest('id')->first() : null;
    }

    /** ③ Paper (Step 5): the existing block-rule paper runner and its Telegram cards; pause the same way. */
    public function paperStage(bool $start, \App\Domain\Strategy\Actions\ChangeStrategyStage $change): void
    {
        $this->resetErrorBag('review');
        $review = $this->review();
        $version = $review['version'] ?? null;
        if ($version === null) {
            return;
        }
        try {
            if ($start) {
                app(\App\Domain\PublicLab\Actions\RetireRuleDraft::class)->restore($review['draft']);
            }
            $change($version, (string) $this->ir['market'], $start ? \App\Domain\Strategy\Enums\StrategyStage::Paper : \App\Domain\Strategy\Enums\StrategyStage::Paused, auth()->user());
        } catch (\InvalidArgumentException $e) {
            $this->addError('review', $e->getMessage());
        }
    }

    /**
     * Step 5's state: the saved draft and version of exactly this rule, its official test, paper stage and record, the
     * trades with their Story links, and the headline numbers as Sentinel wrote them.
     */
    private function review(): array
    {
        $hasher = app(\App\Domain\StrategyCompiler\Blocks\IrHasher::class);
        $draft = $this->draftId ? LabRuleDraft::find($this->draftId) : null;
        $saved = $draft !== null && $hasher->hash($draft->ir ?? []) === $hasher->hash($this->ir);
        if (! $saved && ($found = $this->savedDraft()) !== null) {  // saved before (another visit): show that one
            [$draft, $saved] = [$found, true];
        }
        $version = $saved && $draft->status === \App\Domain\PublicLab\Enums\LabDraftStatus::Approved ? $draft->version : null;
        $market = (string) ($this->ir['market'] ?? '');
        $run = $version ? \App\Domain\Strategy\Models\StrategyTestRun::where('strategy_version_id', $version->id)->where('market', $market)
            ->where('kind', \App\Domain\Strategy\Models\StrategyTestRun::OFFICIAL)->latest('id')->first() : null;
        $done = $run?->status === \App\Domain\Strategy\Enums\TestRunStatus::Done;
        if (in_array($run?->status, [\App\Domain\Strategy\Enums\TestRunStatus::Queued, \App\Domain\Strategy\Enums\TestRunStatus::Running], true)) {
            $this->watchedRun = $run->id;
        }
        $trades = $done ? \App\Domain\Strategy\Support\TestRunTrades::rows($run) : [];
        $res = $done ? \App\Domain\Strategy\Support\TestRunTrades::tested($run) : [];
        $kpi = null;
        if ($done) {
            if (isset($res['money'])) {
                $m = $res['money'];
                $kpi = ['trades' => (int) ($m['trades'] ?? 0), 'won' => ($m['trades'] ?? 0) ? round(100 * ($m['wins'] ?? 0) / $m['trades']) : null,
                    'money' => (float) ($m['net_inr'] ?? 0), 'dip' => (float) ($m['worst_drawdown_inr'] ?? 0), 'unit' => 'inr'];
            } else {
                $eq = $peak = $dip = 0.0;
                foreach ($trades as $t) {
                    $eq += (float) $t['r'];
                    $peak = max($peak, $eq);
                    $dip = min($dip, $eq - $peak);
                }
                $kpi = ['trades' => (int) ($res['trades'] ?? count($trades)), 'won' => isset($res['win_pct']) ? round((float) $res['win_pct']) : null,
                    'money' => (float) ($res['net_r'] ?? 0), 'dip' => round($dip, 2), 'unit' => 'r'];
            }
        }
        $stage = $version ? \App\Domain\Strategy\Models\StrategyStageChange::current($version->id, $market)?->stage : null;

        $numbers = $done && ! isset($res['money']) && self::isCrypto($this->ir) && is_array($this->ir['money'] ?? null)
            ? \App\Domain\Strategy\Support\BacktestNumbers::of($trades, $res, $this->ir['money'], $market, (string) ($this->ir['tz'] ?? 'UTC')) : null;

        return ['draft' => $draft, 'saved' => $saved, 'version' => $version, 'run' => $run, 'done' => $done, 'kpi' => $kpi, 'numbers' => $numbers,
            'waited' => $run !== null && $run->id === $this->watchedRun,
            'outdated' => \App\Domain\Strategy\Support\RuleEngine::outdated($run),
            'short' => $done ? \App\Domain\Strategy\Support\RuleEngine::shortHistory($res) : [],
            'why_none' => $done ? \App\Domain\Strategy\Support\RuleEngine::noTrades($res, $version?->ir ?? $this->ir) : null,
            'trades' => $trades, 'stage' => $stage, 'paper' => $version ? \App\Domain\Strategy\Support\PaperRecord::read($version->id, $market) : null,
            'same' => $done && $version ? $this->sameRule($version, $numbers, $kpi, $res) : null, 'examHidden' => $res['exam_hidden'] ?? null,
            'examAfter' => $version ? \App\Domain\PublicLab\Support\ExamWindow::madeAfter($version) : null];  // split-rule-1
    }

    /**
     * "Try the same rule on another market" (owner 23 Dec 2026, "Yah like it"; 24 Dec "yes add it [to NSE and MCX], in
     * future we will add instruments"): this rule's own result and one row for every other instrument of its market pack
     * (config/market_packs.json, so the list grows as instruments are built; planned ones show as coming). Each row is its
     * own official test of the SAME version (no copy, nothing in the rule changes), losing ones kept. A rule that can't
     * move as it is (settings in price points, or a contract size of its own instrument) gets a copy for that instrument.
     *
     * @return array{rows: list<array<string, mixed>>, points: list<array<string, mixed>>, copy: ?string, pack: string}
     */
    private function sameRule(\App\Domain\Strategy\Models\StrategyVersion $version, ?array $own, ?array $kpi = null, array $res = []): array
    {
        $tz = (string) ($this->ir['tz'] ?? 'UTC');
        $of = MarketPacks::ofMarket($this->ir['market'] ?? null);
        $crypto = self::isCrypto($this->ir);
        $symbol = $crypto ? (PerpRules::wallet($this->ir['money']['wallet'] ?? null)['symbol'] ?? '') : '₹';
        $numbersOf = function (?\App\Domain\Strategy\Models\StrategyTestRun $run, string $market) use ($crypto, $tz, $symbol) {
            $res = $run ? \App\Domain\Strategy\Support\TestRunTrades::masked($run, $run->result ?? []) : [];
            if ($crypto && ! isset($res['money'])) {
                $n = \App\Domain\Strategy\Support\BacktestNumbers::of(\App\Domain\Strategy\Support\TestRunTrades::rows($run), $res, $this->ir['money'], $market, $tz);

                return ['trades' => $n['trades'] ?? 0, 'win_pct' => $n['win_pct'] ?? null, 'net' => $n['net'] ?? null, 'fall' => $n['fall'] ?? null, 'symbol' => $n['symbol'] ?? $symbol];
            }

            return self::kpiOf($res, \App\Domain\Strategy\Support\TestRunTrades::rows($run));
        };
        $day = fn ($ms, $end = false) => \App\Domain\Strategy\Support\BacktestNumbers::testDay($ms, $end);
        $row = fn (string $name, ?array $n, string $state, ?array $a = null, ?array $r = null) => ['name' => $name, 'market' => $a['market'] ?? null, 'asset' => $a['id'] ?? null,
            'state' => $state, 'trades' => $n['trades'] ?? 0, 'win_pct' => $n['win_pct'] ?? null, 'net' => $n['net'] ?? null, 'fall' => $n['fall'] ?? null,
            'symbol' => $n['symbol'] ?? $symbol, 'from' => $day($r['from_ms'] ?? null), 'to' => $day($r['to_ms'] ?? null, true)];  // the period really tested
        $mine = $crypto ? ['trades' => $own['trades'] ?? 0, 'win_pct' => $own['win_pct'] ?? null, 'net' => $own['net'] ?? null, 'fall' => $own['fall'] ?? null, 'symbol' => $own['symbol'] ?? $symbol]
            : ($kpi === null ? null : ['trades' => $kpi['trades'], 'win_pct' => $kpi['won'], 'net' => $kpi['money'], 'fall' => $kpi['dip'], 'symbol' => $kpi['unit'] === 'inr' ? '₹' : 'R']);
        $rows = [$row(($of['asset']['name'] ?? strtoupper((string) $this->ir['market'])).' · this rule', $mine, 'done', null, $res)];
        foreach ($of['pack']['assets'] ?? [] as $a) {
            if ($a['market'] !== null && $a['market'] === ($this->ir['market'] ?? null)) {
                continue;
            }
            if ($a['status'] !== 'built' || $a['market'] === null || ! isset(QueueTestRun::MARKETS[$a['market']])) {
                $rows[] = $row($a['name'], null, 'coming', $a);

                continue;
            }
            $run = \App\Domain\Strategy\Models\StrategyTestRun::where('strategy_version_id', $version->id)->where('market', $a['market'])
                ->where('kind', \App\Domain\Strategy\Models\StrategyTestRun::OFFICIAL)->latest('id')->first();
            $state = match (true) {
                $run === null || ! \App\Domain\Strategy\Support\RuleEngine::counts($run) => $run?->status === \App\Domain\Strategy\Enums\TestRunStatus::Failed ? 'failed' : 'none',
                $run->status === \App\Domain\Strategy\Enums\TestRunStatus::Done => 'done',
                default => 'busy',
            };
            $rows[] = [...$row($a['name'], $state === 'done' ? $numbersOf($run, $a['market']) : null, $state, $a, $state === 'done' ? \App\Domain\Strategy\Support\TestRunTrades::tested($run) : null),
                'list' => $state === 'done' ? \App\Domain\Strategy\Support\TestRunTrades::rows($run) : []];  // its trades, each opening its Story
        }
        $points = app(Vocabulary::class)->pricePoints($this->ir);

        return ['rows' => $rows, 'points' => $points, 'pack' => (string) ($of['pack']['id'] ?? ''),
            'copy' => match (true) {
                $points !== [] => 'points',
                ($this->ir['position']['size'] ?? '') !== '' => 'size',  // an MCX contract size is its own commodity's
                default => null,
            }];
    }

    /** The headline numbers of a finished test (₹ for option legs and MCX, R for chart rules), as Step 5 shows them. */
    private static function kpiOf(array $res, array $trades): array
    {
        if (isset($res['money'])) {
            $m = $res['money'];

            return ['trades' => (int) ($m['trades'] ?? 0), 'win_pct' => ($m['trades'] ?? 0) ? (int) round(100 * ($m['wins'] ?? 0) / $m['trades']) : null,
                'net' => (float) ($m['net_inr'] ?? 0), 'fall' => (float) ($m['worst_drawdown_inr'] ?? 0), 'symbol' => '₹'];
        }
        $eq = $peak = $dip = 0.0;
        foreach ($trades as $t) {
            $eq += (float) ($t['r'] ?? 0);
            $peak = max($peak, $eq);
            $dip = min($dip, $eq - $peak);
        }

        return ['trades' => (int) ($res['trades'] ?? count($trades)), 'win_pct' => isset($res['win_pct']) ? (int) round((float) $res['win_pct']) : null,
            'net' => (float) ($res['net_r'] ?? 0), 'fall' => round($dip, 2), 'symbol' => 'R'];
    }

    /** One tap on a "same rule on…" row: the official test of this saved version on that instrument, one at a time. */
    public function testOn(string $market, QueueTestRun $queue): void
    {
        $this->resetErrorBag('same');
        $rv = $this->review();
        $asset = collect(MarketPacks::ofMarket($this->ir['market'] ?? null)['pack']['assets'] ?? [])
            ->first(fn ($a) => $a['market'] === $market && $a['status'] === 'built');
        if (! ($rv['done'] ?? false) || $rv['version'] === null || $asset === null || $market === ($this->ir['market'] ?? null)) {
            return;
        }
        if (($rv['same']['copy'] ?? null) !== null) {
            $this->addError('same', $rv['same']['copy'] === 'points'
                ? 'This rule has settings in price points, which mean a different size on '.$asset['name'].'. Make a copy for it and set them again.'
                : 'This rule trades a contract size of its own instrument. Make a copy for '.$asset['name'].' and pick its size.');

            return;
        }
        try {
            $queue($rv['version'], $market, 'all', auth()->user(), withSecond: false);
        } catch (\InvalidArgumentException $e) {
            $this->addError('same', $e->getMessage());
        }
    }

    /**
     * A rule that can't move as it is goes as a copy (owner 23 Dec 2026): the same steps on that instrument, named after it
     * ("Gold EMA cross · Silver (XAG)"), opened where the setting is set again: the first price-point setting, or the
     * trade step for the instrument's contract size (its main contract picked to start).
     */
    public function copyFor(string $assetId): void
    {
        $of = MarketPacks::ofMarket($this->ir['market'] ?? null);
        $asset = $of ? MarketPacks::asset($of['pack']['id'], $assetId) : null;
        if ($asset === null || $asset['status'] !== 'built' || $asset['market'] === null || $asset['market'] === ($this->ir['market'] ?? null)) {
            return;
        }
        $points = app(Vocabulary::class)->pricePoints($this->ir);
        $base = trim((string) preg_replace('/ · [^·]+$/u', '', (string) ($this->ir['name'] ?? '')));
        $this->restorePicks();
        $this->pickAsset = $asset['id'];
        $this->pickTrade = in_array($this->pickTrade, $asset['trades'], true) ? $this->pickTrade : $asset['trades'][0];
        $this->pickSize = '';
        $this->fitSize();
        foreach ($this->ir['setup'] ?? [] as $i => $st) {  // round numbers: the other market's own step of the same rank
            foreach ((array) ($st['params']['items'] ?? []) as $n => $it) {
                $this->ir['setup'][$i]['params']['items'][$n] = MarkCatalog::onMarket((string) $it, $this->ir['market'] ?? null, $asset['market']);
            }
        }
        $this->ir['market'] = $asset['market'];
        $this->ir['name'] = $base.' · '.$asset['name'];
        if (isset($this->ir['position']['size'])) {
            $this->ir['position']['size'] = $this->pickSize;
        }
        $this->pickName = $this->ir['name'];
        $this->draftId = null;
        $this->normalize();
        if ($points === [] && isset($this->ir['position'])) {
            $this->goStep('market');  // Step 1 with that instrument picked: its contract size, then Start building keeps the steps

            return;
        }
        $at = $points[0]['path'] ?? 'stop.params.points';
        $this->goStep(str_starts_with($at, 'ways') ? 'way' : (str_starts_with($at, 'setup') ? 'start' : 'exit'), 'p-ir-'.str_replace(['.', '_'], '-', $at));
    }

    /**
     * Every red point of the rule with the step that owns it (Step 5: tap it to go there): the validator's errors in the
     * doctor's plain words.
     *
     * @return list<array{step: string, text: string}>
     */
    private function missing(array $errors): array
    {
        $checks = app(IrDoctor::class)->diagnose($this->ir, $errors);
        $legs = self::tradeOf($this->ir) !== null;
        $crypto = self::isCrypto($this->ir);
        $out = [];
        foreach ($errors as $k => $e) {
            $at = explode(': ', $e, 2)[0];
            $step = match (true) {
                $crypto && str_starts_with($at, 'money') => 'size',
                $crypto && preg_match('/^ways\[(\d+)\]/', $at, $wm) && ($this->ir['ways'][(int) $wm[1]]['side'] ?? null) === 'any' => 'start',  // the Only-if box
                $crypto && (bool) preg_match('/^(side|direction_from|ways)\b/', $at) => 'way',
                (bool) preg_match('/^(position|ir_version)/', $at) => $legs ? 'trade' : 'start',
                (bool) preg_match('/^(name|key)\b/', $at) => 'name',
                (bool) preg_match('/^(stop|target|exit|manage)\b/', $at) => 'exit',
                default => 'start',
            };
            $out[] = ['step' => $step, 'text' => $at === 'setup' ? 'No start yet: pick when the trade starts.' : ($checks[$k]['text'] ?? $e),
                'focus' => in_array($checks[$k]['field'] ?? null, ['st-time', 'ex-time'], true) ? $checks[$k]['field'] : 'p-ir-'.str_replace(['.', '_', '[', ']'], ['-', '-', '-', ''], $at)];  // the setting's own pill on that step
        }
        if (trim((string) ($this->ir['name'] ?? '')) === '') {
            $out[] = ['step' => 'name', 'text' => 'Give it a name.'];
        }
        foreach (app(\App\Domain\StrategyCompiler\Blocks\IrClashes::class)->of($this->ir) as $ck => $c) {  // every market (owner 24 Dec 2026)
            $out[] = ['step' => ! $crypto || ($this->ir['ways'][$c['way']]['side'] ?? 'any') === 'any' ? 'start' : 'way', 'text' => $c['text'], 'focus' => 'p-ir-clash-'.$ck];
        }

        return $out;
    }

    /**
     * The one-tap fix of a box whose lines can't both be true (IrClashes, owner 23 Dec 2026): "Buy above 52, Sell below
     * 32" in two boxes. The page shows the new sentence on the button before it is tapped. Every market (owner 24 Dec 2026).
     */
    public function fixClash(int $k): void
    {
        $fix = app(\App\Domain\StrategyCompiler\Blocks\IrClashes::class)->of($this->ir)[$k]['fix'] ?? null;
        if (is_array($fix)) {
            $this->ir = $fix;
            $this->normalize();
        }
    }

    /** When to exit → the whole rule page (check, chart, save and test). */
    public function toCheck(): void
    {
        $this->normalize();
        $this->stage = 'build';
    }

    /** 15 minutes before the market's day session ends, in the rule's clock (config/sessions.json, SC-1 R17). */
    private function closeTime(int $before = 15): ?string
    {
        $w = SessionCatalog::namedWindows($this->ir['market'] ?? null)[0] ?? null;
        $tz = (string) ($this->ir['tz'] ?? 'UTC');
        for ($k = 1; $w !== null && $k <= 7; $k++) {
            $day = (new \DateTimeImmutable('now', new \DateTimeZone($tz)))->modify("-{$k} day");
            if ((int) $day->format('N') <= 5 && ($r = SessionCatalog::resolve($w['id'], $day->format('Y-m-d'), $tz)) !== null) {
                return (new \DateTimeImmutable('@'.intdiv($r[1], 1000)))->setTimezone(new \DateTimeZone($tz))->modify("-{$before} minutes")->format('H:i');
            }
        }

        return null;
    }

    /** The money unit an options rule's exits use now. */
    public static function moneyOf(array $ir): string
    {
        foreach ((array) ($ir['position']['exits'] ?? []) as $x) {
            if (preg_match('/^(profit|loss)_(inr|pct_of_premium)$/', (string) ($x['kind'] ?? ''), $m)) {
                return $m[2] === 'inr' ? 'inr' : 'pct';
            }
        }
        if (($ir['target']['params']['kind'] ?? null) === 'points' && ! OptionCatalog::fixedLegs($ir['position'] ?? null)) {
            return 'pts';
        }
        foreach ((array) ($ir['position']['exits'] ?? []) as $x) {
            if (str_ends_with((string) ($x['kind'] ?? ''), '_pct_of_premium')) {
                return 'pct';
            }
        }

        return 'inr';
    }

    /** The index of a position exit of this kind (any unit when $kind ends in '_'), or null. */
    private function exitAt(string $kind): ?int
    {
        foreach ((array) ($this->ir['position']['exits'] ?? []) as $j => $x) {
            $k = (string) ($x['kind'] ?? '');
            if (str_ends_with($kind, '_') ? preg_match('/^'.$kind.'(inr|pct_of_premium)$/', $k) : $k === $kind) {
                return $j;
            }
        }

        return null;
    }

    private function dropExit(string $kind): void
    {
        if (($j = $this->exitAt($kind)) !== null) {
            array_splice($this->ir['position']['exits'], $j, 1);
        }
    }

    /** "Count money on": profit and loss move to the new unit with its usual numbers; lock and half follow (₹ for points). */
    public function setMoney(string $unit): void
    {
        if (! in_array($unit, ['inr', 'pct', 'pts'], true) || self::tradeOf($this->ir) === null || $unit === $this->money) {
            return;
        }
        $fixed = OptionCatalog::fixedLegs($this->ir['position'] ?? null);
        $was = $this->money;
        $profit = $was === 'pts' ? ($this->ir['target']['params']['kind'] ?? null) === 'points' && ! $fixed : $this->exitAt('profit_') !== null;
        $loss = $was === 'pts' ? ($this->ir['stop']['params']['at'] ?? null) === 'points' && ! $fixed : $this->exitAt('loss_') !== null;
        $slot = ['profit_' => $this->exitAt('profit_'), 'loss_' => $this->exitAt('loss_')];  // keep each row in its place
        $put = function (string $prefix, ?array $x) use (&$slot) {
            if ($slot[$prefix] !== null) {
                if ($x === null) {
                    array_splice($this->ir['position']['exits'], $slot[$prefix], 1);
                    $slot = ['profit_' => $this->exitAt('profit_'), 'loss_' => $this->exitAt('loss_')];
                } else {
                    $this->ir['position']['exits'][$slot[$prefix]] = $x;
                }
            } elseif ($x !== null) {
                $this->ir['position']['exits'][] = $x;
            }
        };
        if ($unit === 'pts') {
            $put('profit_', null);
            $put('loss_', null);
        }
        if ($was === 'pts' && ! $fixed) {
            $this->ir['target']['params'] = ['kind' => 'none'];
            $this->ir['stop']['params'] = ['at' => 'none', 'offset_pts' => 0];
        }
        $this->money = $unit;
        if ($unit === 'pts') {
            if (! $fixed) {
                if ($profit) {
                    $this->ir['target']['params'] = ['kind' => 'points', 'points' => 100];
                }
                if ($loss || ($this->ir['stop']['params']['at'] ?? null) === 'points') {
                    $this->ir['stop']['params'] = ['at' => 'points', 'points' => (float) ($this->ir['stop']['params']['points'] ?? 50) ?: 50, 'offset_pts' => 0];
                }
            }
        } else {
            $u = $unit === 'inr' ? 'inr' : 'pct_of_premium';
            $put('profit_', $profit ? ['kind' => 'profit_'.$u, 'value' => $unit === 'inr' ? 3000 : 50] : null);
            $put('loss_', $loss ? ['kind' => 'loss_'.$u, 'value' => $unit === 'inr' ? 2000 : 25] : null);
        }
        $u2 = $unit === 'pct' ? 'pct_of_premium' : 'inr';
        foreach (['lock_' => [1500, 500, 40, 10], 'half_' => [1500, null, 30, null]] as $k => [$iv, $ik, $pv, $pk]) {
            if (($j = $this->exitAt($k)) !== null && $this->ir['position']['exits'][$j]['kind'] !== $k.$u2) {
                $this->ir['position']['exits'][$j] = array_filter(['kind' => $k.$u2, 'value' => $u2 === 'inr' ? $iv : $pv,
                    'keep' => $u2 === 'inr' ? $ik : $pk], fn ($v) => $v !== null);
            }
        }
        $this->normalize();
    }

    /** One switch of the When-to-exit screen: on with its usual number, or off. */
    public function toggleExit(string $row): void
    {
        $options = self::tradeOf($this->ir) !== null;
        $fixed = OptionCatalog::fixedLegs($this->ir['position'] ?? null);
        $u = $this->money === 'pct' ? 'pct_of_premium' : 'inr';
        $pct = $this->money === 'pct';
        $flipExit = function (string $block, array $params) {
            $k = array_search($block, array_column($this->ir['exit'] ?? [], 'block'), true);
            if ($k !== false) {
                array_splice($this->ir['exit'], $k, 1);
            } elseif (count($this->ir['exit'] ?? []) < 3) {
                $this->ir['exit'][] = ['block' => $block, 'params' => $params];
            }
        };
        $flipPos = function (string $prefix, array $x) {
            if ($this->exitAt($prefix) !== null) {
                $this->dropExit($prefix);
            } elseif (count($this->ir['position']['exits'] ?? []) < OptionCatalog::MAX_EXITS) {
                $this->ir['position']['exits'][] = $x;
            }
        };
        $stopPts = ($this->ir['stop']['params']['at'] ?? null) === 'points';
        match (true) {
            $row === 'time' => $flipExit('time_exit', ['at' => $this->closeTime() ?? '15:15']),
            $row === 'held' => $flipExit('time_in_trade', ['minutes' => 60]),
            $row === 'flip' && ! in_array('signal_flip', array_column($this->ir['exit'] ?? [], 'block'), true)
                && array_diff(['long', 'short'], array_column($this->ir['ways'] ?? [], 'side')) !== [] => null,  // nothing to flip to
            $row === 'flip' => $flipExit('signal_flip', []),
            $row === 'candle' => $flipExit('candle_exit', ['tf' => $this->ir['tf'] ?? '15m', 'line' => 'ema', 'period' => 20]),  // mtf-exit-1
            ! $options && $row === 'target' => $this->ir['target']['params'] = ($this->ir['target']['params']['kind'] ?? 'none') === 'none'
                ? ['kind' => 'r', 'r' => 2] : ['kind' => 'none'],
            ! $options && in_array($row, ['breakeven', 'half_off', 'trail_atr', 'trail_swing'], true) => $this->toggleManage($row),
            ! $options => null,
            $row === 'profit' && $this->money === 'pts' => $this->ir['target']['params'] = ($this->ir['target']['params']['kind'] ?? null) === 'points'
                ? ['kind' => 'none'] : ['kind' => 'points', 'points' => 100],
            in_array($row, ['loss', 'against'], true) && ($this->money === 'pts' || $row === 'against') => $this->ir['stop']['params'] = $stopPts
                ? ['at' => 'none', 'offset_pts' => 0] : ['at' => 'points', 'points' => $fixed ? 100 : 50, 'offset_pts' => 0],
            $row === 'profit' => $flipPos('profit_', ['kind' => 'profit_'.$u, 'value' => $pct ? 50 : 3000]),
            $row === 'loss' => $flipPos('loss_', ['kind' => 'loss_'.$u, 'value' => $pct ? 25 : 2000]),
            $row === 'lock' => $flipPos('lock_', ['kind' => 'lock_'.$u, 'value' => $pct ? 40 : 1500, 'keep' => $pct ? 10 : 500]),
            $row === 'half' && $this->exitAt('half_') === null && array_filter($this->ir['position']['legs'] ?? [], fn ($lg) => ($lg['lots'] ?? 1) < 2) !== [] => null,
            $row === 'half' => $flipPos('half_', ['kind' => 'half_'.$u, 'value' => $pct ? 30 : 1500]),
            $row === 'expiry' => $flipPos('before_expiry_days', ['kind' => 'before_expiry_days', 'value' => 1]),
            default => null,
        };
        if ($fixed && $row === 'against') {
            $this->ir['target']['params'] = ($this->ir['stop']['params']['at'] ?? null) === 'points'
                ? ['kind' => 'points', 'points' => $this->ir['stop']['params']['points']] : ['kind' => 'none'];
        }
        $this->normalize();
    }

    private function toggleManage(string $kind): void
    {
        $k = array_search($kind, array_map(fn ($b) => $b['params']['kind'] ?? null, $this->ir['manage'] ?? []), true);
        if ($k !== false) {
            array_splice($this->ir['manage'], $k, 1);
        } elseif (count($this->ir['manage'] ?? []) < 4) {
            $this->ir['manage'][] = ['block' => 'manage', 'params' => ['kind' => $kind] + match ($kind) {
                'breakeven', 'half_off' => ['at_r' => 1],
                'trail_atr' => ['atr_mult' => 2, 'tf' => $this->ir['tf'] ?? '15m'],  // mtf-exit-1: its own candles, the rule's to start
                default => ['tf' => $this->ir['tf'] ?? '15m'],
            }];
        }
    }

    /** Library starts with their own sentence (owner 24 Dec 2026: MACD cross, Supertrend flip, close outside a band). */
    public const LIBRARY_STARTS = ['macd_cross', 'supertrend_flip', 'bands_break'];

    public const INDICATOR_STARTS = ['ema', 'rsi', 'ema_cross', 'macd_cross', 'supertrend_flip', 'bands_break'];

    /** Price action starts (owner 24 Dec 2026): the Mark Library's trend lines, levels, market structure, candle shapes and zones. */
    public const PRICE_STARTS = ['trend_line', 'level', 'structure', 'candle_shape', 'zone'];

    /** Stops at a price the market made, so they can sit very close to the entry: they get a smallest distance (min_atr). */
    public const PRICE_STOPS = ['line', 'swing'];

    /**
     * The Start of mockup 120: 'time' (at a clock time), 'indicator' (an EMA or RSI cross), 'price' (price action), else 'custom' (steps made on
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
            self::sessionOf($ir) !== null => 'time',
            $s['block'] === 'at_time' && isset($s['window']['from']) && (int) ($s['params']['after_min'] ?? 0) === 0 => 'time',
            in_array($s['block'], self::PRICE_STARTS, true) => 'price',
            in_array($s['block'], ['ema_cross', ...self::LIBRARY_STARTS], true) => 'indicator',
            in_array($s['block'], ['ema', 'rsi'], true) && empty($s['params']['patterns']) && empty($s['params']['min_away_atr']) && empty($s['params']['cross_bars']) => 'indicator',
            default => 'custom',
        };
    }

    /**
     * The "At a time" start by session name (owner 25 Dec 2026, "start a trade at Tokyo after IB"): {session, when}, or null.
     *
     * @return array{session: array<string, mixed>, when: string}|null
     */
    public static function sessionOf(array $ir): ?array
    {
        return count($ir['setup'] ?? []) === 1 ? SessionCatalog::sessionStart($ir['setup'][0]) : null;
    }

    /**
     * Candles a session's first hour (or the whole session, 'range') can be broken on: up to an hour (a session is too short for bigger ones), and only those with a
     * new candle where the first hour ends (New York's 10:30 falls inside a 1-hour candle; India's candles are counted from the open).
     *
     * @return list<string>
     */
    public static function sessionTfs(array $session, string $when = 'break'): array
    {
        $minute = $session['tz'] === 'Asia/Kolkata' ? $session['minutes'] : (int) substr($session[$when === 'range' ? 'close' : 'ib_end'], 3);

        return array_keys(array_filter(['1m' => 1, '3m' => 3, '5m' => 5, '15m' => 15, '30m' => 30, '1h' => 60], fn ($m) => $minute % $m === 0));
    }

    /**
     * Start by session: at its open, when its first hour (IB) or the whole session is over, or when price closes past that hour's
     * or the ended session's high or low (SessionCatalog::sessionWhens). The engine's own pieces: a moment of the session or its
     * end, or the Level start on the library's level inside the session or after it.
     */
    public function startSession(string $id = '', string $when = 'after'): void
    {
        $all = SessionCatalog::sessionStarts($this->ir['market'] ?? null);
        $s = collect($all)->firstWhere('id', $id) ?? collect($all)->whereNotNull('ib')->first();
        if ($s === null || ! in_array($when, ['open', 'after', 'break', 'over', 'range'], true)) {
            return;
        }
        $can = SessionCatalog::sessionWhens($s);  // another session may not have this start: the nearest one it has
        $when = collect([$when, ['range' => 'break', 'break' => 'range'][$when] ?? 'after', 'after', 'open'])->first(fn ($x) => in_array($x, $can, true));
        $ended = in_array($when, ['over', 'range'], true);
        $window = ['session' => $s['id']] + ($ended ? ['part' => 'after'] : []);
        $breaks = ['break', 'range'];
        $was = self::sessionOf($this->ir);
        if (in_array($when, $breaks, true)) {
            $tf = $was !== null && in_array($was['when'], $breaks, true) ? $this->ir['setup'][0]['params']['tf'] : $this->ir['tf'] ?? '15m';
            $this->startKind('level');
            $this->ir['setup'][0]['params'] = ['what' => 'break', 'items' => ['session:'.($ended ? $s['id'] : $s['ib'])], 'confirm' => 'first',
                'tf' => in_array($tf, self::sessionTfs($s, $when), true) ? $tf : '15m'] + $this->ir['setup'][0]['params'];
            $this->ir['setup'][0]['window'] = $window;
            if (! self::isCrypto($this->ir) && ! in_array($was['when'] ?? null, $breaks, true) && ($this->ir['ways'] ?? []) === []) {
                $this->ir['side'] = 'both';  // buy or sell was picked for a moment without a direction; the break has its own
            }
        } else {
            $this->startKind('time');
            $this->ir['setup'][0]['window'] = $window;
            $this->ir['setup'][0]['params']['after_min'] = $when === 'after' ? $s['minutes'] : 0;
        }
        if (array_diff($this->ir['days'] ?? [], ['mon', 'tue', 'wed', 'thu', 'fri']) !== []) {  // no session opens on a weekend
            $this->setDays('weekdays');
        }
        $this->normalize();
    }

    /**
     * The default "At a time" start: 5 minutes after the market's open, from THE session catalog (SC-1 R17): NSE 09:15 →
     * 09:20, MCX 09:00 → 09:05; 08:00 where the pack has no venue hours.
     */
    public static function firstClock(?string $market): string
    {
        $venue = MarketPacks::ofMarket($market)['pack']['session_venue'] ?? null;
        $open = $venue ? (SessionCatalog::marketHours($venue)['open'] ?? null) : null;
        if ($open === null) {
            return '08:00';
        }
        $m = self::seconds($open) + 5;  // "HH:MM" → minutes

        return sprintf('%02d:%02d', intdiv((int) $m, 60), (int) $m % 60);
    }

    /** One tap on a Start tile: the start becomes that one simple step (the earlier steps are replaced). */
    public function startKind(string $kind): void
    {
        $vocabulary = app(Vocabulary::class);
        $tf = $this->ir['tf'] ?? '15m';
        $nse = ($this->ir['tz'] ?? '') === 'Asia/Kolkata';
        if ($kind === 'time') {
            $this->ir['setup'] = [['id' => 't', 'block' => 'at_time', 'window' => ['from' => $nse ? self::firstClock($this->ir['market'] ?? null) : '08:00', 'to' => '23:59'],
                'params' => ['after_min' => 0, 'tf' => $tf]]];
            $this->ir['direction_from'] = null;
            $this->ir['entry'] = ['block' => 'order', 'params' => ['type' => 'close']];  // a clock start has no signal candle to break
        } elseif (in_array($kind, ['indicator', 'price', ...self::INDICATOR_STARTS, ...self::PRICE_STARTS], true)) {
            $block = ['indicator' => 'ema', 'price' => self::PRICE_STARTS[0]][$kind] ?? $kind;
            $params = $this->defaults($vocabulary->block($block));
            $params['tf'] = in_array($block, self::LIBRARY_STARTS, true) ? ($params['tf'] ?? $tf) : $tf;
            if (in_array($block, ['ema', 'rsi'], true)) {
                $params += ['period' => 20];
            }
            $params['condition'] = 'cross_with_direction';
            $day = SessionCatalog::namedWindows($this->ir['market'] ?? null)[0]['id'] ?? null;
            $this->ir['setup'] = [['id' => 's', 'block' => $block, 'window' => $nse && $day ? ['session' => $day] : ['from' => '00:00', 'to' => '23:59'], 'params' => $params]];
            $this->ir['direction_from'] = 's';
        } else {
            return;
        }
        $this->normalize();
    }

    /**
     * A price action start only inside one session of the catalog (owner 31 Dec 2026: "trade will start when asian session
     * start"), in that session's own city clock; '' = the whole day again.
     */
    public function startWindow(string $session): void
    {
        if (! isset($this->ir['setup'][0])) {
            return;
        }
        $ok = collect(SessionCatalog::namedWindows($this->ir['market'] ?? null))->firstWhere('id', $session);
        $this->ir['setup'][0]['window'] = $ok ? ['session' => $session] : ['from' => '00:00', 'to' => '23:59'];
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
        $on = ['max_losses' => 2, 'max_wins' => 1, 'max_loss_r' => 3, 'wait_after_stop_min' => 15, 'skip_expiry' => OptionCatalog::expiryDays($this->ir['market'] ?? null)[0]];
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
    public static function sentence(array $def, bool $plain = false): array
    {
        $tpl = preg_replace('/\{\w+\?[^{}]*(?:\{\w+\}[^{}]*)*\}/', '', (string) (($plain ? $def['plain_words'] ?? null : null) ?? $def['short'] ?? $def['words']));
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
        if ($kinds !== [] && array_diff($kinds, OptionCatalog::FUTURES) === []) {
            return 'futures';  // MCX futures: futures legs only (future_signal)
        }

        return in_array('FUT', $kinds, true) && count(array_diff($kinds, ['FUT'])) > 0 ? 'hybrid' : 'options';
    }

    /** What the rule trades, for the step headers: "Crude oil futures", "NIFTY options", "NIFTY future + options". */
    public static function tradeWords(array $ir): string
    {
        return ['futures' => 'futures', 'hybrid' => 'future + options'][self::tradeOf($ir)] ?? 'options';
    }

    /** Back to the market screen, on the rule's own pack and asset. */
    public function changeMarket(): void
    {
        $this->restorePicks();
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
        if ($value === 'blank') {
            $this->stage = 'market';
        } else {
            $this->openSaved($this->draftId ? LabRuleDraft::find($this->draftId) : null);
        }
    }

    /** A start at a time has no candles of its own: it always takes the rule's (its ATR stop is measured on them). */
    private function clockCandles(): void
    {
        if (self::startOf($this->ir) === 'time' && $this->ir['setup'][0]['block'] === 'at_time') {
            $this->ir['setup'][0]['params']['tf'] = $this->ir['tf'];
        }
    }

    public function updated(string $property): void
    {
        if ($property === 'ir.stop.params.at' && in_array($this->ir['stop']['params']['at'] ?? null, self::PRICE_STOPS, true)) {
            $this->ir['stop']['params'] += ['min_atr' => app(Vocabulary::class)->block('stop')['params']['min_atr']['suggest']];
        }
        if ($property === 'ir.tf') {
            $this->clockCandles();
        }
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
        $first = in_array(MarketPacks::ofMarket($this->ir['market'] ?? null)['pack']['id'] ?? null, ['nse', 'mcx'], true)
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
        if (preg_match('/^ir\.ways\.(\d+)\.all\.(\d+)\.params\.(\w+)$/', $path, $w) && isset($this->ir['ways'][(int) $w[1]]['all'][(int) $w[2]])) {
            $now = (array) ($this->ir['ways'][(int) $w[1]]['all'][(int) $w[2]]['params'][$w[3]] ?? []);  // a check's level list (room, range size)
            $this->ir['ways'][(int) $w[1]]['all'][(int) $w[2]]['params'][$w[3]] = in_array($value, $now, true) ? array_values(array_diff($now, [$value])) : [...$now, $value];
            $this->normalize();

            return;
        }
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

    /**
     * Crypto Start "Only if" (owner 23 Dec 2026, several EMAs): checks that must all hold at the start, whatever the way.
     * Stored as the rule's one 'any' box (ir_eval.way: it gates the start once the direction is known).
     */
    public function addOnlyIf(string $block, array $params = []): void
    {
        $vocabulary = app(Vocabulary::class);
        $w = self::onlyIfBox($this->ir);
        if ($w === null) {
            if (count($this->ir['ways'] ?? []) >= 6) {
                return;
            }
            $this->ir['ways'][] = ['side' => 'any', 'all' => []];
            $w = count($this->ir['ways']) - 1;
        }
        $this->addLine($w, $block, $params);
        if ($this->ir['ways'][$w]['all'] === []) {
            $this->removeWay($w);
        }
    }

    public function removeOnlyIf(int $i): void
    {
        $w = self::onlyIfBox($this->ir);
        if ($w !== null) {
            $this->removeLine($w, $i);
            if ($this->ir['ways'][$w]['all'] === []) {
                $this->removeWay($w);
            }
        }
    }

    /**
     * The numbers a check's picker lets people set while adding it (owner 23 Dec 2026: pick the EMA period in the picker,
     * not afterwards): every int / number setting with its default and limits, from the vocabulary.
     *
     * @return array<string, array{label: string, default: int|float|null, min: int|float|null, max: int|float|null}>
     */
    public static function pickNumbers(array $def): array
    {
        $out = [];
        foreach ($def['params'] as $k => $spec) {
            if (in_array($spec['type'] ?? null, ['int', 'number'], true)) {
                $out[$k] = ['label' => match ($k) { 'period' => str_contains((string) $def['label'], 'EMA') ? 'EMA period' : (str_contains((string) $def['label'], 'SMA') ? 'SMA period' : 'Period'), 'fast' => 'Fast EMA', 'slow' => 'Slow EMA', 'mult' => 'ATR ×', 'std' => 'Std dev', 'swing' => 'Swing size', default => ucfirst(str_replace('_', ' ', $k)) },
                    'default' => $spec['default'] ?? null, 'min' => $spec['min'] ?? null, 'max' => $spec['max'] ?? null];
            }
        }

        return $out;
    }

    /** The picked numbers that are settings of this check and inside its limits. */
    private static function pickedNumbers(array $def, array $params): array
    {
        $ok = [];
        foreach (self::pickNumbers($def) as $k => $n) {
            $v = $params[$k] ?? null;
            if (! is_numeric($v)) {
                continue;
            }
            $v = ($def['params'][$k]['type'] === 'int') ? (int) $v : (float) $v;
            if (($n['min'] === null || $v >= $n['min']) && ($n['max'] === null || $v <= $n['max'])) {
                $ok[$k] = $v;
            }
        }

        return $ok;
    }

    /** The index of the crypto Only-if box (the rule's 'any' box), if there is one. */
    public static function onlyIfBox(array $ir): ?int
    {
        foreach ($ir['ways'] ?? [] as $w => $way) {
            if (($way['side'] ?? null) === 'any') {
                return $w;
            }
        }

        return null;
    }

    /** "+ and also…": one more line in a box (every line of a box must be true). */
    public function addLine(int $w, string $block, array $params = []): void
    {
        $def = app(Vocabulary::class)->block($block);
        if ($def === null || $def['role'] !== 'only_if' || ! isset($this->ir['ways'][$w]) || count($this->ir['ways'][$w]['all']) >= 6) {
            return;
        }
        $this->ir['ways'][$w]['all'][] = ['block' => $block, 'params' => array_replace($this->defaults($def), self::pickedNumbers($def, $params))];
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
            'exits' => $this->ir['position']['exits'] ?? []] + array_filter(['size' => $this->ir['position']['size'] ?? null]);  // a template keeps the chosen contract size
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
            $trigger = $renderer->trigger($this->ir, self::isCrypto($this->ir));
            $ending = in_array($this->stage, ['exit', 'review'], true) ? $renderer->ending($this->ir) : null;
        } catch (Throwable) {
            $lines = [];
            $trigger = $ending = null;
        }
        $blocks = $vocabulary->all()['blocks'];

        return view('livewire.admin.strategy-builder', [
            'blocks' => $blocks,
            'setupBlocks' => array_filter($blocks, fn ($b) => $b['role'] === 'setup'),
            'vocabularyAll' => $vocabulary->all(),
            'plainStart' => (self::isCrypto($this->ir) || self::startOf($this->ir) === 'price' || self::sessionOf($this->ir) !== null) && isset($this->ir['setup'][0]) ? $renderer->plainStart($this->ir['setup'][0]) : null,
            'trigger' => $trigger,
            'ending' => $ending,
            'lx' => $this->stage === 'exit' && self::tradeOf($this->ir) !== null ? $this->legRulesView() : null,
            'review' => $this->stage === 'review' ? $this->review() : null,
            'redPoints' => $this->stage === 'review' ? $this->missing($errors) : [],
            'clashes' => app(\App\Domain\StrategyCompiler\Blocks\IrClashes::class)->of($this->ir),
            'fullJson' => $this->stage === 'exit' ? json_encode($this->ir, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '',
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
            'startNotes' => app(IrRenderer::class)->startNotes($this->ir),
            'lines' => $lines,
            'pic' => $this->picture(),
            'draft' => $draft = ($this->draftId ? LabRuleDraft::find($this->draftId) : null),
            'origins' => $this->origins($draft),
            'drafts' => LabRuleDraft::query()->whereNotNull('ir')->whereNull('archived_at')->latest('id')->limit(20)->get(['id', 'summary', 'status', 'ir']),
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
        if (in_array($p['expiry'] ?? null, ['week', 'month'], true)) {
            $p['expiry'] = OptionCatalog::expiryDays($this->ir['market'] ?? null)[0];  // MCX: monthly only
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
        $expiryDays = OptionCatalog::expiryDays($ir['market'] ?? null);
        $day = [];
        foreach (['max_losses', 'max_wins', 'max_consecutive_losses', 'wait_after_stop_min'] as $k) {
            $v = $ir['day_limits'][$k] ?? null;
            if ($v !== null && $v !== '') {
                $day[$k] = is_numeric($v) ? (int) $v : $v;
            }
        }
        if (($ir['day_limits']['same_side'] ?? false) === true) {
            $day['same_side'] = true;
        }
        $v = $ir['day_limits']['max_loss_r'] ?? null;
        if ($v !== null && $v !== '') {
            $day['max_loss_r'] = is_numeric($v) ? ((float) $v == (int) $v ? (int) $v : (float) $v) : $v;
        }
        $after = array_filter((array) ($ir['day_limits']['after_losses'] ?? []), fn ($v) => $v !== null && $v !== '');
        if ($after !== []) {
            $day['after_losses'] = array_map(fn ($v) => is_numeric($v) ? (int) $v : $v, $after);
        }
        if (in_array($ir['day_limits']['skip_expiry'] ?? null, ['week', 'month'], true)) {
            $day['skip_expiry'] = in_array($ir['day_limits']['skip_expiry'], $expiryDays, true) ? $ir['day_limits']['skip_expiry'] : $expiryDays[0];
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
                if ($b['block'] === 'expiry_day' && ! in_array($ir['ways'][$w]['all'][$k]['params']['expiry'] ?? null, $expiryDays, true)) {
                    $ir['ways'][$w]['all'][$k]['params']['expiry'] = $expiryDays[0];
                }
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
        if ((! isset($ir['position']) || self::tradeOf($ir) === 'futures') && ($ir['stop']['params']['at'] ?? null) === 'signal_candle' && ! self::makes($ir, 'candle')) {
            $ir['stop']['params'] = self::atrStop();  // an At-a-time start has no signal candle: the stop sits an ATR away instead
        }
        if (($ir['stop']['params']['at'] ?? null) === 'line' && ! self::makes($ir, 'line')) {
            $ir['stop']['params'] = self::atrStop();  // the price action start was changed for another one
        }
        if (! in_array($ir['stop']['params']['at'] ?? null, self::PRICE_STOPS, true)) {
            unset($ir['stop']['params']['min_atr']);
        }
        if (is_array($ir['money'] ?? null)) {  // typed numbers arrive as text
            $num = fn ($v) => is_numeric($v) ? (floor((float) $v) == (float) $v ? (int) $v : round((float) $v, 2)) : $v;
            $ir['money']['size']['value'] = $num($ir['money']['size']['value'] ?? null);
            $ir['money']['test_wallet'] = $num($ir['money']['test_wallet'] ?? null);
            $ir['money']['leverage'] = $num($ir['money']['leverage'] ?? null);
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
        if (($und['sizes'] ?? []) === []) {
            unset($ir['position']['size']);
        } else {
            $ir['position']['size'] = OptionCatalog::size($und, $ir['position']['size'] ?? null)['id'];
        }
        foreach ($ir['position']['legs'] as &$lg) {
            $lg['lots'] = is_numeric($lg['lots'] ?? null) ? (int) $lg['lots'] : ($lg['lots'] ?? 1);
            $lg['expiry'] = OptionCatalog::fitExpiry($und, (array) ($lg['expiry'] ?? []));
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
            if (in_array($lg['kind'] ?? null, OptionCatalog::FUTURES, true)) {
                unset($lg['strike']);
            } elseif (! isset($lg['strike'])) {
                $lg['strike'] = ['rule' => 'atm', 'n' => 0];
            }
        }
        unset($lg);
        foreach ($ir['position']['exits'] ?? [] as $j => $x) {
            $ir['position']['exits'][$j]['value'] = $num($x['value'] ?? 0);
            if (array_key_exists('keep', $x)) {
                $ir['position']['exits'][$j]['keep'] = $num($x['keep'] === '' || $x['keep'] === null ? 0 : $x['keep']);
            }
        }
        if (isset($ir['position']['exits']) && $ir['position']['exits'] === []) {
            unset($ir['position']['exits']);
        }
        if (isset($ir['position']['leg_stop'])) {
            $ls = (array) $ir['position']['leg_stop'];
            $ir['position']['leg_stop'] = ['pct' => $num($ls['pct'] ?? 30)] + (($ls['others_to_cost'] ?? false) ? ['others_to_cost' => true] : []);
        }
        $this->normalizeLegRules();
        if (OptionCatalog::fixedLegs($ir['position']) && ($ir['stop']['params']['at'] ?? null) === 'points' && ($ir['target']['params']['kind'] ?? null) === 'points') {
            $ir['target']['params']['points'] = $ir['stop']['params']['points'] ?? null;  // either way: one number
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
