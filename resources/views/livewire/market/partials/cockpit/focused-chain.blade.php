{{-- Pro · focused option chain (ATM ±5) — factual CE/PE OI + ΔOI since the day-open capture --}}
@if (! empty($c->chain))
    <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
        <div class="flex items-center justify-between">
            <span class="text-[11px] font-semibold uppercase tracking-[0.12em] text-slate-400">Option chain · ATM ±5</span>
            @if ($c->gps)<span class="text-[11px] text-slate-400">as of {{ $c->gps->asOf->format('H:i') }}</span>@endif
        </div>

        <div class="mt-3 overflow-x-auto">
            <table class="w-full min-w-[22rem] text-right text-xs">
                <thead>
                    <tr class="text-[10px] uppercase tracking-wide text-slate-400">
                        <th class="py-1 pr-2 font-semibold">Call OI</th>
                        <th class="py-1 pr-2 font-semibold">ΔOI</th>
                        <th class="py-1 text-center font-semibold">Strike</th>
                        <th class="py-1 pl-2 text-left font-semibold">ΔOI</th>
                        <th class="py-1 pl-2 text-left font-semibold">Put OI</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($c->chain as $row)
                        @php $strikeFmt = number_format($row->strike, fmod($row->strike, 1.0) === 0.0 ? 0 : 2); @endphp
                        <tr @class(['border-t border-slate-100', 'bg-slate-50/70' => $row->isAtm])>
                            <td class="py-1.5 pr-2 font-mono text-slate-700">{{ number_format($row->ceOi) }}</td>
                            <td class="py-1.5 pr-2 font-mono {{ $row->ceOiChange > 0 ? 'text-rose-600' : ($row->ceOiChange < 0 ? 'text-emerald-600' : 'text-slate-400') }}">{{ ($row->ceOiChange > 0 ? '+' : '').number_format($row->ceOiChange) }}</td>
                            <td class="py-1.5 text-center font-semibold text-slate-900">
                                {{ $strikeFmt }}
                                @if ($row->isCallWall)<span class="ml-1 rounded bg-rose-50 px-1 text-[9px] font-bold text-rose-600 ring-1 ring-rose-100">CW</span>@endif
                                @if ($row->isPutWall)<span class="ml-1 rounded bg-emerald-50 px-1 text-[9px] font-bold text-emerald-600 ring-1 ring-emerald-100">PW</span>@endif
                            </td>
                            <td class="py-1.5 pl-2 text-left font-mono {{ $row->peOiChange > 0 ? 'text-emerald-600' : ($row->peOiChange < 0 ? 'text-rose-600' : 'text-slate-400') }}">{{ ($row->peOiChange > 0 ? '+' : '').number_format($row->peOiChange) }}</td>
                            <td class="py-1.5 pl-2 text-left font-mono text-slate-700">{{ number_format($row->peOi) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <p class="mt-2 text-[10px] leading-relaxed text-slate-400">ΔOI = change since the day's first capture. CW = largest call OI · PW = largest put OI. Factual open interest only.</p>
    </div>
@endif
