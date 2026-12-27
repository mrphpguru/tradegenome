{{-- A test's trades, newest first (30 at most), each with its Story link (TestRunTrades rows). Step 5 and the same-rule card. --}}
<ul class="tg-rv-trades">
    @foreach (array_slice(array_reverse($trades), 0, 30) as $i => $t)
        @php $v = $t['r'] ?? $t['inr'] ?? 0; @endphp
        <li wire:key="{{ $keyp }}-{{ $i }}">
            <span>{{ $t['when'] }} · {{ $t['side'] }} · {{ $t['ended'] }}</span>
            @if ($t['story'])
                <a href="{{ $t['story']['path'] }}" @if ($t['story']['port']) data-port="{{ $t['story']['port'] }}" @endif target="_blank" rel="noopener" class="{{ $t['story']['port'] ? 'tg-viewer-link' : '' }} {{ $v >= 0 ? 'up' : 'dn' }}">{{ $t['r'] !== null ? $money($t['r'], 'r') : $money($v, 'inr') }} · story ›</a>
            @else
                <span class="{{ $v >= 0 ? 'up' : 'dn' }}">{{ $t['r'] !== null ? $money($t['r'], 'r') : $money($v, 'inr') }}</span>
            @endif
            @if ($t['legs'] ?? [])@include('livewire.admin.partials.leg-lines', ['legs' => $t['legs']])@endif
        </li>
    @endforeach
</ul>
