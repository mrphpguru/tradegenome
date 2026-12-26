{{-- The four checks against luck: how many tests are left after each ($alive), or the plain list before a search. A press shows those on the map. --}}
<ol class="tg-find-list">
    @foreach ($checks as $i => [$name, $words])
        @continue($i < $from)
        @php $n0 = $alive !== null && $i <= $levels ? $alive[$i] : null; $fresh = $alive !== null && $i === 4 && ! $end && ! $examined; @endphp
        <li @class(['zero' => $n0 === 0 && ! $fresh, 'last' => $n0 !== null && $n0 > 0 && $i === ($levels ?? 4)])>
            @if ($press)<button type="button" class="r" data-level="{{ $i }}" @if ($n0 !== null && ! $fresh) aria-pressed="{{ $i === $levels ? 'true' : 'false' }}" @else disabled @endif>@else<div class="r">@endif
                <span class="c">@if ($n0 === null || $fresh)<i>{{ $i }}</i>@else{{ number_format($n0) }}@endif</span>
                <span><b>{{ $name }}</b><small>{{ $fresh ? 'Not used, so it stays fresh for your next idea' : $words }}</small></span>
            @if ($press)</button>@else</div>@endif
        </li>
    @endforeach
</ol>
