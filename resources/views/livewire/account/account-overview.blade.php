@php
    use App\Domain\Account\Support\Money;
    $cur = $statement?->currency ?? 'INR';
    $m = static fn (string $v, bool $sign = false) => Money::format($v, $cur, $sign);
    $tone = static fn (string $v) => bccomp($v, '0', 12) < 0 ? 'text-rose-600' : (bccomp($v, '0', 12) > 0 ? 'text-emerald-600' : 'text-slate-500');
@endphp

<div class="space-y-6">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <p class="text-xs font-semibold uppercase tracking-[0.18em] text-primary-600">Account</p>
            <h1 class="mt-1 text-2xl font-semibold tracking-tight text-slate-900 sm:text-3xl">Your capital</h1>
            <p class="mt-1 max-w-xl text-sm text-slate-500">
                What you brought in, what trading did with it, and where it stands today — read from the broker and checked
                against its own balance.
            </p>
        </div>
        @if (count($accounts) > 1)
            <div class="flex flex-wrap gap-2" role="tablist">
                @foreach ($accounts as $a)
                    <button type="button" wire:click="show({{ $a->id }})" role="tab" aria-selected="{{ $a->id === $current ? 'true' : 'false' }}"
                            class="rounded-xl px-3.5 py-2 text-sm font-medium transition {{ $a->id === $current ? 'bg-primary-600 text-white' : 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-50' }}">
                        {{ $a->currency }} wallet
                    </button>
                @endforeach
            </div>
        @endif
    </div>

    @if ($statement === null)
        <div class="rounded-2xl border border-dashed border-slate-300 bg-white p-8 text-center text-sm text-slate-500">
            No trading account yet. It appears after the broker sync reads your wallets (Sentinel's account sync, once an hour).
        </div>
    @else
        @php($s = $statement->summary)
        <section class="rounded-2xl border border-slate-200 bg-white p-5 sm:p-6">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <h2 class="text-sm font-semibold text-slate-900">{{ $statement->name }}</h2>
                @if ($statement->since)
                    <p class="text-xs text-slate-500">since {{ $statement->since->format('j M Y') }}</p>
                @endif
            </div>
            <dl class="mt-5 grid grid-cols-2 gap-x-6 gap-y-5 lg:grid-cols-4">
                <div>
                    <dt class="text-xs font-medium uppercase tracking-wide text-slate-500">Brought in</dt>
                    <dd class="mt-1 font-mono text-xl font-semibold text-slate-900">{{ $m($s->broughtIn) }}</dd>
                    @if (bccomp($s->takenOut, '0', 12) > 0)
                        <dd class="mt-0.5 text-xs text-slate-500">taken out {{ $m($s->takenOut) }}</dd>
                    @endif
                </div>
                <div>
                    <dt class="text-xs font-medium uppercase tracking-wide text-slate-500">Trading result</dt>
                    <dd class="mt-1 font-mono text-xl font-semibold {{ $tone($s->result) }}">{{ $m($s->result, true) }}</dd>
                    <dd class="mt-0.5 text-xs text-slate-500">
                        @if ($s->resultPct !== null){{ (str_starts_with($s->resultPct, '-') ? '' : '+').$s->resultPct }}% of what you brought in · @endif
                        P&amp;L, fees and funding together
                    </dd>
                </div>
                <div>
                    <dt class="text-xs font-medium uppercase tracking-wide text-slate-500">Balance today</dt>
                    <dd class="mt-1 font-mono text-xl font-semibold text-slate-900">{{ $m($s->balance) }}</dd>
                    <dd class="mt-0.5 text-xs text-slate-500">cash, without open trades' P&amp;L</dd>
                </div>
                <div>
                    <dt class="text-xs font-medium uppercase tracking-wide text-slate-500">Checked against the broker</dt>
                    @if ($statement->check === null)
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
                <p class="mt-4 text-xs text-slate-500">Includes {{ $m($s->other, true) }} of broker entries not sorted yet (shown as Other).</p>
            @endif
        </section>

        <section class="rounded-2xl border border-slate-200 bg-white">
            <div class="px-5 pt-5 sm:px-6">
                <h2 class="text-sm font-semibold text-slate-900">Month by month</h2>
                <p class="mt-0.5 text-xs text-slate-500">Result % is the month's result against what the month started with plus what you brought in during it. Start and brought in show on a wider screen.</p>
            </div>
            <div class="mt-3 overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead>
                        <tr class="border-b border-slate-200 text-left text-xs font-medium uppercase tracking-wide text-slate-500">
                            <th class="px-5 py-2.5 sm:px-6">Month</th>
                            <th class="hidden px-3 py-2.5 text-right sm:table-cell">Start</th>
                            <th class="hidden px-3 py-2.5 text-right sm:table-cell">Brought in</th>
                            <th class="px-3 py-2.5 text-right">Result</th>
                            <th class="px-3 py-2.5 text-right">%</th>
                            <th class="px-5 py-2.5 text-right sm:px-6">End</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 font-mono">
                        @foreach (array_reverse($statement->months) as $row)
                            <tr wire:key="m-{{ $row->month }}">
                                <td class="whitespace-nowrap px-5 py-2.5 font-sans text-slate-900 sm:px-6">{{ $row->label }}
                                    @if ($row->entries === 0)<span class="ml-1 text-xs text-slate-400">no trades</span>@endif</td>
                                <td class="hidden whitespace-nowrap px-3 py-2.5 text-right text-slate-600 sm:table-cell">{{ $m($row->opening) }}</td>
                                <td class="hidden whitespace-nowrap px-3 py-2.5 text-right text-slate-600 sm:table-cell">
                                    {{ bccomp($row->broughtIn, '0', 12) === 0 ? '—' : $m($row->broughtIn) }}
                                    @if (bccomp($row->takenOut, '0', 12) > 0)<span class="block text-xs text-slate-400">out {{ $m($row->takenOut) }}</span>@endif
                                </td>
                                <td class="whitespace-nowrap px-3 py-2.5 text-right {{ $tone($row->result) }}">{{ $m($row->result, true) }}</td>
                                <td class="whitespace-nowrap px-3 py-2.5 text-right {{ $tone($row->result) }}">{{ $row->resultPct === null ? '—' : (str_starts_with($row->resultPct, '-') ? '' : '+').$row->resultPct.'%' }}</td>
                                <td class="whitespace-nowrap px-5 py-2.5 text-right text-slate-900 sm:px-6">{{ $m($row->closing) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        <section class="rounded-2xl border border-slate-200 bg-white">
            <div class="px-5 pt-5 sm:px-6">
                <h2 class="text-sm font-semibold text-slate-900">Money in and out</h2>
            </div>
            @if ($statement->flows === [])
                <p class="px-5 py-4 text-sm text-slate-500 sm:px-6">No money moved in or out yet.</p>
            @else
                <ul class="mt-2 divide-y divide-slate-100">
                    @foreach (array_reverse($statement->flows) as $f)
                        <li class="flex items-center justify-between gap-4 px-5 py-2.5 text-sm sm:px-6">
                            <span class="text-slate-600">{{ $f->at->format('j M Y, H:i') }} · {{ $f->kind->label() }}</span>
                            <span class="font-mono {{ $tone($f->amount) }}">{{ $m($f->amount, true) }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    @endif
</div>
