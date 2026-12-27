{{-- One strategy, all its versions (mockup 128, owner 26 Dec 2026): $family from VersionScreen. A tap on a version opens it; everything below follows. --}}
@php
    use App\Domain\PublicLab\Support\RuleDraftList;
    use App\Domain\PublicLab\Support\VersionScreen;
    use App\Domain\Strategy\Support\VersionComparison;

    $c = $family['compare'];
    [$n, $b, $me, $old] = [$family['n'], $family['base'], $family['this'], $family['before']];
    $unit = $c['unit'] ?? '₹';
    $m = fn ($v, $signed = true) => RuleDraftList::money($v === null ? null : (float) $v, $unit, $signed);
    $chart = $c ? VersionScreen::chart($c, $n) : null;
    $title = 'text-sm font-semibold text-slate-900';
    $rowCls = 'grid grid-cols-[minmax(0,1fr)_auto] items-baseline gap-x-3 text-sm';
    $words = [2 => 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten'];
    $say = fn (int $k) => $words[$k] ?? $k;
    $count = count($family['versions']);
    $month = fn ($x) => VersionComparison::day($x.'-01', 'M');
@endphp
<section aria-label="All versions" class="space-y-3" @if ($family['effects']['wait'] ?? false) wire:poll.3s @endif>
    <p class="text-base font-medium leading-snug text-pretty text-slate-900">{{ $family['verdict'] }}</p>

    <div class="{{ $card }}">
        @if ($chart)
            <div class="flex pt-3 pr-2 pl-3">
                <svg viewBox="0 0 100 100" preserveAspectRatio="none" class="h-44 min-w-0 flex-1 overflow-visible @4xl:h-60" fill="none" role="img" aria-label="Running total of each version, {{ VersionComparison::day($c['from']) }} to {{ VersionComparison::day($c['to']) }}">
                    <path d="M0 {{ $chart['zero'] }}H100" stroke="var(--tg-ink-3)" stroke-dasharray="2 3" vector-effect="non-scaling-stroke"/>
                    @foreach ($chart['lines'] as $k => $path)
                        @continue($k === $n)
                        <path d="{{ $path }}" stroke="var(--tg-ink-3)" stroke-opacity="0.45" stroke-width="1.5" stroke-linejoin="round" vector-effect="non-scaling-stroke"/>
                    @endforeach
                    @isset ($chart['lines'][$n])<path d="{{ $chart['lines'][$n] }}" stroke="var(--tg-accent)" stroke-width="2.5" stroke-linejoin="round" vector-effect="non-scaling-stroke"/>@endisset
                </svg>
                <div class="relative w-8 shrink-0 font-mono text-xs" aria-hidden="true">
                    @foreach ($chart['names'] as $k => $at)<span class="absolute left-1.5 -translate-y-1/2 {{ $k === $n ? 'font-semibold text-slate-900' : 'text-slate-500' }}" style="top: {{ $at }}%">v{{ $k }}</span>@endforeach
                </div>
            </div>
            <p class="flex justify-between gap-2 py-1.5 pr-10 pl-3 text-xs text-slate-500"><span>{{ VersionComparison::day($c['from']) }}</span><span>the dotted line is {{ $unit === 'R' ? '0 R' : $unit.'0' }}</span><span>{{ VersionComparison::day($c['to']) }}</span></p>
        @endif
        <div class="grid {{ [2 => 'grid-cols-2', 3 => 'grid-cols-3', 5 => 'grid-cols-4 @4xl:grid-cols-5'][$count] ?? 'grid-cols-4' }} gap-px bg-slate-200 {{ $chart ? 'border-t border-slate-200' : '' }}" role="group" aria-label="Versions">
            @foreach ($family['versions'] as $v)
                @php $on = $v['n'] === $n; @endphp
                <button type="button" wire:click="version({{ $v['id'] }})" wire:key="ver-{{ $v['id'] }}" aria-pressed="{{ $on ? 'true' : 'false' }}"
                        class="min-h-17 border-t-3 px-0.5 py-1.5 text-center text-xs leading-snug transition {{ $on ? 'border-primary-600 bg-primary-50' : 'border-transparent bg-white hover:bg-slate-50' }}">
                    <b class="block text-sm font-semibold text-slate-900">Version {{ $v['n'] }}</b>
                    @if ($v['net'] !== null)<span class="block font-mono text-[0.8125rem] tabular-nums @4xl:text-base {{ $tone($v['net']) }}">{{ $m($v['net']) }}</span>@endif
                    <span class="block text-slate-500">{{ $v['says'] }}</span>
                </button>
            @endforeach
        </div>
    </div>

    <div class="grid grid-cols-1 items-start gap-3 @4xl:grid-cols-2">
        <div class="{{ $card }} p-3.5">
            <h2 class="{{ $title }}">{{ $b === null ? 'What it does' : 'What you changed from version '.$b }}</h2>
            <dl class="mt-2 space-y-2">
                @foreach ($family['does'] as $l)
                    <div class="text-sm"><dt class="text-slate-500">{{ $l['label'] }}</dt><dd class="text-slate-900">{{ $l['text'] }}</dd></div>
                @endforeach
                @foreach ($family['changes'] as $x)
                    @php $long = mb_strlen($x['old'].$x['new']) > 34; @endphp
                    <div class="{{ $long ? 'text-sm' : $rowCls }}"><dt class="text-slate-600">{{ $x['label'] }}</dt><dd class="{{ $long ? '' : 'text-right' }} text-slate-900">@if ($x['old'] !== '' && $x['old'] !== 'none')<s class="mr-1 text-slate-500">{{ $x['old'] }}</s> @endif<b class="font-semibold">{{ $x['new'] }}</b></dd></div>
                @endforeach
            </dl>
            @if ($b !== null && $family['changes'] === [])<p class="mt-2 text-sm text-slate-600">Only its name. The rule is the same.</p>@endif
            @if ($e = $family['effects'])
                <h3 class="{{ $title }} mt-4">What each change did on its own</h3>
                @if ($e['wait'])
                    <p class="mt-2 text-sm text-slate-600" role="status">Testing each change on its own. {{ $e['done'] }} of {{ $e['all'] }} done.</p>
                @endif
                @if ($e['rows'])
                    <dl class="mt-2 space-y-2">
                        @foreach ($e['rows'] as $x)<div class="{{ $rowCls }}"><dt class="text-slate-600">{{ $x['label'] }}</dt><dd class="font-mono tabular-nums {{ $tone($x['net']) }}">{{ $m($x['net']) }}</dd></div>@endforeach
                    </dl>
                    <p class="mt-3 text-sm text-pretty text-slate-600">Each line is version {{ $b }} with only that one change, against version {{ $b }}. They don’t add up to the total, because the changes affect each other.</p>
                @endif
                @if ($e['ask'])
                    <p class="mt-2 text-sm text-pretty text-slate-600">{{ $e['rows'] ? 'One of these tests failed.' : $say(count($family['changes'])).' changes at once. The total can’t tell you which one did it.' }}</p>
                    <button type="button" wire:click="measure" wire:loading.attr="disabled" class="{{ $btn }} mt-2">Measure each change</button>
                @endif
            @endif
        </div>

        @if ($me)
            <div class="{{ $card }} p-3.5">
                <h2 class="{{ $title }}">@if ($old)@php $diff = $me['net'] - $old['net']; @endphp Against version {{ $b }}: {{ $diff >= 0 ? 'better' : 'worse' }} by <span class="font-mono tabular-nums">{{ $m(abs($diff), false) }}</span>@else Month by month @endif</h2>
                @php
                    $bars = array_merge($me['months'], $old['months'] ?? [], [0]);
                    [$lo, $hi] = [min($bars), max($bars)];
                    $span = max($hi - $lo, 1e-9);
                    $z = -$lo / $span * 100;
                    $bar = fn ($v) => 'left: '.round($v < 0 ? $z - abs($v) / $span * 100 : $z, 2).'%; width: '.round(abs($v) / $span * 100, 2).'%';
                @endphp
                @if ($old)<p class="mt-2 flex gap-4 text-xs text-slate-600"><span><i class="mr-1.5 inline-block h-1.5 w-3 rounded-sm bg-slate-400"></i>version {{ $b }}</span><span><i class="mr-1.5 inline-block h-1.5 w-3 rounded-sm bg-primary-600"></i>version {{ $n }}</span></p>@endif
                <div class="mt-2 grid grid-cols-[2rem_minmax(0,1fr)_auto] items-center gap-x-2.5 gap-y-1.5 text-xs">
                    @foreach ($c['months'] as $i => $mo)
                        <span class="text-slate-600">{{ $month($mo) }}</span>
                        <span class="relative h-5" aria-hidden="true"><i class="absolute -inset-y-1 border-l border-slate-300" style="left: {{ round($z, 2) }}%"></i>@if ($old)<i class="absolute top-0.5 h-1.5 rounded-sm bg-slate-400" style="{{ $bar($old['months'][$i]) }}"></i>@endif<i class="absolute {{ $old ? 'top-3' : 'top-2' }} h-1.5 rounded-sm bg-primary-600" style="{{ $bar($me['months'][$i]) }}"></i></span>
                        <span class="text-right font-mono tabular-nums {{ $tone($me['months'][$i]) }}">{{ $m($me['months'][$i]) }}</span>
                    @endforeach
                </div>
                <dl class="mt-3.5 space-y-2">
                    @foreach (array_filter([
                        ['Trades won', fn ($v) => $v['won'] === null ? '—' : $v['won'].'%'],
                        ['Average win', fn ($v) => $m($v['avg_win'], false)],
                        ['Average loss', fn ($v) => $m($v['avg_loss'], false)],
                        $c['limit'] ? [$c['limit'], fn ($v) => (string) $v['limited']] : null,
                    ]) as [$label, $f])
                        <div class="{{ $rowCls }}"><dt class="text-slate-600">{{ $label }}</dt><dd class="font-mono tabular-nums text-slate-900">@if ($old && $f($old) !== $f($me))<s class="mr-1 text-slate-500">{{ $f($old) }}</s> @endif{{ $f($me) }}@if ($label === $c['limit']) of {{ $me['trades'] }}@endif</dd></div>
                    @endforeach
                </dl>
            </div>
        @elseif ($family['state'] === 'testing now' && ($waiting = $runs->last(fn ($r) => in_array($r->status->value, ['queued', 'running'], true))))
            <div class="{{ $card }}"><x-tg.test-wait :run="$waiting" :market="RuleDraftList::marketName($waiting->market)" :name="$version->ir['name'] ?? ''" wire:key="wait-{{ $waiting->id }}" /></div>
        @else
            <div class="{{ $card }} p-3.5 text-sm text-slate-600">{{ $family['state'] === 'tested' ? 'Version '.$n.' can’t be compared yet.' : ($family['state'] === 'test failed' ? 'The backtest of version '.$n.' failed. Run it again to compare it.' : 'Version '.$n.' isn’t tested yet. Run its backtest to compare it.') }}</div>
        @endif
    </div>

    @if ($c)
        <details class="{{ $fold }}" wire:ignore.self>
            <summary class="{{ $foldHead }}"><span>{{ $count === 2 ? 'Both' : 'All '.lcfirst($say($count)) }} side by side</span>{!! $chev !!}</summary>
            <div class="overflow-x-auto border-t border-slate-200">
                <table class="w-full table-fixed text-xs @4xl:text-sm" style="min-width: {{ count($c['versions']) * 5 }}rem">
                    <thead><tr class="text-slate-500">@foreach ($c['versions'] as $k => $v)<th scope="col" class="px-2 pt-2 text-right font-medium">v{{ $k }}</th>@endforeach</tr></thead>
                    @foreach (array_filter([
                        ['Total after costs', 'net'], ['Trades won', 'won'], ['Average win', 'avg_win'], ['Average loss', 'avg_loss'], ['Worst dip', 'dip'],
                        $c['big_days'] ? ['Calm days ('.($c['days'] - $c['big_days']).')', 'calm'] : null, $c['big_days'] ? ['Big-move days ('.$c['big_days'].')', 'big'] : null,
                    ]) as [$label, $key])
                        @php $top = max(array_map(fn ($v) => $v ?? -INF, array_column($c['versions'], $key))); @endphp
                        <tbody class="border-t border-slate-100 first-of-type:border-0">
                            <tr><th scope="rowgroup" colspan="{{ count($c['versions']) }}" class="px-3 pt-2 text-left font-normal text-slate-600">{{ $label }}</th></tr>
                            <tr>@foreach ($c['versions'] as $v)<td class="px-2 pb-2 text-right font-mono tracking-tight tabular-nums whitespace-nowrap {{ $v[$key] === $top ? 'bg-primary-50 font-semibold text-slate-900' : 'text-slate-700' }}">{{ $key === 'won' ? ($v[$key] === null ? '—' : $v[$key].'%') : $m($v[$key]) }}</td>@endforeach</tr>
                        </tbody>
                    @endforeach
                </table>
            </div>
            @if ($c['big_days'])<p class="border-t border-slate-100 px-3 py-2 text-xs text-slate-500">Big-move days are the third of the days when {{ $marketName }} moved most: {{ number_format($c['big_from']) }} points or more from open to close.</p>@endif
        </details>
        @if (count($c['versions']) > 2)<p class="text-sm text-pretty text-slate-600">{{ $say(count($c['versions'])) }} tries on the same days. The more you try, the easier it is to find one that looks good by luck.</p>@endif
    @endif
</section>
