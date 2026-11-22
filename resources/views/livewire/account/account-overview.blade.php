@php
    use App\Domain\Account\Support\Money;
    $cur = $statement?->currency ?? 'INR';
    $m = static fn (string $v, bool $sign = false) => Money::format($v, $cur, $sign);
    $tone = static fn (string $v) => bccomp($v, '0', 12) < 0 ? 'text-rose-600' : (bccomp($v, '0', 12) > 0 ? 'text-emerald-600' : 'text-slate-500');
    $pct = static fn (?string $p) => $p === null ? '—' : (str_starts_with($p, '-') ? '' : '+').$p.'%';
    $tab = static fn ($a) => $a->broker === 'manual' ? $a->name : $a->currency.' wallet';
    $card = 'rounded-2xl border border-slate-200 bg-white';
    $input = 'w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-900 focus:border-primary-500 focus:ring-primary-500';
@endphp

<div class="space-y-6">
    @assets
        <style>
            .tg-curve { --c-bal: #4f5fe8; --c-in: #b8740f; }
            html[data-theme="dark"] .tg-curve { --c-bal: #7484f0; --c-in: #b87d22; }
        </style>
        <script>
            // The balance curve (ACC-1 §6): balance and money brought in, one point per day; one axis (both money in the
            // account's currency), crosshair + tooltip on hover / touch. Colours checked with the dataviz validator.
            window.tgCurve = (points, currency) => ({
                points, currency, w: 0, h: 240, i: null, pad: { l: 64, r: 16, t: 16, b: 28 },
                init() { const ro = new ResizeObserver(() => { this.w = this.$el.clientWidth; }); ro.observe(this.$el); this.w = this.$el.clientWidth; },
                get max() { const m = Math.max(1, ...this.points.map((p) => Math.max(p.b, p.n))); const step = this.step(m); return Math.ceil(m / step) * step; },
                step(m) { const raw = m / 4, p = 10 ** Math.floor(Math.log10(raw)); return [1, 2, 2.5, 5, 10].map((k) => k * p).find((s) => s >= raw); },
                get min() { return Math.min(0, ...this.points.map((p) => p.b)); },
                x(k) { const n = Math.max(1, this.points.length - 1); return this.pad.l + (k / n) * (this.w - this.pad.l - this.pad.r); },
                y(v) { return this.pad.t + (1 - (v - this.min) / (this.max - this.min || 1)) * (this.h - this.pad.t - this.pad.b); },
                path(key) { return this.points.map((p, k) => `${k ? 'L' : 'M'}${this.x(k).toFixed(1)},${this.y(p[key]).toFixed(1)}`).join(''); },
                get ticks() { const s = this.step(this.max), out = []; for (let v = this.min; v <= this.max + 1e-9; v += s) out.push(v); return out; },
                get axes() {
                    if (!this.w) return '';
                    const grid = this.ticks.map((v) => `<line x1="${this.pad.l}" x2="${this.w - this.pad.r}" y1="${this.y(v)}" y2="${this.y(v)}" class="stroke-slate-200" stroke-width="1"/>`
                        + `<text x="${this.pad.l - 8}" y="${this.y(v) + 4}" text-anchor="end" class="fill-slate-500 font-mono" font-size="11">${this.short(v)}</text>`).join('');
                    const gap = Math.max(1, Math.ceil(this.months.length / Math.max(1, Math.floor((this.w - this.pad.l) / 56))));
                    const months = this.months.filter((o, k) => k % gap === 0).map((o) => `<text x="${this.x(o.k)}" y="${this.h - 8}" text-anchor="middle" class="fill-slate-500" font-size="11">${this.label(o.d)}</text>`).join('');
                    return grid + months;
                },
                get months() { return this.points.map((p, k) => ({ k, d: p.d })).filter((o) => o.d.endsWith('-01') || o.k === 0); },
                money(v) { const s = Math.abs(v).toLocaleString(this.currency === 'INR' ? 'en-IN' : 'en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                    return (v < 0 ? '−' : '') + (this.currency === 'INR' ? '₹' + s : s + ' ' + this.currency); },
                short(v) { const a = Math.abs(v), s = a >= 1e5 ? (a / 1e5).toFixed(a % 1e5 ? 1 : 0) + 'L' : a >= 1e3 ? (a / 1e3).toFixed(0) + 'k' : a.toFixed(0);
                    return (v < 0 ? '−' : '') + (this.currency === 'INR' ? '₹' : '') + s; },
                label(d) { return new Date(d + 'T00:00:00').toLocaleDateString('en-GB', { month: 'short' }); },
                day(d) { return new Date(d + 'T00:00:00').toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }); },
                move(e) { const r = this.$el.getBoundingClientRect(), px = (e.touches ? e.touches[0].clientX : e.clientX) - r.left;
                    const n = this.points.length - 1, k = Math.round(((px - this.pad.l) / (this.w - this.pad.l - this.pad.r)) * n); this.i = Math.max(0, Math.min(n, k)); },
                get tip() { if (this.i === null) return null; const p = this.points[this.i], x = this.x(this.i);
                    return { p, x, left: Math.min(Math.max(8, x - 90), this.w - 188) }; },
            });
        </script>
    @endassets

    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <p class="text-xs font-semibold uppercase tracking-[0.18em] text-primary-600">Account</p>
            <h1 class="mt-1 text-2xl font-semibold tracking-tight text-slate-900 sm:text-3xl">Your capital</h1>
            <p class="mt-1 max-w-xl text-sm text-slate-500">
                What you brought in, what trading did with it, and where it stands today — read from the broker and checked
                against its own balance.
            </p>
        </div>
        <div class="flex flex-wrap gap-2" role="tablist">
            @foreach ($accounts as $a)
                <button type="button" wire:click="show({{ $a->id }})" role="tab" aria-selected="{{ $a->id === $current ? 'true' : 'false' }}"
                        class="rounded-xl px-3.5 py-2 text-sm font-medium transition {{ $a->id === $current ? 'bg-primary-600 text-white' : 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-50' }}">
                    {{ $tab($a) }}
                </button>
            @endforeach
            <button type="button" wire:click="$toggle('addingAccount')"
                    class="rounded-xl border border-dashed border-slate-300 px-3.5 py-2 text-sm font-medium text-slate-600 hover:bg-slate-50">+ Account</button>
            <button type="button" wire:click="exportCsv"
                    class="rounded-xl border border-slate-200 bg-white px-3.5 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">⬇ Export CSV</button>
        </div>
    </div>

    @if (session('account_saved'))
        <p class="rounded-xl bg-emerald-50 px-4 py-2.5 text-sm text-emerald-700" role="status">{{ session('account_saved') }}</p>
    @endif

    @if ($overview['parts'] !== [])
        @php($open = $overview['open'])
        <div class="grid gap-4 lg:grid-cols-2">
            <section class="{{ $card }} p-5 sm:p-6" aria-labelledby="cap-total">
                <h2 id="cap-total" class="text-sm font-semibold text-slate-900">Everything, in INR</h2>
                <p class="mt-2 text-3xl font-semibold tabular-nums tracking-tight text-slate-900">{{ Money::format($overview['totalInr'], 'INR') }}</p>
                <ul class="mt-3 grid gap-1.5 text-sm">
                    @foreach ($overview['parts'] as $part)
                        <li class="flex justify-between gap-3">
                            <span class="text-slate-600">{{ $part['name'] }}</span>
                            <span class="tabular-nums text-slate-900">
                                {{ Money::format($part['balance'], $part['currency']) }}
                                @if ($part['currency'] !== 'INR')
                                    <span class="text-slate-500">· {{ $part['inr'] !== null ? Money::format($part['inr'], 'INR') : 'not converted' }}</span>
                                @endif
                            </span>
                        </li>
                    @endforeach
                </ul>
                <p class="mt-3 text-xs text-slate-500">
                    @if ($open['rate'] !== null)
                        USDT price · CoinDCX, {{ Money::format((string) $open['rate'], 'INR') }}@if ($open['checkedAt']), {{ $open['checkedAt']->setTimezone($tzName)->format('d M H:i') }}@endif.
                    @endif
                    @if ($overview['unconverted'] !== [])
                        Not in the total (no price to convert): {{ implode(', ', $overview['unconverted']) }}.
                    @endif
                    Open trades are not in the total until they close.
                </p>
            </section>

            <section class="{{ $card }} p-5 sm:p-6" aria-labelledby="cap-open">
                <h2 id="cap-open" class="text-sm font-semibold text-slate-900">Open now · {{ count($open['positions']) }} {{ count($open['positions']) === 1 ? 'position' : 'positions' }}</h2>
                @if (! $open['ok'])
                    <p class="mt-3 text-sm text-slate-500" role="status">{{ $open['error'] }}</p>
                @elseif ($open['positions'] === [])
                    <p class="mt-3 text-sm text-slate-500">Nothing open.</p>
                @else
                    @if ($open['totalInr'] !== null)
                        <p class="mt-2 text-3xl font-semibold tabular-nums tracking-tight {{ bccomp((string) $open['totalInr'], '0', 2) < 0 ? 'text-rose-600' : 'text-emerald-600' }}">{{ Money::format((string) $open['totalInr'], 'INR', true) }}</p>
                    @endif
                    <ul class="mt-3 grid gap-1.5 text-sm">
                        @foreach ($open['positions'] as $p)
                            <li class="flex justify-between gap-3">
                                <span class="text-slate-600">{{ $p['market'] }} · {{ $p['side'] }} {{ $p['qty'] }} <span class="text-slate-400">({{ $p['wallet'] }} wallet)</span></span>
                                <span class="tabular-nums {{ $p['pnlInr'] !== null && bccomp((string) $p['pnlInr'], '0', 2) < 0 ? 'text-rose-600' : 'text-emerald-600' }}">
                                    {{ $p['pnlInr'] !== null ? Money::format((string) $p['pnlInr'], 'INR', true) : '—' }}@if ($p['r'] !== null) · {{ $p['r'] }}R @endif
                                </span>
                            </li>
                        @endforeach
                    </ul>
                    @if ($open['error'])
                        <p class="mt-3 text-xs text-slate-500">{{ $open['error'] }}</p>
                    @endif
                @endif
            </section>
        </div>
    @endif

    @if ($addingAccount)
        <form wire:submit="openAccount" class="{{ $card }} grid gap-3 p-5 sm:grid-cols-[1fr_auto_auto] sm:items-end sm:p-6">
            <div>
                <label for="acc-name" class="text-xs font-medium text-slate-600">An account you keep by hand — cash set aside for trading, or a broker not connected yet</label>
                <input id="acc-name" type="text" wire:model="newAccountName" placeholder="e.g. Trading cash in bank" class="{{ $input }} mt-1">
                @error('newAccountName')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
            </div>
            <select wire:model="newAccountCurrency" aria-label="Currency" class="{{ $input }} sm:w-28">
                <option value="INR">INR</option><option value="USDT">USDT</option>
            </select>
            <button type="submit" class="rounded-xl bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700">Add account</button>
        </form>
    @endif

    @if ($statement === null)
        <div class="rounded-2xl border border-dashed border-slate-300 bg-white p-8 text-center text-sm text-slate-500">
            No trading account yet. It appears after the broker sync reads your wallets (Sentinel's account sync, once an hour),
            or add one you keep by hand with + Account.
        </div>
    @else
        @php($s = $statement->summary)
        <section class="{{ $card }} p-5 sm:p-6">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <h2 class="text-sm font-semibold text-slate-900">{{ $statement->name }}</h2>
                @if ($statement->since)<p class="text-xs text-slate-500">since {{ $statement->since->format('j M Y') }}</p>@endif
            </div>
            <dl class="mt-5 grid grid-cols-2 gap-x-6 gap-y-5 lg:grid-cols-4">
                <div>
                    <dt class="text-xs font-medium uppercase tracking-wide text-slate-500">Brought in</dt>
                    <dd class="mt-1 font-mono text-xl font-semibold text-slate-900">{{ $m($s->broughtIn) }}</dd>
                    @if (bccomp($s->takenOut, '0', 12) > 0)<dd class="mt-0.5 text-xs text-slate-500">taken out {{ $m($s->takenOut) }}</dd>@endif
                </div>
                <div>
                    <dt class="text-xs font-medium uppercase tracking-wide text-slate-500">Trading result</dt>
                    <dd class="mt-1 font-mono text-xl font-semibold {{ $tone($s->result) }}">{{ $m($s->result, true) }}</dd>
                    <dd class="mt-0.5 text-xs text-slate-500">@if ($s->resultPct !== null){{ $pct($s->resultPct) }} of what you brought in @endif</dd>
                </div>
                <div>
                    <dt class="text-xs font-medium uppercase tracking-wide text-slate-500">Balance today</dt>
                    <dd class="mt-1 font-mono text-xl font-semibold text-slate-900">{{ $m($s->balance) }}</dd>
                    <dd class="mt-0.5 text-xs text-slate-500">cash, without open trades' P&amp;L</dd>
                </div>
                <div>
                    <dt class="text-xs font-medium uppercase tracking-wide text-slate-500">{{ $statement->manual ? 'Kept by hand' : 'Checked against the broker' }}</dt>
                    @if ($statement->manual)
                        <dd class="mt-1 text-sm text-slate-500">Your own entries, below</dd>
                    @elseif ($statement->check === null)
                        <dd class="mt-1 text-sm text-slate-500">No broker balance read yet</dd>
                    @elseif ($statement->check->matches)
                        <dd class="mt-1 text-sm font-semibold text-emerald-600">Matches · {{ $m($statement->check->brokerBalance) }}</dd>
                        <dd class="mt-0.5 text-xs text-slate-500">read {{ $statement->check->readAt->format('j M, H:i') }}</dd>
                    @else
                        <dd class="mt-1 text-sm font-semibold text-amber-600">Differs by {{ $m($statement->check->difference, true) }}</dd>
                        <dd class="mt-0.5 text-xs text-slate-500">broker {{ $m($statement->check->brokerBalance) }} · read {{ $statement->check->readAt->format('j M, H:i') }}</dd>
                    @endif
                </div>
            </dl>
            @if (bccomp($s->other, '0', 12) !== 0)
                <p class="mt-4 text-xs text-slate-500">Includes {{ $m($s->other, true) }} of entries marked Other.</p>
            @endif
        </section>

        @if (count($statement->curve) > 1)
            @php($pts = array_map(fn ($p) => ['d' => $p->date, 'b' => (float) bcadd($p->balance, '0', 2), 'n' => (float) bcadd($p->broughtIn, '0', 2)], $statement->curve))
            <section class="{{ $card }} p-5 sm:p-6" wire:key="curve-{{ $statement->accountId }}">
                <div class="flex flex-wrap items-baseline justify-between gap-3">
                    <h2 class="text-sm font-semibold text-slate-900">Balance, day by day</h2>
                    <div class="flex items-center gap-4 text-xs text-slate-600">
                        <span class="inline-flex items-center gap-1.5"><svg width="18" height="6" class="tg-curve" aria-hidden="true"><line x1="0" y1="3" x2="18" y2="3" stroke="var(--c-bal)" stroke-width="2"/></svg>Balance</span>
                        <span class="inline-flex items-center gap-1.5"><svg width="18" height="6" class="tg-curve" aria-hidden="true"><line x1="0" y1="3" x2="18" y2="3" stroke="var(--c-in)" stroke-width="2" stroke-dasharray="4 3"/></svg>Brought in (net)</span>
                    </div>
                </div>
                <p class="mt-0.5 text-xs text-slate-500">The gap between the two lines is what trading did. The month table below has the same figures.</p>
                <div class="tg-curve relative mt-3 select-none" x-data="tgCurve(@js($pts), @js($cur))" wire:ignore
                     @mousemove="move($event)" @touchstart.passive="move($event)" @touchmove.passive="move($event)" @mouseleave="i = null">
                    <svg :width="w" :height="h" class="block" role="img" aria-label="Balance and money brought in, day by day">
                        <g x-html="axes"></g>
                        <path :d="path('n')" fill="none" stroke="var(--c-in)" stroke-width="2" stroke-dasharray="5 4" stroke-linejoin="round"/>
                        <path :d="path('b')" fill="none" stroke="var(--c-bal)" stroke-width="2" stroke-linejoin="round"/>
                        <g x-show="tip" style="display: none">
                            <line :x1="tip ? tip.x : 0" :x2="tip ? tip.x : 0" :y1="pad.t" :y2="h - pad.b" class="stroke-slate-400" stroke-width="1"/>
                            <circle :cx="tip ? tip.x : 0" :cy="tip ? y(tip.p.n) : 0" r="4" fill="var(--c-in)" class="stroke-white" stroke-width="2"/>
                            <circle :cx="tip ? tip.x : 0" :cy="tip ? y(tip.p.b) : 0" r="4" fill="var(--c-bal)" class="stroke-white" stroke-width="2"/>
                        </g>
                    </svg>
                    <template x-if="tip">
                        <div class="pointer-events-none absolute top-2 w-[208px] rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs shadow-lg" :style="`left:${tip.left}px`">
                            <p class="font-medium text-slate-900" x-text="day(tip.p.d)"></p>
                            <p class="mt-1 flex justify-between gap-3 text-slate-600"><span>Balance</span><span class="font-mono text-slate-900" x-text="money(tip.p.b)"></span></p>
                            <p class="flex justify-between gap-3 text-slate-600"><span>Brought in</span><span class="font-mono text-slate-900" x-text="money(tip.p.n)"></span></p>
                            <p class="flex justify-between gap-3 text-slate-600"><span>Trading</span><span class="font-mono text-slate-900" x-text="money(tip.p.b - tip.p.n)"></span></p>
                        </div>
                    </template>
                </div>
            </section>
        @endif

        @if ($statement->split)
            @php($sp = $statement->split)
            <section class="{{ $card }} p-5 sm:p-6">
                <h2 class="text-sm font-semibold text-slate-900">What trading did</h2>
                <p class="mt-0.5 text-xs text-slate-500">The broker's own breakdown of every fill and funding payment.</p>
                <dl class="mt-4 grid grid-cols-2 gap-x-6 gap-y-4 sm:grid-cols-4">
                    <div><dt class="text-xs text-slate-500">P&amp;L on trades</dt><dd class="mt-1 font-mono text-lg font-semibold {{ $tone($sp->pnl) }}">{{ $m($sp->pnl, true) }}</dd></div>
                    <div><dt class="text-xs text-slate-500">Fees</dt><dd class="mt-1 font-mono text-lg font-semibold {{ $tone($sp->fees) }}">{{ $m($sp->fees, true) }}</dd></div>
                    <div><dt class="text-xs text-slate-500">Funding</dt><dd class="mt-1 font-mono text-lg font-semibold {{ $tone($sp->funding) }}">{{ $m($sp->funding, true) }}</dd></div>
                    <div><dt class="text-xs text-slate-500">Total</dt><dd class="mt-1 font-mono text-lg font-semibold {{ $tone($s->trading) }}">{{ $m($s->trading, true) }}</dd></div>
                </dl>
                <p class="mt-3 text-xs text-slate-500">
                    {{ $sp->fills }} fills{{ $sp->liquidations ? ' · '.$sp->liquidations.' '.\Illuminate\Support\Str::plural('liquidation', $sp->liquidations) : '' }}
                    @if (bccomp($sp->unsplit, '0', 12) !== 0) · {{ $m($sp->unsplit, true) }} not in the breakdown @endif
                </p>
            </section>
        @endif

        <section class="{{ $card }}">
            <div class="px-5 pt-5 sm:px-6">
                <h2 class="text-sm font-semibold text-slate-900">Month by month</h2>
                <p class="mt-0.5 text-xs text-slate-500">Result % is the month's result against what the month started with plus what you brought in during it.
                    More columns show on a wider screen.</p>
            </div>
            <div class="mt-3 overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead>
                        <tr class="border-b border-slate-200 text-left text-xs font-medium uppercase tracking-wide text-slate-500">
                            <th class="px-5 py-2.5 sm:px-6">Month</th>
                            <th class="hidden px-3 py-2.5 text-right sm:table-cell">Start</th>
                            <th class="hidden px-3 py-2.5 text-right sm:table-cell">Brought in</th>
                            @if ($journey)<th class="hidden px-3 py-2.5 text-right md:table-cell">Trades</th>@endif
                            @if ($statement->split)
                                <th class="hidden px-3 py-2.5 text-right xl:table-cell">P&amp;L</th>
                                <th class="hidden px-3 py-2.5 text-right xl:table-cell">Fees</th>
                                <th class="hidden px-3 py-2.5 text-right xl:table-cell">Funding</th>
                            @endif
                            <th class="px-3 py-2.5 text-right">Result</th>
                            <th class="px-3 py-2.5 text-right">%</th>
                            <th class="px-5 py-2.5 text-right sm:px-6">End</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 font-mono">
                        @foreach (array_reverse($statement->months) as $row)
                            @php($jm = $journey?->months[$row->month] ?? null)
                            <tr wire:key="m-{{ $statement->accountId }}-{{ $row->month }}">
                                <td class="whitespace-nowrap px-5 py-2.5 font-sans text-slate-900 sm:px-6">{{ $row->label }}</td>
                                <td class="hidden whitespace-nowrap px-3 py-2.5 text-right text-slate-600 sm:table-cell">{{ $m($row->opening) }}</td>
                                <td class="hidden whitespace-nowrap px-3 py-2.5 text-right text-slate-600 sm:table-cell">
                                    {{ bccomp($row->broughtIn, '0', 12) === 0 ? '—' : $m($row->broughtIn) }}
                                    @if (bccomp($row->takenOut, '0', 12) > 0)<span class="block text-xs text-slate-400">out {{ $m($row->takenOut) }}</span>@endif
                                </td>
                                @if ($journey)
                                    <td class="hidden whitespace-nowrap px-3 py-2.5 text-right text-slate-600 md:table-cell">
                                        @if ($jm && $jm->trades){{ $jm->trades }} <span class="text-xs text-slate-400">{{ $jm->wins }}W {{ $jm->losses }}L</span>@else<span class="font-sans text-xs text-slate-400">none</span>@endif
                                    </td>
                                @endif
                                @if ($statement->split)
                                    <td class="hidden whitespace-nowrap px-3 py-2.5 text-right xl:table-cell {{ $row->split ? $tone($row->split->pnl) : 'text-slate-400' }}">{{ $row->split ? $m($row->split->pnl, true) : '—' }}</td>
                                    <td class="hidden whitespace-nowrap px-3 py-2.5 text-right xl:table-cell {{ $row->split ? $tone($row->split->fees) : 'text-slate-400' }}">{{ $row->split ? $m($row->split->fees, true) : '—' }}</td>
                                    <td class="hidden whitespace-nowrap px-3 py-2.5 text-right xl:table-cell {{ $row->split ? $tone($row->split->funding) : 'text-slate-400' }}">{{ $row->split ? $m($row->split->funding, true) : '—' }}</td>
                                @endif
                                <td class="whitespace-nowrap px-3 py-2.5 text-right {{ $tone($row->result) }}">{{ $m($row->result, true) }}</td>
                                <td class="whitespace-nowrap px-3 py-2.5 text-right {{ $tone($row->result) }}">{{ $pct($row->resultPct) }}</td>
                                <td class="whitespace-nowrap px-5 py-2.5 text-right text-slate-900 sm:px-6">{{ $m($row->closing) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        @if ($statement->markets !== [])
            <section class="{{ $card }}">
                <div class="px-5 pt-5 sm:px-6">
                    <h2 class="text-sm font-semibold text-slate-900">By market</h2>
                    <p class="mt-0.5 text-xs text-slate-500">From the broker's breakdown, since the start.</p>
                </div>
                <div class="mt-3 overflow-x-auto">
                    <table class="min-w-full text-sm">
                        <thead>
                            <tr class="border-b border-slate-200 text-left text-xs font-medium uppercase tracking-wide text-slate-500">
                                <th class="px-5 py-2.5 sm:px-6">Market</th>
                                <th class="hidden px-3 py-2.5 text-right sm:table-cell">Fills</th>
                                <th class="hidden px-3 py-2.5 text-right md:table-cell">P&amp;L</th>
                                <th class="hidden px-3 py-2.5 text-right md:table-cell">Fees</th>
                                <th class="hidden px-3 py-2.5 text-right md:table-cell">Funding</th>
                                <th class="px-5 py-2.5 text-right sm:px-6">Net</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 font-mono">
                            @foreach ($statement->markets as $mk)
                                <tr wire:key="mk-{{ $statement->accountId }}-{{ $mk->market }}">
                                    <td class="whitespace-nowrap px-5 py-2.5 font-sans text-slate-900 sm:px-6">{{ $mk->market }}
                                        @if ($mk->liquidations)<span class="ml-1 text-xs text-slate-400">{{ $mk->liquidations }} {{ \Illuminate\Support\Str::plural('liquidation', $mk->liquidations) }}</span>@endif</td>
                                    <td class="hidden px-3 py-2.5 text-right text-slate-600 sm:table-cell">{{ $mk->fills }}</td>
                                    <td class="hidden whitespace-nowrap px-3 py-2.5 text-right md:table-cell {{ $tone($mk->pnl) }}">{{ $m($mk->pnl, true) }}</td>
                                    <td class="hidden whitespace-nowrap px-3 py-2.5 text-right md:table-cell {{ $tone($mk->fees) }}">{{ $m($mk->fees, true) }}</td>
                                    <td class="hidden whitespace-nowrap px-3 py-2.5 text-right md:table-cell {{ $tone($mk->funding) }}">{{ $m($mk->funding, true) }}</td>
                                    <td class="whitespace-nowrap px-5 py-2.5 text-right sm:px-6 {{ $tone($mk->net) }}">{{ $m($mk->net, true) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif

        @if ($journey && $journey->setups !== [])
            <section class="{{ $card }}">
                <div class="px-5 pt-5 sm:px-6">
                    <h2 class="text-sm font-semibold text-slate-900">By setup</h2>
                    <p class="mt-0.5 text-xs text-slate-500">Your closed journal trades in this wallet ({{ $journey->totalTrades }}, {{ $journey->untagged }} not tagged).
                        R is a trade's result in units of its planned risk. Fewer than {{ $journey->minSample }} trades: a small sample.</p>
                </div>
                <div class="mt-3 overflow-x-auto">
                    <table class="min-w-full text-sm">
                        <thead>
                            <tr class="border-b border-slate-200 text-left text-xs font-medium uppercase tracking-wide text-slate-500">
                                <th class="px-5 py-2.5 sm:px-6">Setup</th>
                                <th class="px-3 py-2.5 text-right">Trades</th>
                                <th class="hidden px-3 py-2.5 text-right sm:table-cell">Won / lost</th>
                                <th class="px-3 py-2.5 text-right">Win rate</th>
                                <th class="px-5 py-2.5 text-right sm:px-6">Avg R</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 font-mono">
                            @foreach ($journey->setups as $st)
                                <tr wire:key="st-{{ $statement->accountId }}-{{ $loop->index }}">
                                    <td class="px-5 py-2.5 font-sans text-slate-900 sm:px-6">{{ $st->label }}
                                        @unless ($st->enoughData)<span class="ml-1 text-xs text-slate-400">small sample</span>@endunless</td>
                                    <td class="px-3 py-2.5 text-right text-slate-600">{{ $st->trades }}</td>
                                    <td class="hidden px-3 py-2.5 text-right text-slate-600 sm:table-cell">{{ $st->wins }} / {{ $st->losses }}</td>
                                    <td class="px-3 py-2.5 text-right text-slate-600">{{ $st->winRatePct === null ? '—' : $st->winRatePct.'%' }}</td>
                                    <td class="px-5 py-2.5 text-right sm:px-6 {{ $st->averageR === null ? 'text-slate-400' : $tone($st->averageR) }}">{{ $st->averageR === null ? '—' : (str_starts_with($st->averageR, '-') ? '−'.ltrim($st->averageR, '-') : '+'.$st->averageR).'R' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif

        <section class="{{ $card }}">
            <div class="px-5 pt-5 sm:px-6">
                <h2 class="text-sm font-semibold text-slate-900">{{ $statement->manual ? 'Entries' : 'Money in and out' }}</h2>
            </div>
            @if ($statement->flows === [])
                <p class="px-5 py-4 text-sm text-slate-500 sm:px-6">{{ $statement->manual ? 'No entries yet — add the first one below.' : 'No money moved in or out yet.' }}</p>
            @else
                <ul class="mt-2 divide-y divide-slate-100">
                    @foreach (array_reverse($statement->flows) as $f)
                        <li class="flex items-center justify-between gap-4 px-5 py-2.5 text-sm sm:px-6" wire:key="f-{{ $f->id }}">
                            <span class="min-w-0 text-slate-600">{{ $f->at->format('j M Y, H:i') }} · {{ $f->kind->label() }}
                                @if ($f->note)<span class="block truncate text-xs text-slate-400">{{ $f->note }}</span>@endif</span>
                            <span class="flex shrink-0 items-center gap-3">
                                <span class="font-mono {{ $tone($f->amount) }}">{{ $m($f->amount, true) }}</span>
                                @if ($f->source === \App\Domain\Account\Enums\TransactionSource::Manual)
                                    <button type="button" wire:click="deleteEntry({{ $f->id }})"
                                            class="rounded-lg px-2 py-1 text-xs {{ $confirmDelete === $f->id ? 'bg-rose-600 text-white' : 'text-slate-500 hover:bg-slate-100' }}">
                                        {{ $confirmDelete === $f->id ? 'Tap again to delete' : 'Delete' }}
                                    </button>
                                @endif
                            </span>
                        </li>
                    @endforeach
                </ul>
            @endif
            @if ($statement->manual)
                <form wire:submit="addEntry" class="grid gap-3 border-t border-slate-100 p-5 sm:grid-cols-2 sm:p-6 lg:grid-cols-[auto_auto_10rem_1fr_auto] lg:items-end">
                    <div>
                        <label for="e-kind" class="text-xs font-medium text-slate-600">Kind</label>
                        <select id="e-kind" wire:model="entryKind" class="{{ $input }} mt-1">
                            @foreach ($kinds as $k)<option value="{{ $k->value }}">{{ $k->label() }}</option>@endforeach
                        </select>
                    </div>
                    <div>
                        <label for="e-at" class="text-xs font-medium text-slate-600">When</label>
                        <input id="e-at" type="datetime-local" wire:model="entryAt" class="{{ $input }} mt-1">
                        @error('entryAt')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="e-amt" class="text-xs font-medium text-slate-600">Amount ({{ $cur }})</label>
                        <input id="e-amt" type="text" inputmode="decimal" wire:model="entryAmount" placeholder="5000" class="{{ $input }} mt-1 font-mono">
                        @error('entryAmount')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="e-note" class="text-xs font-medium text-slate-600">Note</label>
                        <input id="e-note" type="text" wire:model="entryNote" class="{{ $input }} mt-1">
                    </div>
                    <button type="submit" class="rounded-xl bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700">Save entry</button>
                    <p class="text-xs text-slate-500 sm:col-span-2 lg:col-span-5">Brought in and Taken out use the amount as typed. For Trading and Other, type a minus for a loss (−1200).</p>
                </form>
            @else
                <p class="border-t border-slate-100 px-5 py-3 text-xs text-slate-500 sm:px-6">This account is read from the broker every hour. To record money outside it, add an account kept by hand (+ Account).</p>
            @endif
        </section>
    @endif
</div>
