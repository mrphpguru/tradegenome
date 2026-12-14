@php
    $pill = ['ok' => 'bg-emerald-50 text-emerald-700', 'busy' => 'bg-amber-50 text-amber-800', 'warn' => 'bg-amber-50 text-amber-800', 'down' => 'bg-rose-50 text-rose-700', 'off' => 'bg-slate-100 text-slate-700'];
    $btn = 'inline-flex min-h-9 items-center rounded-xl border border-slate-200 bg-white px-3 py-1.5 text-sm font-medium text-slate-700 transition hover:bg-slate-50 disabled:opacity-60';
    $btnMain = 'inline-flex min-h-9 items-center rounded-xl bg-primary-600 px-3 py-1.5 text-sm font-medium text-white shadow-sm transition hover:bg-primary-700 disabled:opacity-60';
    $liveCount = collect($rows)->where('state', 'Live')->count();
@endphp
<section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm" aria-labelledby="charts-h" wire:poll.{{ $busy ? '10s' : '30s' }}>
    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 bg-slate-50/50 px-5 py-3">
        <h2 id="charts-h" class="text-sm font-semibold text-slate-900">Sentinel charts</h2>
        <span class="text-xs text-slate-500">@if ($asked)Restart asked by {{ $asked['by'] }} at {{ $asked['at']->timezone('Asia/Kolkata')->format('j M, g:i A') }}@else Checked every {{ $busy ? '10' : '30' }} s @endif</span>
    </div>
    @if ($done)<p class="mx-5 mt-3 rounded-xl bg-emerald-50 px-4 py-2 text-sm text-emerald-700" role="status">{{ $done }}</p>@endif
    @error('charts')<p class="mx-5 mt-3 rounded-xl bg-rose-50 px-4 py-2 text-sm text-rose-700" role="alert">{{ $message }}</p>@enderror
    <ul class="divide-y divide-slate-100">
        @foreach ($rows as $r)
            <li class="flex flex-wrap items-center justify-between gap-2 px-5 py-2.5" wire:key="ch-{{ $r['key'] }}">
                <span class="text-sm text-slate-900">{{ $r['name'] }}
                    <span class="ml-1 inline-flex items-center rounded-md px-2 py-0.5 text-xs font-medium {{ $pill[$r['tone']] }}">{{ $r['state'] }}</span>
                </span>
                @if ($owner)
                    <button type="button" class="{{ $btn }}" @disabled($busy) wire:click="restart('{{ $r['key'] }}')" wire:confirm="Restart the {{ $r['name'] }} chart now? Its Replay pauses for about a minute.">Restart</button>
                @endif
            </li>
        @endforeach
    </ul>
    @if ($owner)
        <div class="flex flex-wrap items-center gap-3 border-t border-slate-100 px-5 py-3">
            <button type="button" class="{{ $btnMain }}" @disabled($busy) wire:click="restart('all')" wire:confirm="Restart all Sentinel charts now, one at a time?">
                {{ $busy ? '↻ Restarting… '.$liveCount.' of '.count($rows).' live' : '↻ Restart all charts' }}
            </button>
            <span class="text-xs text-slate-500">One at a time, about 1 minute each. Replay pauses about 1 minute per chart. Alerts and trades are not touched.</span>
        </div>
    @endif
</section>
