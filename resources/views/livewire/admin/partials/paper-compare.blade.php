{{-- What a strategy on paper is doing, beside its backtest ($p = StageTrades::compare; owner 31 Dec 2026: "Give matrics what it is
     doing, how diff, number of trade must be clickable"). Only numbers per trade have a difference: 3 trades against 75 have no other. --}}
@php
    use App\Domain\PublicLab\Support\RuleDraftList;

    [$a, $b, $u] = [$p['paper'], $p['backtest'], $p['unit']];
    $m = fn ($v) => RuleDraftList::money($v === null ? null : (float) $v, $u);
    $gap = fn (string $k) => $a && $b && $a[$k] !== null && $b[$k] !== null ? $a[$k] - $b[$k] : null;
    $link = '-my-2 min-h-11 min-w-11 text-right font-mono text-primary-600 underline decoration-primary-600/40 underline-offset-4 hover:text-primary-700';
    $openList = fn (string $id) => "\$dispatch('trades-show', { run: '{$id}', only: '' }); \$dispatch('open-modal', 'run-trades-{$id}')";
@endphp
<div class="relative z-1 w-full basis-full">
    <table class="w-full max-w-2xl table-fixed text-[0.8125rem] sm:text-sm">
        <thead class="text-xs text-slate-500"><tr><th class="w-[25%] py-1 text-left font-medium"><span class="sr-only">Number</span></th><th scope="col" class="w-[25%] py-1 text-right font-medium">Paper</th><th scope="col" class="w-[27%] py-1 text-right font-medium">Backtest</th><th scope="col" class="w-[23%] py-1 text-right font-medium">Difference</th></tr></thead>
        <tbody class="[&_td]:py-1 [&_td]:text-right [&_td]:font-mono [&_td]:tabular-nums [&_th]:py-1 [&_th]:text-left [&_th]:text-xs [&_th]:font-normal [&_th]:text-slate-600">
            <tr><th scope="row">Result</th><td class="{{ $tone($a['net'] ?? 0) }}">{{ $m($a['net'] ?? null) }}</td><td class="{{ $tone($b['net'] ?? 0) }}">{{ $m($b['net'] ?? null) }}</td><td></td></tr>
            <tr><th scope="row">Closed trades</th>
                <td>@if ($a)<button type="button" class="{{ $link }}" x-on:click="{{ $openList('paper-'.$p['run']->id) }}" aria-label="See the {{ $a['trades'] }} paper trades">{{ $a['trades'] }}</button>@else 0 @endif</td>
                <td>@if ($b)<button type="button" class="{{ $link }}" x-on:click="{{ $openList((string) $p['run']->id) }}" aria-label="See the {{ $b['trades'] }} backtest trades">{{ $b['trades'] }}</button>@else — @endif</td><td></td></tr>
            <tr><th scope="row">Won</th><td>{{ $a ? $a['win_pct'].'%' : '—' }}</td><td>{{ $b ? $b['win_pct'].'%' : '—' }}</td><td class="{{ $tone($gap('win_pct') ?? 0) }}">@if (($g = $gap('win_pct')) !== null){{ ($g > 0 ? '+' : ($g < 0 ? '−' : '')).abs($g) }} pts @else — @endif</td></tr>
            <tr><th scope="row">Average a trade</th><td class="{{ $tone($a['per_trade'] ?? 0) }}">{{ $m($a['per_trade'] ?? null) }}</td><td class="{{ $tone($b['per_trade'] ?? 0) }}">{{ $m($b['per_trade'] ?? null) }}</td><td class="{{ $tone($gap('per_trade') ?? 0) }}">{{ $m($gap('per_trade')) }}</td></tr>
            <tr><th scope="row">Worst fall</th><td class="{{ $tone($a['fall'] ?? 0) }}">{{ $m($a['fall'] ?? null) }}</td><td class="{{ $tone($b['fall'] ?? 0) }}">{{ $m($b['fall'] ?? null) }}</td><td></td></tr>
        </tbody>
    </table>
    @if ($o = $p['open'])
        <div class="mt-2 border-t border-slate-100 pt-2 text-sm text-slate-700">
            <p>@if ($o['story'])<a href="{{ $o['story'] }}" class="inline-flex min-h-11 items-center font-medium text-primary-600 underline decoration-primary-600/40 underline-offset-4 hover:text-primary-700 sm:min-h-8">1 trade open now, day {{ $o['day'] }}</a>@else 1 trade open now, day {{ $o['day'] }}@endif @if ($o['net'] !== null)<span class="font-mono font-semibold {{ $tone($o['net']) }}">{{ $m($o['net']) }}</span>@endif</p>
            @if ($o['legs'])@include('livewire.admin.partials.leg-lines', ['legs' => $o['legs']])@else<p class="text-xs text-slate-600">{{ implode(', ', $o['words']) }}</p>@endif
            <p class="text-xs text-slate-500">Last look {{ $o['looked']->format('j M, H:i') }} IST. It counts above once it closes.</p>
        </div>
    @endif
    <p class="mt-1 text-xs text-slate-500">On paper since {{ $p['since'] }}. {{ ! $a ? 'Nothing has closed yet, so there is nothing to compare.' : ($a['trades'] < $p['goal'] ? $a['trades'].' of '.$p['goal'].' trades: too few to judge yet.' : '') }}</p>
</div>
