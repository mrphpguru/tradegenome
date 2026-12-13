<div class="space-y-4">
    <div class="flex flex-wrap items-end justify-between gap-2">
        <div>
            <h1 class="text-lg font-semibold">Lab stats</h1>
            <p class="text-sm opacity-70">What visitors do on the public lab, counts only (no names, addresses or accounts). Days in IST.</p>
        </div>
        <div class="flex gap-1 text-sm">
            @foreach ([7, 14, 30, 90] as $d)
                <button type="button" wire:click="$set('days', {{ $d }})" class="rounded border px-2 py-1 {{ $days === $d ? 'font-semibold' : 'opacity-70' }}">{{ $d }} days</button>
            @endforeach
        </div>
    </div>

    <div class="grid grid-cols-2 gap-2 sm:grid-cols-5">
        @foreach (['Visitors', 'Page views', 'Guesses', 'Challenges played', 'Shares'] as $k)
            <div class="rounded border p-3"><div class="text-xs opacity-70">{{ $k }}</div><div class="text-xl font-semibold tabular-nums">{{ number_format($rows[$k]['total']) }}</div></div>
        @endforeach
    </div>

    <div class="overflow-x-auto rounded border">
        <table class="w-full text-sm tabular-nums">
            <thead><tr><th class="p-2 text-left">Day</th>@foreach (array_keys($rows) as $k)<th class="p-2 text-right whitespace-nowrap">{{ $k }}</th>@endforeach</tr></thead>
            <tbody>
                @foreach (array_reverse($dates, true) as $i => $d)
                    <tr class="border-t"><td class="p-2 whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($d)->format('D j M') }}</td>
                        @foreach ($rows as $r)<td class="p-2 text-right">{{ $r['days'][$i] ?: '·' }}</td>@endforeach</tr>
                @endforeach
                <tr class="border-t font-semibold"><td class="p-2">Total</td>@foreach ($rows as $r)<td class="p-2 text-right">{{ number_format($r['total']) }}</td>@endforeach</tr>
            </tbody>
        </table>
    </div>

    <div class="overflow-x-auto rounded border">
        <table class="w-full text-sm tabular-nums">
            <thead><tr><th class="p-2 text-left">Most viewed pages</th><th class="p-2 text-right">Views</th><th class="p-2 text-right">Guesses (all time)</th><th class="p-2 text-right">Crowd right</th></tr></thead>
            <tbody>
                @forelse ($top as $t)
                    <tr class="border-t"><td class="p-2">{{ $t['name'] }}</td><td class="p-2 text-right">{{ number_format($t['views']) }}</td><td class="p-2 text-right">{{ $t['guesses'] ?: '·' }}</td><td class="p-2 text-right">{{ $t['right'] !== null ? $t['right'].' %' : '·' }}</td></tr>
                @empty
                    <tr><td class="p-2 opacity-70" colspan="4">No views counted yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <p class="text-xs opacity-70">Link previews = WhatsApp, X, Telegram and similar fetching a shared link. Robots are not counted. Shares = the share buttons pressed.</p>
</div>
