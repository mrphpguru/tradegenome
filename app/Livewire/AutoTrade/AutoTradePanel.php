<?php

namespace App\Livewire\AutoTrade;

use App\Domain\AutoTrade\Models\AutoTradeChange;
use App\Domain\AutoTrade\Services\AutoTradeChangeService;
use App\Domain\AutoTrade\Services\AutoTradeSettings;
use App\Domain\AutoTrade\Support\AutoTradeChangeRefused;
use App\Domain\AutoTrade\Support\RuleCatalog;
use App\Domain\AutoTrade\Support\SentinelStrategyCatalog;
use Illuminate\Support\Facades\Hash;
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
        $this->tab = array_key_exists($this->tab, self::TABS) || $this->tab === 'strategy' ? $this->tab : 'overview';
        $this->load();
    }

    public function show(string $tab, string $strategy = ''): void
    {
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
            $this->addError('password', 'Wrong password. Nothing was saved.');

            return;
        }
        RateLimiter::clear($limiter);
        $this->password = '';

        $effective = $settings->effective($user->id);
        [$scope, $values, $toDefault] = $this->diff($this->confirming, $effective);
        if ($values === [] && $toDefault === []) {
            $this->confirming = null;
            session()->flash('auto_trade_saved', 'Nothing changed.');

            return;
        }
        try {
            $result = $changes->request($user->id, $scope, $values, $toDefault);
        } catch (AutoTradeChangeRefused $e) {
            foreach ($e->errors as $key => $why) {
                $this->addError($scope === RuleCatalog::SCOPE_MODE ? 'modes' : 'form.'.$key, $this->label($scope, $key).': '.$why);
            }
            $this->confirming = null;

            return;
        }
        $this->confirming = null;
        $this->load();
        session()->flash('auto_trade_saved', $this->summary($result));
    }

    public function cancelChange(AutoTradeChangeService $changes, int $id): void
    {
        $changes->cancel(auth()->id(), $id);
        session()->flash('auto_trade_saved', 'Cancelled. The setting in force stays as it is.');
    }

    public function render(AutoTradeSettings $settings)
    {
        $uid = auth()->id();

        return view('livewire.auto-trade.auto-trade-panel', [
            'effective' => $settings->effective($uid),
            'accountDefs' => RuleCatalog::account(),
            'ruleDefs' => collect(RuleCatalog::rules())->map(fn ($d, $k) => RuleCatalog::definition(RuleCatalog::SCOPE_DEFAULT, $k))->all(),
            'pending' => AutoTradeChange::query()->where('user_id', $uid)->where('status', AutoTradeChange::PENDING)->orderBy('effective_at')->get(),
            'history' => $this->tab === 'history'
                ? AutoTradeChange::query()->where('user_id', $uid)->orderByDesc('id')->limit(200)->get() : collect(),
            'label' => fn (string $scope, string $key) => $this->label($scope, $key),
            'show' => fn (string $scope, string $key, mixed $v) => $this->display($scope, $key, $v),
        ]);
    }

    private function load(): void
    {
        $e = app(AutoTradeSettings::class)->effective(auth()->id());
        $this->modes = array_map(static fn (array $s) => $s['modes'], $e['strategies']);
        if ($this->tab === 'strategy' && ! isset($e['strategies'][$this->strategy])) {
            $this->tab = 'strategies';
        }
        $this->useDefault = [];
        $this->form = match ($this->tab) {
            'default' => $e['default'],
            'limits' => $e['account'],
            'strategy' => array_map(static fn (array $r) => $r['value'], $e['strategies'][$this->strategy]['rules']),
            default => [],
        };
        if ($this->tab === 'strategy') {
            $this->useDefault = array_map(static fn (array $r) => ! $r['own'], $e['strategies'][$this->strategy]['rules']);
        }
    }

    /** @return array{0: string, 1: array<string, mixed>, 2: list<string>} */
    private function diff(?string $what, array $e): array
    {
        if ($what === 'modes') {
            $values = [];
            foreach ($e['strategies'] as $id => $s) {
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
        if ($scope === RuleCatalog::SCOPE_MODE) {
            [$s, $m, $w] = array_pad(explode('|', $key), 3, '');
            $strategies = $this->names();

            return ($strategies[$s]['name'] ?? $s).' · '.($strategies[$s]['markets'][$m] ?? $m).' · '.$w;
        }
        $label = RuleCatalog::definition($scope, $key)['label'] ?? $key;
        if (str_starts_with($scope, RuleCatalog::STRATEGY_PREFIX)) {
            $id = substr($scope, strlen(RuleCatalog::STRATEGY_PREFIX));
            $name = $this->names()[$id]['name'] ?? $id;

            return $name.' · '.$label;
        }

        return ($scope === RuleCatalog::SCOPE_DEFAULT ? 'Default · ' : '').$label;
    }

    private ?array $names = null;

    private function names(): array
    {
        return $this->names ??= app(SentinelStrategyCatalog::class)->strategies();
    }

    private function display(string $scope, string $key, mixed $v): string
    {
        if ($v === null) {
            return '—';
        }
        $def = RuleCatalog::definition($scope, $key) ?? [];
        if (is_array($v)) {
            return implode(', ', array_map(static fn ($x) => $def['options'][$x] ?? $x, $v)) ?: 'none';
        }
        if (isset($def['options'][$v])) {
            return $def['options'][$v];
        }

        return trim($v.' '.($def['unit'] ?? ''));
    }
}
