<?php

namespace App\Domain\AutoTrade\Services;

use App\Domain\AutoTrade\Models\AutoTradeChange;
use App\Domain\AutoTrade\Models\AutoTradeSetting;
use App\Domain\AutoTrade\Support\AutoTradeChangeRefused;
use App\Domain\AutoTrade\Support\BuilderRuleCatalog;
use App\Domain\AutoTrade\Support\RuleCatalog;
use App\Domain\AutoTrade\Support\SentinelStrategyCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The only writer of auto trade settings (doc 98 §6.2). A safer or neutral change works at once; a riskier one waits
 * for the change wait in force (now, 1 hour, or the next 06:00 IST), and can be cancelled while it waits. A new change
 * to the same setting replaces a waiting one. Every change is logged with the previous row's hash.
 * Owner 30 Nov 2026: switching a strategy on (a mode up) works at once while nothing can be sent — master OFF or DRY
 * and no move to LIVE waiting; while LIVE (or LIVE waiting) it waits as any riskier change. Going LIVE always waits.
 */
final class AutoTradeChangeService
{
    public const WAIT_TZ = 'Asia/Kolkata';

    public function __construct(
        private readonly AutoTradeSettings $settings,
        private readonly SentinelStrategyCatalog $catalog,
        private readonly BuilderRuleCatalog $builder,
    ) {}

    /**
     * @param  array<string, mixed>  $values  key => new value
     * @param  list<string>  $toDefault  keys of a strategy's own rules to remove (the strategy uses Default again)
     * @return array{applied: list<AutoTradeChange>, pending: list<AutoTradeChange>, kept: list<string>}
     *
     * @throws AutoTradeChangeRefused with one plain reason per refused key; nothing is saved then
     */
    public function request(int $userId, string $scope, array $values, array $toDefault = [], string $channel = 'panel',
        ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('UTC');
        $this->assertScope($scope, array_keys($values));
        if ($toDefault !== [] && ! str_starts_with($scope, RuleCatalog::STRATEGY_PREFIX) && ! str_starts_with($scope, RuleCatalog::CELL_PREFIX)) {
            throw new AutoTradeChangeRefused(['scope' => 'only a strategy\'s or a cell\'s own rules can go back to the level above']);
        }

        $plan = [];
        $errors = [];
        foreach ($values as $key => $value) {
            $def = RuleCatalog::definition($scope, $key);
            if ($def === null) {
                $errors[$key] = 'unknown setting';

                continue;
            }
            try {
                $new = RuleCatalog::clean($def, $value);
                $this->assertAllowed($userId, $scope, $key, $new);
            } catch (InvalidArgumentException $e) {
                $errors[$key] = $e->getMessage();

                continue;
            }
            $plan[$key] = [$def, $new, false];
        }
        foreach ($toDefault as $key) {
            $def = RuleCatalog::definition($scope, $key);
            if ($def === null) {
                $errors[$key] = 'unknown setting';

                continue;
            }
            $above = str_starts_with($scope, RuleCatalog::CELL_PREFIX)
                ? (isset(RuleCatalog::sizeRules()[$key]) ? RuleCatalog::sizeRules()[$key]['default']
                    : $this->settings->current($userId, RuleCatalog::strategyScope(RuleCatalog::cellParts($scope)[0]), $key))
                : $this->settings->current($userId, RuleCatalog::SCOPE_DEFAULT, $key);
            $plan[$key] = [$def, $above, true];
        }
        if ($errors !== []) {
            throw new AutoTradeChangeRefused($errors);
        }

        return DB::transaction(function () use ($userId, $scope, $plan, $channel, $now) {
            $out = ['applied' => [], 'pending' => [], 'kept' => []];
            $wait = (string) $this->settings->current($userId, RuleCatalog::SCOPE_ACCOUNT, 'change_wait');
            $nothingCanSend = $scope === RuleCatalog::SCOPE_MODE && ! $this->liveOrGoingLive($userId);
            foreach ($plan as $key => [$def, $new, $toDefault]) {
                $own = AutoTradeSetting::query()->where(['user_id' => $userId, 'scope' => $scope, 'key' => $key])->exists();
                $old = $this->settings->current($userId, $scope, $key);
                $waiting = AutoTradeChange::query()->where(['user_id' => $userId, 'scope' => $scope, 'key' => $key,
                    'status' => AutoTradeChange::PENDING])->get();
                $direction = RuleCatalog::direction($def, $old, $new);

                if ($direction === 'same' && ! ($toDefault && $own)) {
                    foreach ($waiting as $w) {
                        $w->update(['status' => AutoTradeChange::CANCELLED, 'note' => 'kept as it is']);
                    }
                    $out['kept'][] = $key;

                    continue;
                }
                foreach ($waiting as $w) {
                    $w->update(['status' => AutoTradeChange::REPLACED, 'note' => 'replaced by a newer change']);
                }
                $direction = $direction === 'same' ? 'neutral' : $direction;
                $effective = $direction === 'riskier' && ! $nothingCanSend ? $this->effectiveAt($wait, $now) : $now;
                $change = $this->log($userId, $scope, $key, $old, $new, $toDefault, $direction, $channel, $now, $effective);
                if ($effective->lte($now)) {
                    $this->apply($change, $now);
                    $out['applied'][] = $change;
                } else {
                    $out['pending'][] = $change;
                }
            }

            return $out;
        });
    }

    /** Cancelling a waiting change is always allowed, from anywhere (doc 98 §6.2): it keeps the safer setting in force. */
    public function cancel(int $userId, int $changeId, string $channel = 'panel'): bool
    {
        return AutoTradeChange::query()->whereKey($changeId)->where('user_id', $userId)
            ->where('status', AutoTradeChange::PENDING)
            ->update(['status' => AutoTradeChange::CANCELLED,
                'note' => $channel === 'panel' ? 'cancelled' : 'cancelled from '.$channel]) === 1;
    }

    /**
     * STOP (owner 27 Nov: "kill auto execution from now, e.g. my mobile stolen"): master OFF at once (a safer change) and
     * every waiting change cancelled, so nothing riskier can take effect later. Allowed from anywhere, no password or
     * PIN: it can only stop. Starting again is a riskier change and waits as usual.
     *
     * @return array{cancelled: int, master_was: string}
     */
    public function stopAll(int $userId, string $channel, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('UTC');

        return DB::transaction(function () use ($userId, $channel, $now) {
            $cancelled = AutoTradeChange::query()->where('user_id', $userId)->where('status', AutoTradeChange::PENDING)
                ->update(['status' => AutoTradeChange::CANCELLED, 'note' => 'cancelled by STOP from '.$channel]);
            $was = (string) $this->settings->current($userId, RuleCatalog::SCOPE_ACCOUNT, 'master');
            if ($was !== 'off') {
                $this->request($userId, RuleCatalog::SCOPE_ACCOUNT, ['master' => 'off'], channel: $channel, now: $now);
            }

            return ['cancelled' => $cancelled, 'master_was' => $was];
        });
    }

    /**
     * The riskier changes that waited, requested in the last $days days, oldest first: what Sentinel's Telegram line
     * shows (one line per save, with Undo while it waits).
     *
     * @return Collection<int, AutoTradeChange>
     */
    public function waited(int $userId, int $days = 7, ?CarbonImmutable $now = null)
    {
        $now ??= CarbonImmutable::now('UTC');

        return AutoTradeChange::query()->where('user_id', $userId)->where('direction', 'riskier')
            ->where('requested_at', '>=', $now->subDays($days))->whereColumn('effective_at', '>', 'requested_at')
            ->orderBy('id')->get();
    }

    /** Applies every waiting change whose time has come; one that is no longer allowed is refused. */
    public function applyDue(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now('UTC');
        $n = 0;
        $due = AutoTradeChange::query()->where('status', AutoTradeChange::PENDING)->where('effective_at', '<=', $now)
            ->orderBy('id')->get();
        foreach ($due as $change) {
            DB::transaction(function () use ($change, $now, &$n) {
                try {
                    if (! $change->to_default) {
                        $this->assertAllowed($change->user_id, $change->scope, $change->key, $change->new_value);
                    }
                } catch (InvalidArgumentException $e) {
                    $change->update(['status' => AutoTradeChange::REFUSED, 'note' => mb_substr($e->getMessage(), 0, 255)]);

                    return;
                }
                $this->apply($change, $now);
                $n++;
            });
        }

        return $n;
    }

    /** Master LIVE in force, or a move to LIVE waiting: then a strategy switched on must wait too. */
    public function liveOrGoingLive(int $userId): bool
    {
        return $this->settings->current($userId, RuleCatalog::SCOPE_ACCOUNT, 'master') === 'live'
            || AutoTradeChange::query()->where(['user_id' => $userId, 'scope' => RuleCatalog::SCOPE_ACCOUNT, 'key' => 'master',
                'status' => AutoTradeChange::PENDING])->get()->contains(fn ($c) => $c->new_value === 'live');
    }

    public function effectiveAt(string $wait, CarbonImmutable $now): CarbonImmutable
    {
        return match ($wait) {
            'now' => $now,
            '1h' => $now->addHour(),
            default => (function () use ($now) {
                $local = $now->setTimezone(self::WAIT_TZ);
                $six = $local->setTime(6, 0);

                return ($six->gt($local) ? $six : $six->addDay())->setTimezone('UTC');
            })(),
        };
    }

    private function apply(AutoTradeChange $change, CarbonImmutable $now): void
    {
        $where = ['user_id' => $change->user_id, 'scope' => $change->scope, 'key' => $change->key];
        if ($change->to_default) {
            AutoTradeSetting::query()->where($where)->delete();
        } else {
            AutoTradeSetting::query()->updateOrCreate($where, ['value' => $change->new_value, 'change_id' => $change->id]);
        }
        $change->update(['status' => AutoTradeChange::APPLIED, 'applied_at' => $now]);
    }

    private function log(int $userId, string $scope, string $key, mixed $old, mixed $new, bool $toDefault, string $direction,
        string $channel, CarbonImmutable $now, CarbonImmutable $effective): AutoTradeChange
    {
        $prev = AutoTradeChange::query()->where('user_id', $userId)->orderByDesc('id')->value('hash');
        $body = [$prev, $userId, $scope, $key, $old, $new, $toDefault, $direction, $channel, $now->format('Y-m-d\TH:i:s.v\Z')];

        return AutoTradeChange::query()->create([
            'user_id' => $userId, 'scope' => $scope, 'key' => $key, 'old_value' => $old, 'new_value' => $new,
            'to_default' => $toDefault, 'direction' => $direction, 'status' => AutoTradeChange::PENDING, 'channel' => $channel,
            'requested_at' => $now, 'effective_at' => $effective, 'prev_hash' => $prev,
            'hash' => hash('sha256', json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
        ]);
    }

    private function from(string $strategy): SentinelStrategyCatalog|BuilderRuleCatalog
    {
        return BuilderRuleCatalog::owns($strategy) ? $this->builder : $this->catalog;
    }

    private function assertScope(string $scope, array $keys): void
    {
        if (in_array($scope, [RuleCatalog::SCOPE_ACCOUNT, RuleCatalog::SCOPE_DEFAULT], true)) {
            return;
        }
        if (str_starts_with($scope, RuleCatalog::STRATEGY_PREFIX)) {
            if (! $this->catalog->has(substr($scope, strlen(RuleCatalog::STRATEGY_PREFIX)))) {
                throw new AutoTradeChangeRefused(['scope' => 'Sentinel has no such strategy']);
            }

            return;
        }
        if (str_starts_with($scope, RuleCatalog::CELL_PREFIX)) {
            [$strategy, $market, $wallet] = RuleCatalog::cellParts($scope);
            if (! in_array($wallet, RuleCatalog::WALLETS, true) || ! $this->catalog->has($strategy, $market)) {
                throw new AutoTradeChangeRefused(['scope' => 'no such strategy, market or wallet']);
            }

            return;
        }
        if ($scope === RuleCatalog::SCOPE_MODE) {
            foreach ($keys as $key) {
                $parts = explode('|', (string) $key);
                if (count($parts) !== 3 || ! in_array($parts[2], RuleCatalog::WALLETS, true) || ! $this->from($parts[0])->has($parts[0], $parts[1])) {
                    throw new AutoTradeChangeRefused([$key => 'no such strategy, market or wallet']);
                }
            }

            return;
        }
        throw new AutoTradeChangeRefused(['scope' => 'unknown scope']);
    }

    /** Rules that depend on other settings; InvalidArgumentException when the value is not allowed now. */
    private function assertAllowed(int $userId, string $scope, string $key, mixed $value): void
    {
        if ($scope === RuleCatalog::SCOPE_MODE && in_array($value, RuleCatalog::LOCKED_MODES, true)) {
            throw new InvalidArgumentException('Auto is locked until the ladder is built and a strategy has passed its holdout (doc 98 §8)');
        }
        if ($scope === RuleCatalog::SCOPE_MODE && $value !== 'off') {
            [$strategy, $market, $wallet] = explode('|', $key);
            if (($why = $this->from($strategy)->whyNotAutomatable($strategy, $market, $wallet)) !== null) {
                throw new InvalidArgumentException($why);
            }
        }
        if (str_starts_with($scope, RuleCatalog::CELL_PREFIX) && $key === 'size_qty') {
            [, $market, $wallet] = RuleCatalog::cellParts($scope);
            $ceiling = RuleCatalog::QTY_CEILING[$market][$wallet] ?? null;
            if ($ceiling === null) {
                throw new InvalidArgumentException('no max quantity for this market and wallet yet');
            }
            $max = (string) $this->settings->current($userId, RuleCatalog::SCOPE_ACCOUNT, 'max_qty_'.$market.'_'.$wallet);
            if (bccomp((string) $value, $max, 6) > 0) {
                throw new InvalidArgumentException('your max quantity here is '.$max.' (Limits)');
            }
        }
        $def = RuleCatalog::definition($scope, $key) ?? [];
        if (isset($def['account_max'])) {
            $max = (string) $this->settings->current($userId, RuleCatalog::SCOPE_ACCOUNT, $def['account_max']);
            if (bccomp((string) $value, $max, 6) > 0) {
                throw new InvalidArgumentException('your limit is '.$max.' (Limits)');
            }
        }
    }
}
