{{-- Every trade of one test run ($r, its rows in $list), each with its Story. Opened with 'open-modal' run-trades-<id>.
     $listId and $listName: the same window for the version's paper or live trades (StageTrades). --}}
@php
    use App\Domain\PublicLab\Support\RuleDraftList;

    $r1 ??= fn ($v) => $v === null ? '—' : (($v > 0 ? '+' : ($v < 0 ? '−' : '')).number_format(abs((float) $v), 1));
    $listId = (string) ($listId ?? $r->id);
    $legged = (bool) array_filter(array_column($list, 'legs'));
@endphp
<x-modal name="run-trades-{{ $listId }}" maxWidth="2xl">
    <div class="flex items-center justify-between border-b border-slate-100 px-5 py-3">
        <h3 class="text-sm font-semibold text-slate-900">{{ RuleDraftList::marketName($r->market) }}{{ $legged ? ' '.lcfirst($list[0]['side']) : '' }} · {{ isset($listName) ? $listName : ($r->kind === \App\Domain\Strategy\Models\StrategyTestRun::EXAM ? 'version '.$r->version?->version_number.', exam days' : ($r->isOfficial() ? 'all data' : 'explore')) }} · {{ count($list) }} {{ \Illuminate\Support\Str::plural('trade', count($list)) }}</h3>
        <button type="button" x-on:click="$dispatch('close-modal', 'run-trades-{{ $listId }}')" class="rounded-lg px-2 py-1 text-sm text-slate-500 hover:bg-slate-50" aria-label="Close">✕</button>
    </div>
    <div class="max-h-[70vh] overflow-auto" x-data="{ only: '' }" x-on:trades-show.window="if (String($event.detail.run) === '{{ $listId }}') only = $event.detail.only">
        <div class="flex gap-2 px-4 py-2" role="group" aria-label="Which trades">
            @foreach (['' => 'All '.count($list), 'win' => 'Won '.count(array_filter($list, fn ($t) => ($t['r'] ?? $t['inr'] ?? 0) > 0)), 'loss' => 'Lost '.count(array_filter($list, fn ($t) => ($t['r'] ?? $t['inr'] ?? 0) < 0))] as $k => $label)
                <button type="button" x-on:click="only = '{{ $k }}'" x-bind:aria-pressed="only === '{{ $k }}'" x-bind:class="only === '{{ $k }}' ? 'bg-primary-50 text-primary-700' : 'text-slate-600 hover:bg-slate-50'" class="min-h-11 rounded-lg px-3 text-sm font-medium sm:min-h-9">{{ $label }}</button>
            @endforeach
        </div>
        <table class="w-full text-sm">
            <thead class="sticky top-0 bg-white text-left text-xs text-slate-500"><tr>
                <th class="whitespace-nowrap px-3 py-2 font-medium">#</th><th class="whitespace-nowrap px-3 py-2 font-medium">Entry (IST)</th>
                @unless ($legged)<th class="whitespace-nowrap px-3 py-2 font-medium">Side</th>@endunless<th class="whitespace-nowrap px-3 py-2 text-right font-medium">Net</th>
                <th class="whitespace-nowrap px-3 py-2 font-medium">{{ $legged ? 'Ended' : 'How it ended' }}</th>{{-- option legs have prices of their own, said below each trade --}}
                @unless ($legged)<th class="whitespace-nowrap px-3 py-2 text-right font-medium">Entry</th>
                <th class="whitespace-nowrap px-3 py-2 text-right font-medium">Stop</th><th class="whitespace-nowrap px-3 py-2 text-right font-medium">Exit</th>@endunless
            </tr></thead>
                @foreach ($list as $i => $t)
                    @php $v = $t['r'] ?? $t['inr'] ?? 0; @endphp
                <tbody wire:key="rt{{ $listId }}-{{ $i }}" class="border-t border-slate-100" x-show="only === '' || only === '{{ $v > 0 ? 'win' : ($v < 0 ? 'loss' : 'flat') }}'">
                    <tr>
                        <td class="px-3 py-2 font-mono tabular-nums text-slate-500">{{ $i + 1 }}</td>
                        <td class="whitespace-nowrap px-3 py-2 text-slate-700">@if ($t['story'])<a href="{{ $t['story']['path'] }}" @if ($t['story']['port']) data-port="{{ $t['story']['port'] }}" @endif target="_blank" rel="noopener" class="{{ $t['story']['port'] ? 'tg-viewer-link' : '' }} font-medium text-primary-600 hover:text-primary-700" title="Open this trade's Story on the chart">{{ $t['when'] }} ↗</a>@else{{ $t['when'] }}@endif</td>
                        @unless ($legged)<td class="px-3 py-2 text-slate-700">{{ $t['side'] }}</td>@endunless
                        <td class="whitespace-nowrap px-3 py-2 text-right font-mono tabular-nums {{ $v < 0 ? 'text-rose-600' : ($v > 0 ? 'text-emerald-600' : '') }}">{{ $t['r'] !== null ? $r1($t['r']) : ($v < 0 ? '−' : '+').'₹'.\App\Domain\StrategyCompiler\Blocks\IrRenderer::inr(abs(round($v))) }}</td>
                        <td class="{{ $legged ? '' : 'whitespace-nowrap' }} px-3 py-2 text-slate-700">{{ $t['ended'] }}</td>
                        @unless ($legged)
                        <td class="px-3 py-2 text-right font-mono tabular-nums">{{ $t['entry'] }}</td>
                        <td class="px-3 py-2 text-right font-mono tabular-nums">{{ $t['stop'] }}</td>
                        <td class="px-3 py-2 text-right font-mono tabular-nums">{{ $t['exit'] }}</td>
                        @endunless
                    </tr>
                    @if ($t['legs'] ?? [])<tr><td colspan="4" class="px-3 pb-2">@include('livewire.admin.partials.leg-lines', ['legs' => $t['legs']])</td></tr>@endif
                </tbody>
                @endforeach
        </table>
    </div>
    <p class="border-t border-slate-100 px-5 py-2 text-xs text-slate-500">After fees. Tap a trade's time to open its Story on the chart, step by step.</p>
</x-modal>
