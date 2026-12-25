{{-- The Start step's days pill. $shut = days this start never has (India's weekend, a session's). --}}
<label class="sr-only" for="st-days">Days</label>
<select id="st-days" class="tg-st-pill" x-on:change="$wire.setDays($event.target.value)">
    <option value="weekdays" @selected($dayPreset === 'weekdays')>Mon–Fri</option>
    @if ($shut === [] || $dayPreset === 'all')<option value="all" @selected($dayPreset === 'all')>Every day</option>@endif
    @foreach (array_filter($days, fn ($dn) => ! in_array($dn, $shut, true) || $dayPreset === $dn) as $dn)<option value="{{ $dn }}" @selected($dayPreset === $dn)>{{ ucfirst($dn) }} only</option>@endforeach
    @if ($dayPreset === 'custom')<option value="custom" selected>{{ implode(', ', array_map('ucfirst', $ir['days'])) }}</option>@endif
</select>
