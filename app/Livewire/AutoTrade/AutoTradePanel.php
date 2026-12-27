<?php

namespace App\Livewire\AutoTrade;

use App\Domain\AutoTrade\Models\AutoTradeChange;
use App\Domain\AutoTrade\Services\AutoTradeChangeService;
use App\Domain\AutoTrade\Services\AutoTradeSettings;
use App\Domain\AutoTrade\Support\AutoTradeCellSummary;
use App\Domain\AutoTrade\Support\AutoTradeChangeRefused;
use App\Domain\AutoTrade\Support\AutoTradeChangeText;
use App\Domain\AutoTrade\Support\AutoTradeStatus;
use App\Domain\AutoTrade\Support\BuilderRuleCatalog;
use App\Domain\AutoTrade\Support\RuleCatalog;
use App\Domain\AutoTrade\Support\SentinelAutoState;
use App\Domain\AutoTrade\Support\SentinelStrategyCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * /admin/auto-trade (doc 98): the one place to manage auto trading. Modes per strategy × market × wallet, the Default
 * rules, each strategy's own rules (any rule can follow Default or be its own), your limits, the change wait, and the
 * history of every change. Every save asks the password again; riskier changes wait (AutoTradeChangeService).
 */
class AutoTradePanel extends Component
{
    public const TABS = ['overview' => 'Overview', 'strategies' => 'Strategies', 'default' => 'Default rules',
        'limits' => 'Limits & changes', 'history' => 'History'];

    #[Url(except: 'overview')]
    public string $tab = 'overview';

    #[Url(as: 's', except: '')]
    public string $strategy = '';

    /** The open cell (strategy|market|wallet) on the 'cell' page. */
    #[Url(as: 'c', except: '')]
    public string $cell = '';

    /** The values being edited for the open form (Default, a strategy, or the account). */
    public array $form = [];

    /** A strategy's rules: key => true when the rule follows Default. */
    public array $useDefault = [];

    /** strategy => market => wallet => mode */
    public array $modes = [];

    public ?string $confirming = null;

    public string $password = '';

    public function mount(): void
    {
        $this->tab = array_key_exists($this->tab, self::TABS) || in_array($this->tab, ['strategy', 'cell'], true) ? $this->tab : 'overview';
        $this->load();
    }

    public function show(string $tab, string $strategy = ''): void
    {
        if ($tab === 'strategy' && $this->tab === 'strategy' && $this->strategy === $strategy) {
            $tab = 'strategies';  // the same strategy's Rules again = close it
        }
        $this->tab = $tab;
        $this->strategy = $strategy;
        $this->confirming = null;
        $this->resetErrorBag();
        $this->load();
    }

    public function askSave(string $what): void
    {
        $this->resetErrorBag();
        $this->confirming = $what;
        $this->password = '';
    }

    public function cancelSave(): void
    {
        $this->confirming = null;
        $this->password = '';
        $this->load();
    }

    public function save(AutoTradeChangeService $changes, AutoTradeSettings $settings): void
    {
        $user = auth()->user();
        $limiter = 'auto-trade-password:'.$user->id;
        if (RateLimiter::tooManyAttempts($limiter, 5)) {
            $this->addError('password', 'Too many wrong passwords. Try again in '.RateLimiter::availableIn($limiter).' s.');

            return;
        }
        if (! Hash::check($this->password, $user->password)) {
            RateLimiter::hit($limiter, 60);
            Log::info('auto-trade save refused: wrong password', ['user' => $user->id, 'form' => $this->confirming]);
            $this->addError('password', 'Wrong password. Nothing was saved.');

            return;
        }
        RateLimiter::clear($limiter);
        $this->password = '';

        $effective = $settings->effective($user->id);
        [$scope, $values, $toDefault] = $this->diff($this->confirming, $effective);
        if ($values === [] && $toDefault === []) {
            Log::info('auto-trade save: nothing changed', ['user' => $user->id, 'form' => $this->confirming]);
            $this->confirming = null;
            session()->flash('auto_trade_saved', 'Nothing changed.');

            return;
        }
        try {
            $result = $changes->request($user->id, $scope, $values, $toDefault);
        } catch (AutoTradeChangeRefused $e) {
            Log::info('auto-trade save refused', ['user' => $user->id, 'errors' => $e->errors]);
            foreach ($e->errors as $key => $why) {
                $this->addError($scope === RuleCatalog::SCOPE_MODE ? 'modes' : 'form.'.$key, $this->label($scope, $key).': '.$why);
            }
            $this->confirming = null;

            return;
        }
        Log::info('auto-trade save', ['user' => $user->id, 'scope' => $scope, 'keys' => array_keys($values + array_flip($toDefault)),
            'applied' => count($result['applied']), 'pending' => count($result['pending'])]);
        $this->confirming = null;
        $this->load();
        session()->flash('auto_trade_saved', $this->summary($result));
    }

    /** One strategy × market × wallet's own rules and size (owner 27 Nov 2026). */
    public function openCell(string $strategy, string $market, string $wallet): void
    {
        $key = RuleCatalog::modeKey($strategy, $market, $wallet);
        if ($this->tab === 'cell' && $this->cell === $key) {
            $this->show('strategies');  // tapped again = close it

            return;
        }
        $this->cell = $key;
        $this->show('cell');
    }

    /** The Automate switch of one strategy × market × wallet: Off ↔ One-click (saved with the Save button, as before). */
    public function toggleAutomate(string $strategy, string $market, string $wallet): void
    {
        $now = $this->modes[$strategy][$market][$wallet] ?? RuleCatalog::DEFAULT_MODE;
        $this->modes[$strategy][$market][$wallet] = $now === 'off' ? 'one_click' : 'off';
    }

    /**
     * An Inherit / Default box changed: a rule and its hard/soft level go together, and back to inherit shows the value
     * it will follow (owner 27 Nov 2026).
     */
    public function updatedUseDefault(mixed $value, string $key): void
    {
        $keys = array_filter([$key, RuleCatalog::rules()[$key]['level_key'] ?? null]);
        $inherit = (bool) $value;
        $e = app(AutoTradeSettings::class)->effective(auth()->id());
        [$cs] = array_pad(explode('|', $this->cell), 1, '');
        foreach ($keys as $k) {
            $this->useDefault[$k] = $inherit;
            if ($inherit) {
                $this->form[$k] = match ($this->tab) {
                    'cell' => isset(RuleCatalog::sizeRules()[$k]) ? RuleCatalog::sizeRules()[$k]['default'] : ($e['strategies'][$cs]['rules'][$k]['value'] ?? null),
                    default => $e['default'][$k] ?? null,
                };
            }
        }
    }

    /** One tap, no password (it can only stop): master OFF at once and every waiting change cancelled. */
    public function stopNow(AutoTradeChangeService $changes): void
    {
        $r = $changes->stopAll(auth()->id(), 'panel');
        $this->load();
        session()->flash('auto_trade_saved', 'STOPPED: master is OFF now'
            .($r['cancelled'] ? ' and '.$r['cancelled'].' waiting change'.($r['cancelled'] === 1 ? ' was' : 's were').' cancelled' : '')
            .'. Nothing can be sent. Starting again is a riskier change and waits.');
    }

    /**
     * One tap, no password (owner 30 Nov: "it is confusing"): master OFF → DRY. DRY sends nothing, so it is neutral and
     * works at once, like Stop it cannot cost money. LIVE still goes through Limits, the password and the change wait.
     */
    public function startDry(AutoTradeChangeService $changes): void
    {
        if (app(SentinelAutoState::class)->read()['stopped'] !== null) {
            session()->flash('auto_trade_saved', 'Not started: the kill switch is on. Clear it on the T40 first (python -m bots.tradegenome_sentinel.auto start).');

            return;
        }
        $r = $changes->request(auth()->id(), RuleCatalog::SCOPE_ACCOUNT, ['master' => 'dry'], channel: 'panel');
        Log::info('auto-trade start dry', ['user' => auth()->id(), 'applied' => count($r['applied']), 'pending' => count($r['pending'])]);
        $this->load();
        session()->flash('auto_trade_saved', 'DRY RUN started: Sentinel checks each signal of the strategies set to One-click and writes down the order it would send. Nothing is sent.');
    }

    public function cancelChange(AutoTradeChangeService $changes, int $id): void
    {
        $changes->cancel(auth()->id(), $id);
        session()->flash('auto_trade_saved', 'Cancelled. The setting in force stays as it is.');
    }

    public function render(AutoTradeSettings $settings)
    {
        $uid = auth()->id();
        $effective = $settings->effective($uid);
        $pending = AutoTradeChange::query()->where('user_id', $uid)->where('status', AutoTradeChange::PENDING)->orderBy('effective_at')->get();
        $sentinel = app(SentinelAutoState::class)->read();

        return view('livewire.auto-trade.auto-trade-panel', [
            'status' => app(AutoTradeStatus::class)->summary($effective, $sentinel, $pending, fn (string $sc, string $k) => $this->label($sc, $k)),
            'effective' => $effective,
            'accountDefs' => RuleCatalog::account(),
            'ruleDefs' => collect(RuleCatalog::rules())->map(fn ($d, $k) => RuleCatalog::definition(RuleCatalog::SCOPE_DEFAULT, $k))->all(),
            'pending' => $pending,
            'history' => $this->tab === 'history'
                ? AutoTradeChange::query()->where('user_id', $uid)->orderByDesc('id')->limit(200)->get() : collect(),
            'sentinel' => $sentinel,
            'whyNot' => fn (string $id, string $market, string $wallet) => app(SentinelStrategyCatalog::class)->whyNotAutomatable($id, $market, $wallet),
            'whyNotRule' => fn (string $id, string $market) => app(BuilderRuleCatalog::class)->whyNotAutomatable($id, $market, BuilderRuleCatalog::WALLET),
            'sizeDefs' => RuleCatalog::sizeRules(),
            'edits' => in_array($this->tab, ['default', 'limits', 'strategy', 'cell'], true) ? $this->edits($effective) : [],
            'sentence' => $this->tab === 'cell' ? $this->sentence($effective) : null,
            'label' => fn (string $scope, string $key) => $this->label($scope, $key),
            'show' => fn (string $scope, string $key, mixed $v) => $this->display($scope, $key, $v),
        ]);
    }

    private function load(): void
    {
        $e = app(AutoTradeSettings::class)->effective(auth()->id());
        $this->modes = array_map(static fn (array $s) => $s['modes'], $e['strategies'] + $e['builder_rules']);
        if ($this->tab === 'strategy' && ! isset($e['strategies'][$this->strategy])) {
            $this->tab = 'strategies';
        }
        [$cs, $cm, $cw] = array_pad(explode('|', $this->cell), 3, '');
        if ($this->tab === 'cell' && ! isset($e['strategies'][$cs]['cells'][$cm][$cw])) {
            $this->tab = 'strategies';
        }
        $this->useDefault = [];
        $this->form = match ($this->tab) {
            'default' => $e['default'],
            'limits' => $e['account'],
            'strategy' => array_map(static fn (array $r) => $r['value'], $e['strategies'][$this->strategy]['rules']),
            'cell' => array_map(static fn (array $r) => $r['value'], $e['strategies'][$cs]['cells'][$cm][$cw]),
            default => [],
        };
        if ($this->tab === 'strategy') {
            $this->useDefault = array_map(static fn (array $r) => ! $r['own'], $e['strategies'][$this->strategy]['rules']);
        }
        if ($this->tab === 'cell') {
            $this->useDefault = array_map(static fn (array $r) => $r['from'] !== 'cell', $e['strategies'][$cs]['cells'][$cm][$cw]);
        }
    }

    /** @return array{0: string, 1: array<string, mixed>, 2: list<string>} */
    private function diff(?string $what, array $e): array
    {
        if ($what === 'modes') {
            $values = [];
            foreach ($e['strategies'] + $e['builder_rules'] as $id => $s) {
                foreach ($s['modes'] as $market => $wallets) {
                    foreach ($wallets as $wallet => $mode) {
                        $new = $this->modes[$id][$market][$wallet] ?? $mode;
                        if ($new !== $mode) {
                            $values[RuleCatalog::modeKey($id, $market, $wallet)] = $new;
                        }
                    }
                }
            }

            return [RuleCatalog::SCOPE_MODE, $values, []];
        }
        if ($what === 'cell') {
            [$cs, $cm, $cw] = explode('|', $this->cell);
            $values = [];
            $toDefault = [];
            foreach ($e['strategies'][$cs]['cells'][$cm][$cw] as $key => $r) {
                $own = $r['from'] === 'cell';
                if (! empty($this->useDefault[$key])) {
                    if ($own) {
                        $toDefault[] = $key;
                    }
                } elseif (! $own || ! $this->equal(RuleCatalog::definition(RuleCatalog::cellScope($cs, $cm, $cw), $key), $r['value'], $this->form[$key] ?? null)) {
                    $values[$key] = $this->form[$key] ?? null;
                }
            }

            return [RuleCatalog::cellScope($cs, $cm, $cw), $values, $toDefault];
        }
        if ($what === 'strategy') {
            $values = [];
            $toDefault = [];
            foreach ($e['strategies'][$this->strategy]['rules'] as $key => $r) {
                if (! empty($this->useDefault[$key])) {
                    if ($r['own']) {
                        $toDefault[] = $key;
                    }
                } elseif (! $this->equal(RuleCatalog::definition(RuleCatalog::SCOPE_DEFAULT, $key), $r['value'], $this->form[$key] ?? null) || ! $r['own']) {
                    $values[$key] = $this->form[$key] ?? null;
                }
            }

            return [RuleCatalog::strategyScope($this->strategy), $values, $toDefault];
        }
        [$scope, $current] = $what === 'limits' ? [RuleCatalog::SCOPE_ACCOUNT, $e['account']] : [RuleCatalog::SCOPE_DEFAULT, $e['default']];
        $values = [];
        foreach ($current as $key => $value) {
            if (! $this->equal(RuleCatalog::definition($scope, $key), $value, $this->form[$key] ?? null)) {
                $values[$key] = $this->form[$key] ?? null;
            }
        }

        return [$scope, $values, []];
    }

    /**
     * What the open form would change if saved now (owner 27 Nov: see it before saving): each setting, old → new, and
     * whether it is safer (works at once) or riskier (waits).
     *
     * @return list<array{label: string, old: string, new: string, riskier: bool, when: string}>
     */
    private function edits(array $e): array
    {
        $what = $this->tab;
        [$scope, $values, $toDefault] = $this->diff($what, $e);
        [$cs, $cm, $cw] = array_pad(explode('|', $this->cell), 3, '');
        $current = match ($what) {
            'cell' => array_map(static fn ($r) => $r['value'], $e['strategies'][$cs]['cells'][$cm][$cw] ?? []),
            'strategy' => array_map(static fn ($r) => $r['value'], $e['strategies'][$this->strategy]['rules'] ?? []),
            'limits' => $e['account'],
            default => $e['default'],
        };
        $above = fn (string $key) => match ($what) {
            'cell' => isset(RuleCatalog::sizeRules()[$key]) ? RuleCatalog::sizeRules()[$key]['default']
                : ($e['strategies'][$cs]['rules'][$key]['value'] ?? null),
            default => $e['default'][$key] ?? null,
        };
        $service = app(AutoTradeChangeService::class);
        $wait = $service->effectiveAt((string) $e['account']['change_wait'], CarbonImmutable::now('UTC'));
        $atOnce = $scope === RuleCatalog::SCOPE_MODE && ! $service->liveOrGoingLive((int) auth()->id());
        $out = [];
        foreach ($values + array_fill_keys($toDefault, null) as $key => $new) {
            $def = RuleCatalog::definition($scope, $key);
            if ($def === null) {
                continue;
            }
            $inherit = in_array($key, $toDefault, true);
            $newValue = $inherit ? $above($key) : $new;
            try {
                $riskier = RuleCatalog::direction($def, $current[$key] ?? null, RuleCatalog::clean($def, $newValue)) === 'riskier';
                $waits = $riskier && ! $atOnce;
            } catch (\Throwable) {
                $riskier = $waits = false;
            }
            $out[] = ['label' => $def['label'], 'old' => $this->display($scope, $key, $current[$key] ?? null),
                'new' => ($inherit ? ($what === 'cell' ? 'Inherit: ' : 'Default: ') : '').$this->display($scope, $key, $newValue),
                'riskier' => $riskier,
                'when' => $waits ? 'from '.$wait->setTimezone(AutoTradeChangeService::WAIT_TZ)->format('j M H:i').' IST' : 'at once'];
        }

        return $out;
    }

    /** The open cell's trade in three short lines, from the values on screen (saved or not). */
    private function sentence(array $e): ?array
    {
        [$cs, $cm, $cw] = array_pad(explode('|', $this->cell), 3, '');
        $s = $e['strategies'][$cs] ?? null;
        if ($s === null) {
            return null;
        }
        $v = $this->form;
        foreach ($this->useDefault as $key => $inherit) {
            if ($inherit) {
                $v[$key] = isset(RuleCatalog::sizeRules()[$key]) ? RuleCatalog::sizeRules()[$key]['default'] : ($s['rules'][$key]['value'] ?? ($v[$key] ?? null));
            }
        }

        return app(AutoTradeCellSummary::class)->sentence($v, $s['name'], $s['markets'][$cm] ?? $cm, strtoupper($cm), $cw,
            $e['account'], (string) ($this->modes[$cs][$cm][$cw] ?? 'off'));
    }

    private function equal(?array $def, mixed $a, mixed $b): bool
    {
        if ($def === null) {
            return true;
        }
        if ($def['type'] === 'number' && ! is_numeric(str_replace(['−', '–'], '-', trim((string) $b)))) {
            return false;
        }
        $b = $def['type'] === 'number' ? str_replace(['−', '–'], '-', trim((string) $b)) : $b;

        return RuleCatalog::same($def, $a, $b);
    }

    private function summary(array $result): string
    {
        $parts = [];
        if ($result['applied'] !== []) {
            $parts[] = 'In force now: '.implode(', ', array_map(fn ($c) => $this->label($c->scope, $c->key), $result['applied'])).'.';
        }
        foreach ($result['pending'] as $c) {
            $parts[] = $this->label($c->scope, $c->key).' is riskier: it takes effect '
                .$c->effective_at->setTimezone(AutoTradeChangeService::WAIT_TZ)->format('j M H:i').' IST (cancel it on Overview).';
        }

        return $parts === [] ? 'Nothing changed.' : implode(' ', $parts);
    }

    private function label(string $scope, string $key): string
    {
        return app(AutoTradeChangeText::class)->label($scope, $key);
    }

    private function display(string $scope, string $key, mixed $v): string
    {
        return app(AutoTradeChangeText::class)->value($scope, $key, $v);
    }
}
