<div class="mx-auto max-w-[1400px] px-3 py-4 sm:px-4" wire:key="chain-{{ $underlying }}-{{ $expiry }}-{{ $mode }}">
    @php
        $fmtOi    = fn ($v) => $v === null ? '—' : ($v >= 100000 ? number_format($v / 100000, 2).'L' : number_format($v));
        $fmtPct   = fn ($v) => $v === null ? null : (($v >= 0 ? '+' : '').number_format($v, 2).'%');
        $fmtNum   = fn ($v, $d = 2) => $v === null ? '—' : number_format($v, $d);
        $fmtIv    = fn ($v) => $v === null ? '—' : number_format($v * 100, 2);
        $fmtDelta = fn ($v) => $v === null ? '—' : number_format($v, 3);
        $upDown   = fn ($v) => $v === null ? 'text-gray-400 dark:text-gray-500' : ($v >= 0 ? 'text-emerald-600 dark:text-emerald-400' : 'text-rose-600 dark:text-rose-400');
    @endphp

    {{-- Header --}}
    <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
        <div class="flex items-center gap-3">
            <h1 class="text-lg font-bold text-gray-900 dark:text-gray-100">Option Chain</h1>
            @if ($chain)
                <span class="text-sm text-gray-500 dark:text-gray-400">
                    {{ $chain->underlying }} · {{ \Carbon\CarbonImmutable::parse($chain->expiry)->format('d M Y') }}
                </span>
            @endif
        </div>

        {{-- Underlying pills --}}
        <div class="flex flex-wrap items-center gap-1.5">
            @foreach ($underlyings as $u)
                <button type="button" wire:click="setUnderlying('{{ $u }}')"
                    class="rounded-md px-2.5 py-1 text-xs font-semibold transition
                        {{ $u === $underlying
                            ? 'bg-primary-600 text-white'
                            : 'bg-gray-100 text-gray-600 hover:bg-gray-200 dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-gray-700' }}">
                    {{ $u }}
                </button>
            @endforeach
        </div>
    </div>

    @if (! $chain)
        <div class="rounded-lg border border-dashed border-gray-300 p-10 text-center text-sm text-gray-500 dark:border-gray-700 dark:text-gray-400">
            No captured option-chain data for <strong>{{ $underlying }}</strong>@if ($expiry) at expiry {{ $expiry }}@endif yet.
        </div>
    @else
        {{-- Stat strip --}}
        <div class="mb-3 grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-6">
            @php
                $stats = [
                    ['Spot ≈ Future', $chain->spot !== null ? number_format($chain->spot, 2) : '—'],
                    ['ATM', $chain->atmStrike !== null ? number_format($chain->atmStrike, 0) : '—'],
                    ['ATM IV', $chain->atmIv !== null ? number_format($chain->atmIv * 100, 2).'%' : '—'],
                    ['PCR', $chain->pcr !== null ? number_format($chain->pcr, 2) : '—'],
                    ['Max Pain', $chain->maxPain !== null ? number_format($chain->maxPain, 0) : '—'],
                    ['Days to Expiry', $chain->daysToExpiry],
                ];
            @endphp
            @foreach ($stats as [$label, $value])
                <div class="rounded-lg border border-gray-200 bg-white px-3 py-2 dark:border-gray-800 dark:bg-gray-900">
                    <div class="text-[10px] font-medium uppercase tracking-wide text-gray-400 dark:text-gray-500">{{ $label }}</div>
                    <div class="mt-0.5 text-sm font-bold tabular-nums text-gray-900 dark:text-gray-100">{{ $value }}</div>
                </div>
            @endforeach
        </div>

        {{-- Controls --}}
        <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
            {{-- Expiry tabs --}}
            <div class="flex flex-wrap items-center gap-1">
                @foreach ($expiries as $e)
                    <button type="button" wire:click="setExpiry('{{ $e['value'] }}')"
                        class="rounded-md border px-2.5 py-1 text-xs font-semibold transition
                            {{ $e['value'] === $chain->expiry
                                ? 'border-primary-600 bg-primary-50 text-primary-700 dark:border-primary-500 dark:bg-primary-950 dark:text-primary-300'
                                : 'border-gray-200 text-gray-600 hover:bg-gray-100 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-gray-800' }}">
                        {{ $e['label'] }}
                    </button>
                @endforeach
            </div>

            <div class="flex flex-wrap items-center gap-3">
                {{-- Band --}}
                <div class="flex items-center gap-1 rounded-md bg-gray-100 p-0.5 dark:bg-gray-800">
                    @foreach (['10' => '±10', '20' => '±20', 'all' => 'All'] as $val => $lbl)
                        <button type="button" wire:click="setBand('{{ $val }}')"
                            class="rounded px-2 py-0.5 text-xs font-semibold transition
                                {{ $band === $val ? 'bg-white text-gray-900 shadow-sm dark:bg-gray-700 dark:text-gray-100' : 'text-gray-500 dark:text-gray-400' }}">
                            {{ $lbl }}
                        </button>
                    @endforeach
                </div>

                {{-- Live / historical snapshot --}}
                <div class="flex items-center gap-1.5">
                    <input type="datetime-local" wire:model.live="asOf"
                        class="rounded-md border-gray-200 bg-white px-2 py-1 text-xs text-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200" />
                    <button type="button" wire:click="goLive"
                        class="rounded-md px-2.5 py-1 text-xs font-semibold transition
                            {{ $mode === 'live'
                                ? 'bg-emerald-600 text-white'
                                : 'bg-gray-100 text-gray-600 hover:bg-gray-200 dark:bg-gray-800 dark:text-gray-300' }}">
                        ● Live
                    </button>
                </div>
            </div>
        </div>

        {{-- Snapshot provenance --}}
        <div class="mb-2 flex items-center gap-2 text-[11px] text-gray-400 dark:text-gray-500">
            <span>Snapshot: {{ $chain->capturedAt->timezone('Asia/Kolkata')->format('d M Y, H:i') }} IST</span>
            @if ($chain->referenceAt)
                <span>· change vs day-open {{ $chain->referenceAt->timezone('Asia/Kolkata')->format('H:i') }} IST</span>
            @else
                <span>· no reference capture yet (change columns blank)</span>
            @endif
            <span class="ml-auto">{{ $fmtOi($chain->totalCeOi) }} CE OI · {{ $fmtOi($chain->totalPeOi) }} PE OI</span>
        </div>

        {{-- Grid --}}
        <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-800">
            <table class="w-full min-w-[1100px] border-collapse text-xs tabular-nums">
                <thead>
                    <tr class="text-[10px] uppercase tracking-wide text-gray-500 dark:text-gray-400">
                        <th colspan="7" class="bg-amber-50 py-1.5 text-center font-bold text-amber-700 dark:bg-amber-950/40 dark:text-amber-400">Calls (CE)</th>
                        <th class="bg-gray-100 py-1.5 dark:bg-gray-800"></th>
                        <th colspan="7" class="bg-sky-50 py-1.5 text-center font-bold text-sky-700 dark:bg-sky-950/40 dark:text-sky-400">Puts (PE)</th>
                    </tr>
                    <tr class="border-b border-gray-200 text-[10px] font-semibold text-gray-500 dark:border-gray-700 dark:text-gray-400">
                        <th class="px-2 py-1.5 text-right">Delta</th>
                        <th class="px-2 py-1.5 text-right">IV</th>
                        <th class="px-2 py-1.5 text-right">Volume</th>
                        <th class="px-2 py-1.5 text-right">OI Chg%</th>
                        <th class="px-2 py-1.5 text-right">OI</th>
                        <th class="px-2 py-1.5 text-right">LTP Chg%</th>
                        <th class="px-2 py-1.5 text-right">LTP</th>
                        <th class="px-2 py-1.5 text-center">Strike</th>
                        <th class="px-2 py-1.5 text-left">LTP</th>
                        <th class="px-2 py-1.5 text-left">LTP Chg%</th>
                        <th class="px-2 py-1.5 text-left">OI</th>
                        <th class="px-2 py-1.5 text-left">OI Chg%</th>
                        <th class="px-2 py-1.5 text-left">Volume</th>
                        <th class="px-2 py-1.5 text-left">IV</th>
                        <th class="px-2 py-1.5 text-left">Delta</th>
                    </tr>
                </thead>
                <tbody>
                    @php $crossed = false; @endphp
                    @foreach ($chain->rows as $row)
                        @if (! $crossed && $chain->spot !== null && $row->strike >= $chain->spot)
                            <tr>
                                <td colspan="15" class="border-y border-dashed border-emerald-400 bg-emerald-50/60 py-0.5 text-center dark:bg-emerald-950/30">
                                    <span class="inline-block rounded bg-emerald-600 px-2 py-0.5 text-[11px] font-bold text-white">
                                        Spot {{ number_format($chain->spot, 2) }}
                                    </span>
                                </td>
                            </tr>
                            @php $crossed = true; @endphp
                        @endif

                        <tr class="border-b border-gray-100 hover:bg-gray-50 dark:border-gray-800/60 dark:hover:bg-gray-800/40
                            {{ $row->isAtm ? 'bg-indigo-50/70 dark:bg-indigo-950/30' : '' }}">
                            {{-- CE side --}}
                            <td class="px-2 py-1.5 text-right text-emerald-600 dark:text-emerald-400 {{ $row->ceItm ? 'bg-amber-50/50 dark:bg-amber-950/20' : '' }}">{{ $fmtDelta($row->ceDelta) }}</td>
                            <td class="px-2 py-1.5 text-right text-gray-600 dark:text-gray-300 {{ $row->ceItm ? 'bg-amber-50/50 dark:bg-amber-950/20' : '' }}">{{ $fmtIv($row->ceIv) }}</td>
                            <td class="px-2 py-1.5 text-right text-gray-500 dark:text-gray-400 {{ $row->ceItm ? 'bg-amber-50/50 dark:bg-amber-950/20' : '' }}">{{ $fmtOi($row->ceVolume) }}</td>
                            <td class="px-2 py-1.5 text-right {{ $upDown($row->ceOiChangePct) }} {{ $row->ceItm ? 'bg-amber-50/50 dark:bg-amber-950/20' : '' }}">{{ $fmtPct($row->ceOiChangePct) ?? '—' }}</td>
                            <td class="px-2 py-1.5 text-right font-semibold text-gray-800 dark:text-gray-200 {{ $row->ceItm ? 'bg-amber-50/50 dark:bg-amber-950/20' : '' }}">
                                <span class="inline-flex items-center gap-1">
                                    @if ($row->ceOiRank)<span class="rounded bg-amber-500/90 px-1 text-[9px] font-bold text-white">OI {{ $row->ceOiRank }}</span>@endif
                                    {{ $fmtOi($row->ceOi) }}
                                </span>
                            </td>
                            <td class="px-2 py-1.5 text-right {{ $upDown($row->ceLtpChangePct) }} {{ $row->ceItm ? 'bg-amber-50/50 dark:bg-amber-950/20' : '' }}">{{ $fmtPct($row->ceLtpChangePct) ?? '—' }}</td>
                            <td class="px-2 py-1.5 text-right font-semibold text-gray-900 dark:text-gray-100 {{ $row->ceItm ? 'bg-amber-50/50 dark:bg-amber-950/20' : '' }}">{{ $fmtNum($row->ceLtp) }}</td>

                            {{-- Strike --}}
                            <td class="border-x border-gray-200 bg-gray-50 px-2 py-1.5 text-center font-bold text-gray-900 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100">
                                {{ number_format($row->strike, 0) }}
                                <div class="text-[9px] font-normal text-gray-400 dark:text-gray-500">{{ $row->pcr !== null ? number_format($row->pcr, 2) : '' }}</div>
                            </td>

                            {{-- PE side --}}
                            <td class="px-2 py-1.5 text-left font-semibold text-gray-900 dark:text-gray-100 {{ $row->peItm ? 'bg-sky-50/50 dark:bg-sky-950/20' : '' }}">{{ $fmtNum($row->peLtp) }}</td>
                            <td class="px-2 py-1.5 text-left {{ $upDown($row->peLtpChangePct) }} {{ $row->peItm ? 'bg-sky-50/50 dark:bg-sky-950/20' : '' }}">{{ $fmtPct($row->peLtpChangePct) ?? '—' }}</td>
                            <td class="px-2 py-1.5 text-left font-semibold text-gray-800 dark:text-gray-200 {{ $row->peItm ? 'bg-sky-50/50 dark:bg-sky-950/20' : '' }}">
                                <span class="inline-flex items-center gap-1">
                                    {{ $fmtOi($row->peOi) }}
                                    @if ($row->peOiRank)<span class="rounded bg-sky-500/90 px-1 text-[9px] font-bold text-white">OI {{ $row->peOiRank }}</span>@endif
                                </span>
                            </td>
                            <td class="px-2 py-1.5 text-left {{ $upDown($row->peOiChangePct) }} {{ $row->peItm ? 'bg-sky-50/50 dark:bg-sky-950/20' : '' }}">{{ $fmtPct($row->peOiChangePct) ?? '—' }}</td>
                            <td class="px-2 py-1.5 text-left text-gray-500 dark:text-gray-400 {{ $row->peItm ? 'bg-sky-50/50 dark:bg-sky-950/20' : '' }}">{{ $fmtOi($row->peVolume) }}</td>
                            <td class="px-2 py-1.5 text-left text-gray-600 dark:text-gray-300 {{ $row->peItm ? 'bg-sky-50/50 dark:bg-sky-950/20' : '' }}">{{ $fmtIv($row->peIv) }}</td>
                            <td class="px-2 py-1.5 text-left text-rose-600 dark:text-rose-400 {{ $row->peItm ? 'bg-sky-50/50 dark:bg-sky-950/20' : '' }}">{{ $fmtDelta($row->peDelta) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <p class="mt-2 text-[11px] text-gray-400 dark:text-gray-500">
            IV &amp; Delta are Black-76 (forward model) derived on-read from the captured LTP and future price — internally consistent, may differ slightly from your broker's shown greeks. Deep-ITM / illiquid strikes may show blank IV where the stored price carries no usable vol signal.
        </p>
    @endif
</div>
