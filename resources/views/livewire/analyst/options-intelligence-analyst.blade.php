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
            {{-- Leadership history (migration trail) — opens the full Capital Migration Heatmap --}}
            <button type="button" wire:click="openMigration"
                class="group w-full rounded-xl border border-gray-200 bg-white p-4 text-left transition hover:border-amber-300 hover:shadow-sm focus:outline-none focus-visible:ring-2 focus-visible:ring-amber-400 dark:border-gray-700 dark:bg-gray-800/50 dark:hover:border-amber-500/40">
                <span class="flex items-center justify-between">
                    <span class="text-xs font-semibold uppercase tracking-wide text-gray-400 dark:text-gray-500">How the walls moved</span>
                    <span class="inline-flex items-center gap-1 text-xs font-medium text-amber-600 opacity-0 transition group-hover:opacity-100 dark:text-amber-400">Capital migration
                        <svg viewBox="0 0 20 20" fill="none" class="h-3.5 w-3.5"><path d="M7 4l6 6-6 6" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </span>
                </span>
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
                <div class="mt-3 border-t border-dashed border-gray-100 pt-2 text-xs text-gray-400 dark:border-gray-700/60 dark:text-gray-500">
                    Only the #1 wall. <span class="font-medium text-amber-600 dark:text-amber-400">Click for the full top-5 capital migration →</span>
                </div>
            </button>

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
        {{-- ══ Capital Migration Heatmap (modal) ══ --}}
        @if ($showMigration && $migration)
            @php
                $spark = function (array $oiN, float $max) {
                    $W = 220; $H = 40; $pad = 4; $len = count($oiN);
                    if ($len < 2) return '';
                    $pts = [];
                    foreach ($oiN as $i => $v) {
                        if ($v === null) continue;
                        $x = $pad + $i * ($W - 2 * $pad) / ($len - 1);
                        $y = $H - $pad - ($max > 0 ? min(1, $v / $max) : 0) * ($H - 2 * $pad);
                        $pts[] = [round($x, 1), round($y, 1)];
                    }
                    if (count($pts) < 1) return '';
                    $line = ''; foreach ($pts as $k => $p) { $line .= ($k ? 'L' : 'M') . $p[0] . ' ' . $p[1] . ' '; }
                    $area = 'M' . $pts[0][0] . ' ' . ($H - $pad) . ' ' . $line . 'L' . end($pts)[0] . ' ' . ($H - $pad) . ' Z';
                    $e = end($pts);
                    return '<svg viewBox="0 0 ' . $W . ' ' . $H . '" preserveAspectRatio="none" class="block h-10 w-full">'
                        . '<path d="' . $area . '" fill="rgba(245,176,20,.16)"/>'
                        . '<path d="' . $line . '" fill="none" stroke="rgb(245,176,20)" stroke-width="2" stroke-linejoin="round" stroke-linecap="round"/>'
                        . '<circle cx="' . $e[0] . '" cy="' . $e[1] . '" r="3.2" fill="rgb(245,176,20)"/></svg>';
                };
                $sides = array_values(array_filter([$migration->call, $migration->put]));
                $ncols = count($migration->cols);
            @endphp

            <div x-data="{ side: '{{ $migration->call ? 'CE' : 'PE' }}', open: null, win: @js($migrationWindow) }"
                 x-on:keydown.escape.window="$wire.closeMigration()"
                 class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-black/50 p-3 backdrop-blur-sm sm:p-6"
                 wire:key="migration-modal">
                <div x-on:click="$wire.closeMigration()" class="fixed inset-0" aria-hidden="true"></div>

                {{-- Capped height with a scrolling body: the controls stay put and only the heatmap
                     moves, so the modal fits the screen instead of pushing the page. --}}
                <div class="relative my-2 flex max-h-[94vh] w-full max-w-5xl flex-col rounded-2xl border border-gray-200 bg-white shadow-2xl dark:border-gray-700 dark:bg-gray-900"
                     role="dialog" aria-modal="true" aria-label="Capital Migration Heatmap">

                    {{-- Header carries the controls. The band to the right of the title was dead
                         space; putting Timeline and the side switch there removes two full-width
                         rows and is most of the height saving. --}}
                    <div class="flex flex-none items-start justify-between gap-4 border-b border-gray-100 px-4 py-2.5 dark:border-gray-800">

                        {{-- identity --}}
                        <div class="flex min-w-0 items-start gap-2.5">
                            <span class="mt-0.5 h-6 w-6 flex-none rounded-lg" style="background:linear-gradient(135deg,rgba(245,176,20,.25),rgba(245,176,20,.9));box-shadow:inset 0 0 0 1px rgba(245,176,20,.4)"></span>
                            <div class="min-w-0">
                                <h2 class="text-sm font-semibold leading-tight text-gray-900 dark:text-gray-100">Capital Migration Heatmap</h2>
                                <p class="text-[11px] leading-tight text-gray-500 dark:text-gray-400">
                                    Where option writers are concentrating money — {{ $migration->underlying }}@if ($migration->expiry) · exp {{ \Illuminate\Support\Carbon::parse($migration->expiry)->format('d M') }}@endif · <span class="font-medium text-gray-700 dark:text-gray-300">{{ $migration->windowLabel ?: 'last hour' }}</span>
                                </p>
                            </div>
                        </div>

                        {{-- controls, in what used to be empty --}}
                        <div class="flex min-w-0 flex-1 flex-col items-end gap-1.5">

                            {{-- Timeline — recomputes the heatmap server-side --}}
                            <div class="flex flex-wrap items-center justify-end gap-1.5">
                                <span class="text-[10px] font-semibold uppercase tracking-wide text-gray-400 dark:text-gray-500">Timeline</span>
                                @foreach (['full' => 'Full Day', '120' => 'Last 2h', '60' => 'Last Hour', '30' => 'Last 30m', 'custom' => 'Custom'] as $val => $lbl)
                                    <button type="button"
                                        x-on:click="win = '{{ $val }}'; $wire.set('migrationWindow', '{{ $val }}')"
                                        :class="win === '{{ $val }}' ? 'bg-amber-500 text-amber-950' : 'border border-gray-200 text-gray-600 hover:border-gray-300 dark:border-gray-700 dark:text-gray-300 dark:hover:border-gray-600'"
                                        class="rounded-md px-2.5 py-1 text-xs font-semibold transition">{{ $lbl }}</button>
                                @endforeach
                                <span wire:loading.delay wire:target="migrationWindow,migrationFrom,migrationTo" class="text-xs text-amber-600 dark:text-amber-400">updating…</span>
                            </div>

                            {{-- side switch + price reference --}}
                            <div class="flex flex-wrap items-center justify-end gap-2">
                                @if ($status === 'live')
                                    <span class="inline-flex items-center gap-1 text-[11px] text-emerald-600 dark:text-emerald-400" title="rolls forward every minute while the market is open" x-show="win !== 'custom'">
                                        <span class="h-1.5 w-1.5 animate-pulse rounded-full bg-emerald-500"></span> rolling live
                                    </span>
                                @endif
                                @if ($migration->windowNote)
                                    <span class="text-[11px] italic text-gray-400 dark:text-gray-500">{{ $migration->windowNote }}</span>
                                @endif
                                @if ($migration->call && $migration->put)
                                    <div class="inline-flex rounded-lg border border-gray-200 bg-gray-50 p-0.5 dark:border-gray-700 dark:bg-gray-800">
                                        <button type="button" @click="side='CE'" :class="side==='CE' ? 'bg-white text-gray-900 shadow-sm dark:bg-gray-700 dark:text-white' : 'text-gray-500'" class="rounded-md px-2.5 py-1 text-xs font-semibold">CE · Resistance</button>
                                        <button type="button" @click="side='PE'" :class="side==='PE' ? 'bg-white text-gray-900 shadow-sm dark:bg-gray-700 dark:text-white' : 'text-gray-500'" class="rounded-md px-2.5 py-1 text-xs font-semibold">PE · Support</button>
                                    </div>
                                @endif
                                @if ($migration->hasData)
                                    <p class="flex flex-wrap gap-x-2.5 text-xs tabular-nums text-gray-600 dark:text-gray-300">
                                        <span>Future <span class="font-semibold text-gray-900 dark:text-gray-100">{{ $migration->future }}</span></span>
                                        <span class="text-gray-400 dark:text-gray-500">ATM {{ $migration->atm }}</span>
                                        <span class="text-gray-400 dark:text-gray-500" title="No separate cash-spot feed is captured; the future price is the price reference.">spot ≈ future</span>
                                    </p>
                                @endif
                            </div>

                            {{-- custom range only claims a line while it is being used --}}
                            <div x-show="win === 'custom'" x-cloak class="flex flex-wrap items-center justify-end gap-1.5 text-xs text-gray-500 dark:text-gray-400">
                                <input type="datetime-local" wire:model.live="migrationFrom" class="rounded border-gray-300 py-0.5 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100">
                                <span>→</span>
                                <input type="datetime-local" wire:model.live="migrationTo" class="rounded border-gray-300 py-0.5 text-xs dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100">
                                <span class="text-gray-400">IST · same day = intraday, across days = daily close</span>
                            </div>
                        </div>

                        <button type="button" wire:click="closeMigration" class="flex-none rounded-lg p-1.5 text-gray-400 hover:bg-gray-100 hover:text-gray-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-amber-400 dark:hover:bg-gray-800 dark:hover:text-gray-200" aria-label="Close">
                            <svg viewBox="0 0 20 20" class="h-5 w-5" fill="none"><path d="M5 5l10 10M15 5L5 15" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/></svg>
                        </button>
                    </div>

                    {{-- Only this scrolls. --}}
                    <div class="min-h-0 flex-1 overflow-y-auto">

                    @if (! $migration->hasData)
                        <div class="px-5 py-10 text-center text-sm text-gray-500 dark:text-gray-400">{{ $migration->emptyReason }}</div>
                    @else
                        @foreach ($sides as $s)
                            <div x-show="side==='{{ $s->sideCode }}'" x-cloak>
                                {{-- capital summary --}}
                                <div class="border-b border-gray-100 bg-gray-50/60 px-4 py-2.5 dark:border-gray-800 dark:bg-gray-800/30">
                                    <div class="mb-2 text-[10px] font-semibold uppercase tracking-[0.12em] text-gray-400 dark:text-gray-500">Capital summary — {{ $s->sideLabel }}</div>
                                    <div class="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-5">
                                        {{-- build --}}
                                        <div class="relative overflow-hidden rounded-xl border border-emerald-200 bg-white px-2.5 py-2 dark:border-emerald-500/30 dark:bg-gray-900">
                                            <span class="absolute inset-y-0 left-0 w-0.5 bg-emerald-500"></span>
                                            <div class="text-[10px] font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Largest Build</div>
                                            <div class="mt-1 text-lg font-bold tabular-nums text-gray-900 dark:text-gray-100">{{ $s->summary['build']['strike'] ?? '—' }} <span class="text-xs font-semibold text-gray-400">{{ $s->sideCode }}</span></div>
                                            <div class="text-sm font-semibold tabular-nums text-emerald-600 dark:text-emerald-400">{{ $s->summary['build']['delta'] ?? '—' }}</div>
                                        </div>
                                        {{-- unwind --}}
                                        <div class="relative overflow-hidden rounded-xl border border-rose-200 bg-white px-2.5 py-2 dark:border-rose-500/30 dark:bg-gray-900">
                                            <span class="absolute inset-y-0 left-0 w-0.5 bg-rose-500"></span>
                                            <div class="text-[10px] font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Largest Unwind</div>
                                            <div class="mt-1 text-lg font-bold tabular-nums text-gray-900 dark:text-gray-100">{{ $s->summary['unwind']['strike'] ?? '—' }} <span class="text-xs font-semibold text-gray-400">{{ $s->sideCode }}</span></div>
                                            <div class="text-sm font-semibold tabular-nums text-rose-600 dark:text-rose-400">{{ $s->summary['unwind']['delta'] ?? '—' }}</div>
                                        </div>
                                        {{-- destination --}}
                                        <div class="relative overflow-hidden rounded-xl border border-amber-200 bg-white px-2.5 py-2 dark:border-amber-500/30 dark:bg-gray-900">
                                            <span class="absolute inset-y-0 left-0 w-0.5 bg-amber-500"></span>
                                            <div class="text-[10px] font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Current Destination</div>
                                            <div class="mt-1 text-lg font-bold tabular-nums text-amber-600 dark:text-amber-400">{{ $s->summary['dest']['strike'] ?? '—' }} <span class="text-xs font-semibold text-gray-400">{{ $s->sideCode }}</span></div>
                                            <div class="text-xs text-gray-500 dark:text-gray-400">{{ $s->summary['dest']['note'] ?? '' }}</div>
                                        </div>
                                        {{-- dominant movement --}}
                                        <div class="rounded-xl border border-gray-200 bg-white px-2.5 py-2 dark:border-gray-700 dark:bg-gray-900">
                                            <div class="text-[10px] font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Dominant Movement</div>
                                            @if ($s->summary['move'])
                                                <div class="mt-1.5 flex items-center gap-2 text-base font-bold tabular-nums">
                                                    <span class="text-rose-600 dark:text-rose-400">{{ $s->summary['move']['from'] }}</span>
                                                    <span class="relative inline-block h-0.5 w-6 rounded" style="background:linear-gradient(90deg,#f43f5e,#f5b301)"><span class="mig-flow"></span></span>
                                                    <span class="text-amber-600 dark:text-amber-400">{{ $s->summary['move']['to'] }}</span>
                                                </div>
                                                <div class="text-xs text-gray-500 dark:text-gray-400">writers rotating capital</div>
                                            @else
                                                <div class="mt-1 text-lg font-bold text-gray-400">—</div>
                                            @endif
                                        </div>
                                        {{-- speed --}}
                                        <div class="col-span-2 rounded-xl border border-gray-200 bg-white px-2.5 py-2 sm:col-span-1 dark:border-gray-700 dark:bg-gray-900">
                                            <div class="text-[10px] font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Movement Speed</div>
                                            <div class="mt-1 flex items-center gap-2 text-lg font-bold text-gray-900 dark:text-gray-100">
                                                {{ $s->summary['speed']['label'] }}
                                                <span class="flex gap-0.5">
                                                    @for ($b = 1; $b <= 3; $b++)
                                                        <span class="inline-block h-3 w-[3px] rounded-sm {{ $b <= $s->summary['speed']['level'] ? 'bg-amber-500' : 'bg-gray-200 dark:bg-gray-700' }}"></span>
                                                    @endfor
                                                </span>
                                            </div>
                                            <div class="text-xs text-gray-500 dark:text-gray-400">{{ $s->summary['speed']['note'] }}</div>
                                        </div>
                                    </div>
                                </div>

                                <p class="px-4 pt-2 text-[11px] text-gray-400 dark:text-gray-500">Amber = where capital sits · gold ring = the leader walking across time · click a strike for its drill-down.</p>

                                {{-- heatmap --}}
                                <div class="overflow-x-auto px-3 pb-2">
                                    <table class="w-full min-w-[760px] border-separate" style="border-spacing:0">
                                        <thead>
                                            <tr class="text-[10px] uppercase tracking-wide text-gray-400 dark:text-gray-500">
                                                <th class="px-2 pb-2 pt-3 text-center font-semibold">Rank</th>
                                                <th class="px-2 pb-2 pt-3 text-left font-semibold">Strike</th>
                                                <th class="px-2 pb-2 pt-3 text-right font-semibold" title="strike distance from the future price">Dist</th>
                                                <th class="px-2 pb-2 pt-3 text-right font-semibold">OI</th>
                                                <th class="px-2 pb-2 pt-3 text-right font-semibold">Δ OI</th>
                                                <th class="px-2 pb-2 pt-3 text-right font-semibold">Δ Rank</th>
                                                <th class="px-2 pb-2 pt-3 text-right font-semibold">Since</th>
                                                @foreach ($migration->cols as $col)
                                                    <th class="px-1 pb-2 pt-3 text-center font-semibold {{ $col['isNow'] ? 'text-emerald-600 dark:text-emerald-400' : '' }}">{{ ($col['isNow'] && $migration->mode === 'intraday') ? 'Now' : $col['label'] }}</th>
                                                @endforeach
                                            </tr>
                                            {{-- future-price track across the same checkpoints --}}
                                            <tr class="text-[10px] tabular-nums text-gray-400 dark:text-gray-500">
                                                <td colspan="7" class="px-2 pb-2 text-right font-medium uppercase tracking-wide">Future →</td>
                                                @foreach ($migration->priceTrack as $pi => $p)
                                                    <td class="px-1 pb-2 text-center {{ ($migration->cols[$pi]['isNow'] ?? false) ? 'font-semibold text-gray-700 dark:text-gray-200' : '' }}">{{ $p['future'] }}</td>
                                                @endforeach
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($s->rows as $ri => $row)
                                                @php $rowKey = $s->sideCode.'-'.$ri; @endphp
                                                <tr class="cursor-pointer border-t border-gray-100 hover:bg-amber-50/40 dark:border-gray-800 dark:hover:bg-amber-500/5"
                                                    @click="open = open==='{{ $rowKey }}' ? null : '{{ $rowKey }}'" tabindex="0"
                                                    @keydown.enter.prevent="open = open==='{{ $rowKey }}' ? null : '{{ $rowKey }}'">
                                                    <td class="py-2 text-center">
                                                        <span class="inline-flex h-5 min-w-[20px] items-center justify-center rounded-md px-1 text-xs font-bold tabular-nums {{ $row->rank === 1 ? 'bg-amber-500 text-amber-950' : 'border border-gray-200 bg-gray-50 text-gray-700 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200' }}">{{ $row->rankDisplay }}</span>
                                                        <div class="mt-0.5 text-[9px] leading-none tabular-nums text-gray-400 dark:text-gray-500" title="held current rank">{{ $row->rankHeld }}</div>
                                                    </td>
                                                    <td class="whitespace-nowrap py-2 pl-2">
                                                        <span class="text-[15px] font-bold tabular-nums text-gray-900 dark:text-gray-100">{{ $row->strike }}</span>
                                                        <span class="ml-0.5 text-[10px] font-semibold text-gray-400">{{ $s->sideCode }}</span>
                                                        @if ($row->tag === 'dest')<span class="ml-1.5 rounded bg-amber-500 px-1.5 py-0.5 text-[9px] font-bold uppercase text-amber-950">Dest</span>
                                                        @elseif ($row->tag === 'left')<span class="ml-1.5 rounded bg-rose-100 px-1.5 py-0.5 text-[9px] font-bold uppercase text-rose-600 dark:bg-rose-500/15 dark:text-rose-400">Left</span>
                                                        @elseif ($row->tag === 'new')<span class="ml-1.5 rounded bg-amber-100 px-1.5 py-0.5 text-[9px] font-bold uppercase text-amber-700 dark:bg-amber-500/15 dark:text-amber-400">New</span>@endif
                                                    </td>
                                                    <td class="whitespace-nowrap py-2 pr-2 text-right">
                                                        <div class="text-xs font-semibold tabular-nums {{ $row->nearMoney ? 'text-amber-600 dark:text-amber-400' : 'text-gray-700 dark:text-gray-300' }}">{{ $row->distance }}</div>
                                                        @if ($row->distanceSteps)<div class="text-[9px] leading-none tabular-nums text-gray-400 dark:text-gray-500">{{ $row->distanceSteps }}</div>@endif
                                                    </td>
                                                    <td class="whitespace-nowrap py-2 pr-2 text-right text-sm font-semibold tabular-nums text-gray-800 dark:text-gray-200">{{ $row->oi }}</td>
                                                    <td class="py-2 pr-2 text-right">
                                                        <span class="rounded px-1.5 py-0.5 text-xs font-bold tabular-nums
                                                            @class([
                                                                'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-400' => $row->dcls === 'g',
                                                                'bg-rose-100 text-rose-700 dark:bg-rose-500/15 dark:text-rose-400' => $row->dcls === 'r',
                                                                'bg-amber-100 text-amber-700 dark:bg-amber-500/15 dark:text-amber-400' => $row->dcls === 'n',
                                                                'bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400' => $row->dcls === 'flat',
                                                            ])">{{ $row->doi }}</span>
                                                    </td>
                                                    <td class="py-2 pr-2 text-right text-xs font-bold tabular-nums">
                                                        @if ($row->drankKind === 'new')<span class="text-amber-600 dark:text-amber-400">NEW</span>
                                                        @elseif ($row->drankKind === 'up')<span class="text-emerald-600 dark:text-emerald-400">▲ {{ $row->drankN }}</span>
                                                        @elseif ($row->drankKind === 'down')<span class="text-rose-600 dark:text-rose-400">▼ {{ $row->drankN ?? 'out' }}</span>
                                                        @else<span class="text-gray-400">—</span>@endif
                                                    </td>
                                                    <td class="whitespace-nowrap py-2 pr-3 text-right text-xs tabular-nums {{ $row->sinceFresh ? 'font-semibold text-amber-600 dark:text-amber-400' : 'text-gray-500 dark:text-gray-400' }}">{{ $row->since }}</td>

                                                    @foreach ($row->cells as $cell)
                                                        <td class="p-0.5 text-center align-middle">
                                                            @if ($cell['v'] === null)
                                                                <div class="mx-auto flex h-8 w-14 items-center justify-center rounded-md border border-dashed border-gray-200 text-xs text-gray-300 dark:border-gray-700 dark:text-gray-600">·</div>
                                                            @else
                                                                <div class="relative mx-auto flex h-8 w-14 items-center justify-center rounded-md text-xs font-semibold tabular-nums {{ $cell['hot'] ? 'text-amber-950' : 'text-gray-700 dark:text-gray-200' }} {{ $cell['lead'] ? 'ring-2 ring-amber-400 dark:ring-amber-300' : '' }}"
                                                                     style="background-color:rgba(245,176,20,{{ $cell['alpha'] }})"
                                                                     title="{{ $row->strike }} {{ $s->sideCode }} · {{ $cell['v'] }}{{ $migration->oiUnit }}">
                                                                    @if ($cell['lead'])<span class="absolute -top-2 left-1/2 -translate-x-1/2 text-[8px] font-bold uppercase leading-none text-amber-600 dark:text-amber-300">lead</span>@endif
                                                                    {{ $cell['label'] }}
                                                                </div>
                                                            @endif
                                                        </td>
                                                    @endforeach
                                                </tr>

                                                {{-- drill-down --}}
                                                <tr x-show="open==='{{ $rowKey }}'" x-cloak>
                                                    <td colspan="{{ 7 + $ncols }}" class="border-t border-gray-100 bg-gray-50 px-4 py-4 dark:border-gray-800 dark:bg-gray-800/50">
                                                        <div class="grid gap-4 lg:grid-cols-3">
                                                            <div>
                                                                <h4 class="mb-2 text-[10px] font-semibold uppercase tracking-wide text-gray-400 dark:text-gray-500">OI every checkpoint</h4>
                                                                {!! $spark($row->oiN, $s->max) !!}
                                                                <div class="mt-1.5 flex text-center">
                                                                    @foreach ($migration->cols as $ci => $col)
                                                                        <div class="flex-1">
                                                                            <div class="text-[9px] text-gray-400">{{ ($col['isNow'] && $migration->mode === 'intraday') ? 'Now' : $col['label'] }}</div>
                                                                            <div class="text-[11px] font-semibold tabular-nums text-gray-700 dark:text-gray-300">{{ $row->oiN[$ci] === null ? '·' : number_format($row->oiN[$ci], $migration->oiUnit === '' ? 0 : 1).$migration->oiUnit }}</div>
                                                                        </div>
                                                                    @endforeach
                                                                </div>
                                                            </div>
                                                            <div>
                                                                <h4 class="mb-2 text-[10px] font-semibold uppercase tracking-wide text-gray-400 dark:text-gray-500">Rank history &amp; leadership</h4>
                                                                <div class="flex flex-wrap items-center gap-1.5">
                                                                    @foreach ($row->ranks as $ci => $rk)
                                                                        @if ($ci > 0)<span class="text-xs text-gray-300 dark:text-gray-600">›</span>@endif
                                                                        <span class="inline-flex h-6 w-6 items-center justify-center rounded-md text-xs font-bold tabular-nums {{ $rk === 1 ? 'bg-amber-500 text-amber-950' : ($rk === null ? 'border border-gray-200 text-gray-300 dark:border-gray-700 dark:text-gray-600' : 'border border-gray-200 bg-white text-gray-700 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200') }}">{{ $rk ?? '–' }}</span>
                                                                    @endforeach
                                                                </div>
                                                                <p class="mt-2.5 text-sm text-gray-600 dark:text-gray-300">{!! $row->lead !!}</p>
                                                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Held current rank <span class="font-semibold text-gray-700 dark:text-gray-200">{{ $row->rankHeld }}</span> · <span class="tabular-nums">{{ $row->distance }}</span> from future{{ $row->distanceSteps ? ' ('.$row->distanceSteps.')' : '' }}</p>
                                                            </div>
                                                            <div>
                                                                <h4 class="mb-2 text-[10px] font-semibold uppercase tracking-wide text-gray-400 dark:text-gray-500">Nearby strike interactions</h4>
                                                                <p class="text-sm text-gray-600 dark:text-gray-300">{!! $row->infer !!}</p>
                                                                <p class="mt-2 border-l-2 border-gray-200 pl-2 text-xs text-gray-400 dark:border-gray-700 dark:text-gray-500">Flow is matched loss↔gain, not a proven transfer.</p>
                                                            </div>
                                                        </div>
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        @endforeach

                        {{-- legend / provenance --}}
                        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-gray-100 px-5 py-3 text-[11px] text-gray-500 dark:border-gray-800 dark:text-gray-400">
                            <div class="flex flex-wrap items-center gap-4">
                                <span class="flex items-center gap-2">OI <span class="inline-block h-3 w-24 rounded" style="background:linear-gradient(90deg,rgba(245,176,20,.08),rgba(245,176,20,.55),rgba(245,176,20,1))"></span> low → high</span>
                                <span class="flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-sm bg-emerald-500"></span> build</span>
                                <span class="flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-sm bg-rose-500"></span> unwind</span>
                                <span class="flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-sm bg-amber-500"></span> destination</span>
                            </div>
                            <div class="text-[10px] text-gray-400 dark:text-gray-500">Derived on read from captured 1-min snapshots · flows marked <span class="text-amber-600 dark:text-amber-400">inferred</span> are matched loss↔gain, not proven transfers.</div>
                        </div>
                    @endif

                    </div>{{-- /scroll body --}}
                </div>
            </div>

            <style>
                [x-cloak] { display:none !important; }
                .mig-flow { position:absolute; top:-2px; left:0; height:6px; width:6px; border-radius:9999px; background:#f5b301; box-shadow:0 0 6px #f5b301; animation:mig-flow 2.4s linear infinite; }
                @keyframes mig-flow { 0%{left:0;opacity:0} 12%{opacity:1} 88%{opacity:1} 100%{left:1.4rem;opacity:0} }
                @media (prefers-reduced-motion: reduce) { .mig-flow { animation:none; left:0.7rem; } }
            </style>
        @endif
    @endif
</div>
