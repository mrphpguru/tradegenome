<x-app-layout>
    @php
        $symbol = strtoupper(request('symbol', 'NIFTY'));
        $timeframe = request('timeframe', 'm5');
        $symbols = ['NIFTY', 'BANKNIFTY', 'SENSEX', 'CRUDEOIL', 'GOLD', 'NATURALGAS', 'SILVER'];
        $timeframes = ['m1', 'm3', 'm5', 'm15', 'm30', 'h1', 'd1'];
    @endphp

    <div class="space-y-4" x-data="structureValidator({ symbol: '{{ $symbol }}', timeframe: '{{ $timeframe }}' })">
        <div class="rounded-2xl border border-slate-200 bg-white px-5 py-4 shadow-sm">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h1 class="text-lg font-semibold text-slate-900">SMC Structure — Visual Validation</h1>
                    <p class="text-xs text-slate-500">Real candles with every detected fact overlaid. Backfill first:
                        <code class="rounded bg-slate-100 px-1">php artisan structure:build {{ $symbol }} {{ $timeframe }} --recent=2000</code></p>
                </div>
                <div class="flex items-center gap-2">
                    <select x-model="symbol" @change="pick(symbol, timeframe)" class="rounded-md border-slate-300 text-sm">
                        @foreach ($symbols as $s)<option value="{{ $s }}">{{ $s }}</option>@endforeach
                    </select>
                    <select x-model="timeframe" @change="pick(symbol, timeframe)" class="rounded-md border-slate-300 text-sm">
                        @foreach ($timeframes as $t)<option value="{{ $t }}">{{ $t }}</option>@endforeach
                    </select>
                    <button @click="load()" class="rounded-md bg-primary-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-primary-700">Reload</button>
                </div>
            </div>

            {{-- Legend --}}
            <div class="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-[11px] text-slate-500">
                <span><span class="text-amber-500">▲▼</span> external swing</span>
                <span><span class="text-slate-400">▲▼</span> internal swing</span>
                <span><span class="text-emerald-500">▲ BOS</span> / <span class="text-red-500">▼ BOS</span></span>
                <span><span class="text-purple-500">● CHoCH</span></span>
                <span><span class="text-sky-500">● mit</span> / <span class="text-slate-400">● inv</span></span>
                <span><span class="text-emerald-500">▨</span> FVG · <span class="text-sky-500">▨</span> order block (zones)</span>
                <span class="text-slate-400" x-text="counts"></span>
                <span x-show="loading" class="text-primary-600">loading…</span>
            </div>
        </div>

        <div class="rounded-2xl border border-slate-200 bg-[#020617] p-1 shadow-sm">
            <div x-ref="chart" class="h-[600px] w-full"></div>
        </div>

        <p class="text-xs text-slate-400">
            Validation tool (docs/smc-engine-clasic/27). Facts are placed by timestamp from the store — nothing is
            recomputed here. If a marker or zone looks wrong, that is a detector to fix before Strategy Factory integration.
        </p>
    </div>
</x-app-layout>
