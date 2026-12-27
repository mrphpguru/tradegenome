{{-- The legs of one trade ($legs = LegWords::of): strike, side, entry, exit or now, money, distance from the strike. --}}
<ul class="tg-legs">
    @foreach ($legs as $l)
        <li><span><b>{{ $l['name'] }}</b>: {{ $l['prices'] }}@if ($l['gain'] !== null), <b class="{{ $l['gain'] < 0 ? 'dn' : 'up' }}">{{ ($l['gain'] < 0 ? '−₹' : '+₹').\App\Domain\StrategyCompiler\Blocks\IrRenderer::inr(abs($l['gain'])) }}</b>@endif</span>@if ($l['strike']) <small>{{ $l['strike'] }}</small>@endif</li>
    @endforeach
</ul>
