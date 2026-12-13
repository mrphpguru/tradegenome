@php
    $card = 'overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm';
    $th = 'px-3 py-3 font-semibold first:pl-5 last:pr-5';
    $td = 'whitespace-nowrap px-3 py-3 tabular-nums first:pl-5 last:pr-5';
    $tone = ['Visitors' => 'accent', 'Page views' => 'default', 'Guesses' => 'default', 'Challenges played' => 'default', 'Shares' => 'success'];
@endphp

<div class="space-y-6">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <p class="text-xs font-semibold uppercase tracking-[0.18em] text-primary-600">Strategy Lab</p>
            <h1 class="mt-1 text-2xl font-semibold tracking-tight text-slate-900 sm:text-3xl">Visitor stats</h1>
            <p class="mt-1 max-w-xl text-sm text-slate-500">What visitors do on the public lab. Counts only: no names, addresses or accounts. Days are in IST.</p>
        </div>
        <div class="flex flex-wrap gap-2" role="tablist" aria-label="Period">
            @foreach ([7, 14, 30, 90] as $d)
                <button type="button" role="tab" aria-selected="{{ $days === $d ? 'true' : 'false' }}" wire:click="$set('days', {{ $d }})"
                        class="rounded-xl px-3.5 py-2 text-sm font-medium transition {{ $days === $d ? 'bg-primary-600 text-white' : 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-50' }}">{{ $d }} days</button>
            @endforeach
        </div>
    </div>

    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-5">
        @foreach (['Visitors', 'Page views', 'Guesses', 'Challenges played', 'Shares'] as $k)
            <x-stat-card :label="$k" :value="number_format($rows[$k]['total'])" :meta="'Last '.$days.' days'" :tone="$tone[$k]" />
        @endforeach
    </div>

    <section class="{{ $card }}">
        <div class="border-b border-slate-100 px-5 py-4">
            <h2 class="text-sm font-semibold text-slate-900">By day</h2>
            <p class="text-xs text-slate-500">Newest first. A dot means none that day.</p>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50/60 text-xs uppercase tracking-wider text-slate-500">
                    <tr>
                        <th class="{{ $th }} text-left">Day</th>
                        @foreach (array_keys($rows) as $k)<th class="{{ $th }} text-right">{{ $k }}</th>@endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 text-slate-900">
                    @foreach (array_reverse($dates, true) as $i => $d)
                        <tr class="transition hover:bg-slate-50/60">
                            <td class="{{ $td }} text-slate-500">{{ \Illuminate\Support\Carbon::parse($d)->format('D j M') }}</td>
                            @foreach ($rows as $r)
                                <td class="{{ $td }} text-right font-mono {{ $r['days'][$i] ? '' : 'text-slate-300' }}">{{ $r['days'][$i] ?: '·' }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
                <tfoot class="border-t border-slate-200 bg-slate-50/60 font-semibold text-slate-900">
                    <tr>
                        <td class="{{ $td }}">Total</td>
                        @foreach ($rows as $r)<td class="{{ $td }} text-right font-mono">{{ number_format($r['total']) }}</td>@endforeach
                    </tr>
                </tfoot>
            </table>
        </div>
    </section>

    <section class="{{ $card }}">
        <div class="border-b border-slate-100 px-5 py-4">
            <h2 class="text-sm font-semibold text-slate-900">Where visitors came from</h2>
            <p class="text-xs text-slate-500">Page views in the period from tagged links (the weekly posts tag every link). Untagged visits are not split.</p>
        </div>
        <ul class="grid grid-cols-2 divide-x divide-y divide-slate-100 sm:grid-cols-3 lg:grid-cols-6">
            @foreach ($sources as $src)
                <li class="px-5 py-4">
                    <p class="text-xs font-medium uppercase tracking-wider text-slate-500">{{ $src['label'] }}</p>
                    <p class="mt-1 text-2xl font-semibold tabular-nums {{ $src['views'] ? 'text-slate-900' : 'text-slate-300' }}">{{ number_format($src['views']) }}</p>
                </li>
            @endforeach
        </ul>
    </section>

    <section class="{{ $card }}">
        <div class="border-b border-slate-100 px-5 py-4">
            <h2 class="text-sm font-semibold text-slate-900">Most viewed pages</h2>
            <p class="text-xs text-slate-500">Views in the period; guesses and the crowd's hit rate are all time.</p>
        </div>
        @if (collect($top)->isEmpty())
            <x-empty-state title="No views counted yet" description="Pages appear here once visitors open them." />
        @else
            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-slate-50/60 text-xs uppercase tracking-wider text-slate-500">
                        <tr>
                            <th class="{{ $th }} text-left">Page</th>
                            <th class="{{ $th }} text-right">Views</th>
                            <th class="{{ $th }} text-right">Guesses</th>
                            <th class="{{ $th }} text-right">Crowd right</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 text-slate-900">
                        @foreach ($top as $t)
                            <tr class="transition hover:bg-slate-50/60">
                                <td class="px-5 py-3 font-semibold">{{ $t['name'] }}</td>
                                <td class="{{ $td }} text-right font-mono">{{ number_format($t['views']) }}</td>
                                <td class="{{ $td }} text-right font-mono {{ $t['guesses'] ? '' : 'text-slate-300' }}">{{ $t['guesses'] ?: '·' }}</td>
                                <td class="{{ $td }} text-right font-mono {{ $t['right'] !== null ? '' : 'text-slate-300' }}">{{ $t['right'] !== null ? $t['right'].' %' : '·' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <p class="text-xs text-slate-500">Link previews are WhatsApp, X, Telegram and similar apps fetching a shared link. Robots are not counted. Shares are the share buttons pressed.</p>
</div>
