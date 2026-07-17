<div class="mx-auto max-w-5xl px-4 py-6 sm:px-6 lg:px-8" @if ($status === 'live') wire:poll.60s @endif>
    @php
        $oi = function (?int $v) {
            if ($v === null) return '—';
            if ($v >= 100000) return number_format($v / 100000, 2) . 'L';
            if ($v >= 1000) return number_format($v / 1000, 1) . 'K';
            return (string) $v;
        };
        $n = fn (float $v) => rtrim(rtrim(number_format($v, 2, '.', ','), '0'), '.');
        $ist = fn ($c) => $c->timezone('Asia/Kolkata')->format('H:i');
        $age = function (int $m) {
            if ($m <= 0) return 'just set';
            $h = intdiv($m, 60); $mm = $m % 60;
            return ($h ? $h . 'h ' : '') . (($mm || ! $h) ? $mm . 'm' : '');
        };
        // Literal class strings so Tailwind v4's content scanner picks them up (interpolated
        // names like bg-{$c}-500 are invisible to it and would render colourless).
        $wallClass = [
            'put' => ['text' => 'text-blue-600 dark:text-blue-300', 'bar' => 'bg-blue-500'],
            'call' => ['text' => 'text-orange-600 dark:text-orange-300', 'bar' => 'bg-orange-500'],
        ];
    @endphp

    {{-- Header --}}
    <div class="mb-5 flex flex-wrap items-start justify-between gap-3">
        <div>
            <div class="flex flex-wrap items-center gap-2">
                <h1 class="text-xl font-semibold text-gray-900 dark:text-gray-100">Options Intelligence Analyst</h1>
                @if ($status === 'live')
                    <span class="inline-flex items-center gap-1 rounded-full bg-green-50 px-2 py-0.5 text-xs font-medium text-green-700 dark:bg-green-500/10 dark:text-green-300">
                        <span class="h-1.5 w-1.5 animate-pulse rounded-full bg-green-500"></span> Live · updates every minute
                    </span>
                @elseif ($status === 'closed')
                    <span class="inline-flex items-center rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-700 dark:bg-amber-500/10 dark:text-amber-300">Today · session closed</span>
                @else
                    <span class="inline-flex items-center rounded-full bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-500 dark:bg-gray-700 dark:text-gray-300">Replay</span>
                @endif
            </div>
            <p class="mt-1 max-w-2xl text-sm text-gray-500 dark:text-gray-400">
                Where the option structure stands right now — the box, where spot sits in it, and what moved.
                It reports structure as fact; the trade and the risk are yours.
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <select wire:model.live="underlying" class="rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100">
                @foreach ($underlyings as $u)
                    <option value="{{ $u }}">{{ $u }}</option>
                @endforeach
            </select>
            <input type="date" wire:model.live="date" class="rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100">
            <div wire:loading class="text-sm text-gray-400">Reading…</div>
        </div>
    </div>

    {{-- Expiry tabs --}}
    @if (! empty($expiries))
        <div class="mb-6 flex flex-wrap items-center gap-2">
            <span class="text-xs font-medium uppercase tracking-wide text-gray-400 dark:text-gray-500">Expiry</span>
            @php $selected = $result?->expiry; @endphp
            @foreach ($expiries as $e)
                <button type="button" wire:click="$set('expiry', '{{ $e['expiry'] }}')"
                    @class([
                        'rounded-lg border px-3 py-1.5 text-sm font-medium transition',
                        'border-amber-400 bg-amber-50 text-amber-700 dark:border-amber-500/50 dark:bg-amber-500/10 dark:text-amber-300' => $e['expiry'] === $selected,
                        'border-gray-200 text-gray-600 hover:border-gray-300 dark:border-gray-700 dark:text-gray-300 dark:hover:border-gray-600' => $e['expiry'] !== $selected,
                    ])>
                    {{ \Illuminate\Support\Carbon::parse($e['expiry'])->format('d M') }}
                </button>
            @endforeach
            @if (count($expiries) === 1)
                <span class="text-xs text-gray-400 dark:text-gray-500">(only the nearest expiry is captured)</span>
            @endif
        </div>
    @endif

    @if (! $current)
        <div class="rounded-lg border border-dashed border-gray-300 p-8 text-center text-sm text-gray-500 dark:border-gray-700 dark:text-gray-400">
            No captured minutes for {{ $result?->underlying ?? $underlying }} on this date.
        </div>
    @else
        {{-- ══ SINCE YOU LAST LOOKED (only when you've been away and something moved) ══ --}}
        @if (! empty($sinceUtterances))
            <div class="mb-5 rounded-xl border border-indigo-200 bg-indigo-50/60 p-4 dark:border-indigo-500/30 dark:bg-indigo-500/10">
                <div class="mb-2 flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-indigo-700 dark:text-indigo-300">
                    Since you last looked <span class="font-normal normal-case text-indigo-400 dark:text-indigo-300/70">· {{ $sinceAgo }}</span>
                </div>
                <ul class="space-y-1 text-sm text-gray-700 dark:text-gray-200">
                    @foreach (array_slice($sinceUtterances, -6) as $u)
                        <li class="flex gap-2">
                            <span class="tabular-nums text-indigo-400 dark:text-indigo-300/70">{{ $ist($u->at) }}</span>
                            <span>{{ $u->sentence }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif

        {{-- ══ TIER 1 · THE GLANCE ══ --}}

        {{-- Analyst's Take --}}
        <div class="mb-5 rounded-xl border border-gray-200 bg-white p-5 dark:border-gray-700 dark:bg-gray-800/50">
            <div class="mb-1.5 flex items-center justify-between">
                <span class="text-xs font-semibold uppercase tracking-wide text-gray-400 dark:text-gray-500">Analyst's Take</span>
                <span class="text-xs tabular-nums text-gray-400 dark:text-gray-500">
                    {{ $status === 'live' ? 'as of ' : '' }}{{ $ist($current->asOf) }} IST
                </span>
            </div>
            <p class="text-[15px] leading-relaxed text-gray-900 dark:text-gray-100">{{ $current->take }}</p>
        </div>

        <div class="mb-5 grid gap-5 md:grid-cols-5">
            {{-- Structure Map (the hero, to scale) --}}
            <div class="md:col-span-3 rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-800/50">
                <div class="mb-3 flex items-center justify-between">
                    <span class="text-xs font-semibold uppercase tracking-wide text-gray-400 dark:text-gray-500">Structure Map</span>
                    <div class="flex items-center gap-3 text-[10px] text-gray-400 dark:text-gray-500">
                        <span class="flex items-center gap-1"><span class="h-2 w-2 rounded-sm bg-blue-500"></span>Put</span>
                        <span class="flex items-center gap-1"><span class="h-2 w-2 rounded-sm bg-orange-500"></span>Call</span>
                        <span class="flex items-center gap-1"><span class="h-2 w-2 rounded-full bg-purple-500"></span>ATM</span>
                    </div>
                </div>
                <div class="relative h-80">
                    @foreach ($current->mapRows as $row)
                        @if ($row['kind'] === 'put' || $row['kind'] === 'call')
                            @php $cls = $wallClass[$row['kind']]; @endphp
                            <div class="absolute inset-x-0" style="top: {{ $row['topPct'] }}%">
                                <div class="flex -translate-y-1/2 items-center gap-2">
                                    <span class="w-16 shrink-0 text-right text-[11px] tabular-nums {{ $row['isLeader'] ? 'font-bold' : '' }} {{ $cls['text'] }}">{{ $row['label'] }}</span>
                                    <div class="relative h-3.5 flex-1">
                                        <div class="absolute inset-y-0 left-0 rounded-r-sm {{ $cls['bar'] }} {{ $row['isLeader'] ? '' : 'opacity-40' }}" style="width: {{ $row['lenPct'] }}%"></div>
                                    </div>
                                    <span class="w-12 shrink-0 text-[11px] tabular-nums {{ $cls['text'] }}">{{ $oi($row['oi']) }}</span>
                                </div>
                            </div>
                        @elseif ($row['kind'] === 'atm')
                            <div class="absolute inset-x-0 z-10" style="top: {{ $row['topPct'] }}%">
                                <div class="flex -translate-y-1/2 items-center">
                                    <span class="w-16 shrink-0"></span>
                                    <div class="h-0 flex-1 border-t border-dashed border-purple-400/70"></div>
                                    <span class="ml-1 rounded bg-purple-500 px-1.5 py-0.5 text-[10px] font-semibold text-white">ATM {{ $row['label'] }}</span>
                                    <span class="w-12 shrink-0"></span>
                                </div>
                            </div>
                        @elseif ($row['kind'] === 'spot')
                            <div class="absolute inset-x-0 z-20" style="top: {{ $row['topPct'] }}%">
                                <div class="flex -translate-y-1/2 items-center">
                                    <span class="w-16 shrink-0"></span>
                                    <div class="h-px flex-1 bg-gray-900 dark:bg-gray-100"></div>
                                    <span class="ml-1 rounded bg-gray-900 px-1.5 py-0.5 text-[10px] font-semibold text-white dark:bg-gray-100 dark:text-gray-900">SPOT {{ $row['label'] }}</span>
                                    <span class="w-12 shrink-0"></span>
                                </div>
                            </div>
                        @endif
                    @endforeach
                </div>
            </div>

            {{-- The Facts --}}
            <div class="md:col-span-2 rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-800/50">
                <span class="text-xs font-semibold uppercase tracking-wide text-gray-400 dark:text-gray-500">The Facts</span>
                <dl class="mt-3 space-y-3 text-sm">
                    @if ($current->hasRange())
                        <div>
                            <dt class="text-gray-500 dark:text-gray-400">Range</dt>
                            <dd class="font-medium text-gray-900 dark:text-gray-100">{{ $n($current->support['strike']) }} – {{ $n($current->resistance['strike']) }}
                                <span class="text-gray-400 dark:text-gray-500">· {{ number_format($current->rangeWidth) }} wide</span></dd>
                        </div>
                        @if ($current->positionPct !== null)
                            <div>
                                <dt class="mb-1 flex items-center justify-between text-gray-500 dark:text-gray-400">
                                    <span>Position in range</span><span class="tabular-nums">{{ round($current->positionPct) }}%</span>
                                </dt>
                                <dd class="relative h-2 rounded-full bg-gradient-to-r from-blue-400/40 to-orange-400/40">
                                    <span class="absolute top-1/2 h-3.5 w-1 -translate-y-1/2 rounded-full bg-gray-900 dark:bg-gray-100" style="left: {{ $current->positionPct }}%"></span>
                                </dd>
                            </div>
                        @endif
                    @endif
                    @if ($current->support)
                        <div class="flex items-baseline justify-between border-t border-gray-100 pt-2 dark:border-gray-700/50">
                            <dt class="text-blue-600 dark:text-blue-300">Support · {{ $n($current->support['strike']) }} PE</dt>
                            <dd class="text-right tabular-nums text-gray-700 dark:text-gray-200">{{ $oi($current->support['oi']) }}
                                @if ($current->supportMultiple)<span class="text-gray-400 dark:text-gray-500">· {{ $current->supportMultiple }}× next</span>@endif
                                @if ($current->supportDistance !== null)<div class="text-xs text-gray-400 dark:text-gray-500">{{ number_format(abs($current->supportDistance)) }} pts {{ $current->supportDistance >= 0 ? 'below spot' : 'above spot' }}</div>@endif
                            </dd>
                        </div>
                    @endif
                    @if ($current->resistance)
                        <div class="flex items-baseline justify-between">
                            <dt class="text-orange-600 dark:text-orange-300">Resistance · {{ $n($current->resistance['strike']) }} CE</dt>
                            <dd class="text-right tabular-nums text-gray-700 dark:text-gray-200">{{ $oi($current->resistance['oi']) }}
                                @if ($current->resistanceMultiple)<span class="text-gray-400 dark:text-gray-500">· {{ $current->resistanceMultiple }}× next</span>@endif
                                @if ($current->resistanceDistance !== null)<div class="text-xs text-gray-400 dark:text-gray-500">{{ number_format(abs($current->resistanceDistance)) }} pts {{ $current->resistanceDistance >= 0 ? 'above spot' : 'below spot' }}</div>@endif
                            </dd>
                        </div>
                    @endif
                </dl>
            </div>
        </div>

        {{-- Today in One Minute --}}
        <div class="mb-6 grid grid-cols-2 gap-3 sm:grid-cols-4">
            @foreach ([
                ['Support changed', $current->counters['support']],
                ['Resistance changed', $current->counters['resistance']],
                ['ATM shifted', $current->counters['atm']],
                ['Wall breaks', $current->counters['breaks']],
            ] as [$label, $val])
                <div class="rounded-xl border border-gray-200 bg-white px-4 py-3 text-center dark:border-gray-700 dark:bg-gray-800/50">
                    <div class="text-2xl font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $val }}</div>
                    <div class="text-[11px] uppercase tracking-wide text-gray-400 dark:text-gray-500">{{ $label }}</div>
                </div>
            @endforeach
        </div>

        {{-- ══ TIER 2 · LEAN IN ══ --}}
        <div class="mb-6 grid gap-5 md:grid-cols-2">
            {{-- Leadership history (migration trail) --}}
            <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-800/50">
                <span class="text-xs font-semibold uppercase tracking-wide text-gray-400 dark:text-gray-500">How the walls moved</span>
                <div class="mt-3 space-y-3 text-sm">
                    <div>
                        <div class="mb-1 text-xs text-orange-600 dark:text-orange-300">Resistance (call wall)</div>
                        <div class="flex flex-wrap items-center gap-1.5">
                            @foreach ($current->callLeadership as $i => $run)
                                @if ($i > 0)<span class="text-gray-300 dark:text-gray-600">→</span>@endif
                                <span class="rounded border border-orange-200 bg-orange-50 px-1.5 py-0.5 text-xs tabular-nums text-orange-700 dark:border-orange-500/30 dark:bg-orange-500/10 dark:text-orange-300">{{ $n($run['strike']) }}
                                    <span class="text-orange-400 dark:text-orange-300/60">{{ $ist($run['from']) }}</span></span>
                            @endforeach
                        </div>
                    </div>
                    <div>
                        <div class="mb-1 text-xs text-blue-600 dark:text-blue-300">Support (put wall)</div>
                        <div class="flex flex-wrap items-center gap-1.5">
                            @foreach ($current->putLeadership as $i => $run)
                                @if ($i > 0)<span class="text-gray-300 dark:text-gray-600">→</span>@endif
                                <span class="rounded border border-blue-200 bg-blue-50 px-1.5 py-0.5 text-xs tabular-nums text-blue-700 dark:border-blue-500/30 dark:bg-blue-500/10 dark:text-blue-300">{{ $n($run['strike']) }}
                                    <span class="text-blue-400 dark:text-blue-300/60">{{ $ist($run['from']) }}</span></span>
                            @endforeach
                        </div>
                    </div>
                </div>
            </div>

            {{-- Market state strip (factual magnitudes, no ratings) --}}
            <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-800/50">
                <span class="text-xs font-semibold uppercase tracking-wide text-gray-400 dark:text-gray-500">State</span>
                <dl class="mt-3 grid grid-cols-2 gap-x-4 gap-y-3 text-sm">
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">Ceiling</dt>
                        <dd class="font-medium text-gray-900 capitalize dark:text-gray-100">{{ $current->ceilingTrend === 'unchanged' ? 'held' : $current->ceilingTrend }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">Floor</dt>
                        <dd class="font-medium text-gray-900 capitalize dark:text-gray-100">{{ $current->floorTrend === 'unchanged' ? 'held' : $current->floorTrend }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">Support strength</dt>
                        <dd class="font-medium tabular-nums text-gray-900 dark:text-gray-100">{{ $current->supportMultiple ? $current->supportMultiple . '× next' : '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">Resistance strength</dt>
                        <dd class="font-medium tabular-nums text-gray-900 dark:text-gray-100">{{ $current->resistanceMultiple ? $current->resistanceMultiple . '× next' : '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">Changes today</dt>
                        <dd class="font-medium tabular-nums text-gray-900 dark:text-gray-100">{{ array_sum($current->counters) }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">Minutes watched</dt>
                        <dd class="font-medium tabular-nums text-gray-900 dark:text-gray-100">{{ $result->minutesObserved }}</dd>
                    </div>
                </dl>
            </div>
        </div>

        {{-- ══ TIER 3 · INVESTIGATE (progressive disclosure) ══ --}}
        <details class="mb-6 rounded-xl border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-800/50">
            <summary class="cursor-pointer px-4 py-3 text-sm font-medium text-gray-600 dark:text-gray-300">
                Evidence · {{ $result->spokenCount() }} observations
                <span class="text-gray-400 dark:text-gray-500">({{ $result->silentMinutes() }} silent minutes)</span>
            </summary>
            <div class="border-t border-gray-100 px-4 py-4 dark:border-gray-700/50">
                @if ($result->spokenCount() === 0)
                    <p class="text-sm text-gray-500 dark:text-gray-400">Nothing cleared the bar this session — the structure held. That is a valid day.</p>
                @else
                    <ol class="space-y-3">
                        @foreach ($result->utterances as $u)
                            <li class="flex gap-3">
                                <div class="w-12 shrink-0 pt-0.5 text-right text-xs font-medium tabular-nums text-gray-400 dark:text-gray-500">{{ $ist($u->at) }}</div>
                                <div class="min-w-0 flex-1 rounded-lg border border-gray-200 px-4 py-3 dark:border-gray-700">
                                    <p class="text-sm text-gray-900 dark:text-gray-100">{{ $u->sentence }}</p>
                                    @if (! empty($u->evidence))
                                        <div class="mt-1.5 flex flex-wrap gap-x-3 gap-y-1 text-xs text-gray-400 dark:text-gray-500">
                                            @foreach ($u->evidence as $fact)<span>{{ $fact }}</span>@endforeach
                                        </div>
                                    @endif
                                </div>
                            </li>
                        @endforeach
                    </ol>
                @endif
            </div>
        </details>

        {{-- Structure Age — parked at the bottom pending the placement discussion --}}
        <div class="rounded-xl border border-dashed border-gray-200 px-4 py-3 dark:border-gray-700">
            <span class="text-xs font-semibold uppercase tracking-wide text-gray-400 dark:text-gray-500">Structure Age</span>
            <div class="mt-2 flex flex-wrap gap-x-8 gap-y-1 text-sm">
                @if ($current->support)
                    <span class="text-gray-600 dark:text-gray-300">Support <span class="tabular-nums">{{ $n($current->support['strike']) }}</span> · held <span class="font-medium text-gray-900 dark:text-gray-100">{{ $age($current->supportAgeMinutes) }}</span></span>
                @endif
                @if ($current->resistance)
                    <span class="text-gray-600 dark:text-gray-300">Resistance <span class="tabular-nums">{{ $n($current->resistance['strike']) }}</span> · held <span class="font-medium text-gray-900 dark:text-gray-100">{{ $age($current->resistanceAgeMinutes) }}</span></span>
                @endif
            </div>
        </div>
    @endif
</div>
