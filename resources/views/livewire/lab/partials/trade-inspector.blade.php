{{-- Trade Inspector modal (TI-1). $v = TradeInspectorView, $nav = {pos,count}. --}}
@php $h = $v->header; $c = $v->chart; $cw = $c['cw']; $m = $v->metrics; @endphp
<div x-data
    @keydown.window.left="$wire.prevTrade()"
    @keydown.window.right="$wire.nextTrade()"
    @keydown.window.escape="$wire.closeInspector()"
    class="fixed inset-0 z-50 flex items-center justify-center p-3 sm:p-6"
    style="position:fixed;inset:0;z-index:50;display:flex;align-items:center;justify-content:center;padding:1rem">

    <div class="absolute inset-0 bg-slate-900/50" wire:click="closeInspector" style="position:absolute;inset:0;background:rgba(15,23,42,.55)"></div>

    <div class="relative flex max-h-[90vh] w-full max-w-5xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl"
        style="position:relative;display:flex;flex-direction:column;width:100%;max-width:64rem;max-height:90vh;overflow:hidden;border-radius:1rem;background:#fff;box-shadow:0 25px 50px -12px rgba(0,0,0,.25)">

        {{-- Header + navigation --}}
        <div class="flex shrink-0 items-center justify-between gap-3 border-b border-slate-100 px-5 py-3" style="flex-shrink:0">
            <div>
                <div class="flex items-center gap-2">
                    <h2 class="text-sm font-semibold text-slate-900">{{ $h['strategyName'] }}</h2>
                    <span class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[11px] text-slate-500">{{ $h['instrument'] }} · {{ $h['granularity'] }}</span>
                    <span @class(['rounded px-1.5 py-0.5 text-[11px] font-semibold', 'bg-emerald-50 text-emerald-700' => $h['sign'] > 0, 'bg-rose-50 text-rose-700' => $h['sign'] < 0])>
                        {{ $h['sign'] > 0 ? '▲' : '▼' }} {{ $h['direction'] }}
                    </span>
                    <span class="text-[11px] text-slate-400">{{ $h['source'] }}</span>
                </div>
                <p class="mt-0.5 font-mono text-xs text-slate-500">
                    Entry {{ $h['entryAt'] }} @ {{ number_format($h['entryPrice'], 2) }}
                    · Exit {{ $h['exitAt'] }} @ {{ number_format($h['exitPrice'], 2) }}
                    · <span @class(['font-semibold', 'text-emerald-700' => $h['pnlPts'] > 0, 'text-rose-700' => $h['pnlPts'] < 0])>{{ $h['pnlPts'] > 0 ? '+' : '' }}{{ number_format($h['pnlPts'], 2) }} pts</span>
                    · {{ $h['durationBars'] }} bars · {{ $h['exitReason'] }}
                </p>
            </div>
            <div class="flex items-center gap-1.5">
                <button type="button" wire:click="prevTrade" class="rounded-lg border border-slate-200 px-2 py-1 text-sm text-slate-600 hover:bg-slate-50">‹</button>
                <span class="px-1 text-xs font-medium text-slate-500">Trade {{ $nav['pos'] }} / {{ $nav['count'] }}</span>
                <button type="button" wire:click="nextTrade" class="rounded-lg border border-slate-200 px-2 py-1 text-sm text-slate-600 hover:bg-slate-50">›</button>
                <button type="button" wire:click="closeInspector" class="ml-2 rounded-lg p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-700">✕</button>
            </div>
        </div>

        <div class="min-h-0 flex-1 overflow-y-auto px-5 py-4" style="flex:1 1 0%;min-height:0;overflow-y:auto">

            {{-- Chart --}}
            <div class="rounded-xl border border-slate-200 bg-slate-50/40 p-2">
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1 px-1 pb-1 text-[11px]">
                    @foreach ($c['overlays'] as $o)
                        <span class="inline-flex items-center gap-1"><span class="h-0.5 w-4" style="background:{{ $o['color'] }}"></span>{{ $o['name'] }}</span>
                    @endforeach
                    <span class="text-slate-400">· 50 candles before · trade · 50 after</span>
                </div>
                <svg viewBox="0 0 {{ $c['w'] }} {{ $c['h'] }}" class="h-48 w-full sm:h-64" style="width:100%;height:15rem;display:block" preserveAspectRatio="xMidYMid meet">
                    {{-- entry / exit guides --}}
                    <line x1="{{ $c['entryX'] }}" y1="0" x2="{{ $c['entryX'] }}" y2="{{ $c['h'] }}" stroke="#10b981" stroke-width="1" stroke-dasharray="3 3" opacity="0.6"/>
                    <line x1="{{ $c['exitX'] }}" y1="0" x2="{{ $c['exitX'] }}" y2="{{ $c['h'] }}" stroke="#f43f5e" stroke-width="1" stroke-dasharray="3 3" opacity="0.6"/>
                    {{-- candles --}}
                    @foreach ($c['candles'] as $cd)
                        <line x1="{{ $cd['x'] }}" y1="{{ $cd['wickHi'] }}" x2="{{ $cd['x'] }}" y2="{{ $cd['wickLo'] }}" stroke="{{ $cd['up'] ? '#059669' : '#e11d48' }}" stroke-width="1"/>
                        <rect x="{{ $cd['x'] - $cw / 2 }}" y="{{ $cd['bodyY'] }}" width="{{ $cw }}" height="{{ $cd['bodyH'] }}" fill="{{ $cd['up'] ? '#10b981' : '#f43f5e' }}"/>
                    @endforeach
                    {{-- overlays --}}
                    @foreach ($c['overlays'] as $o)
                        <polyline points="{{ $o['points'] }}" fill="none" stroke="{{ $o['color'] }}" stroke-width="1.5" opacity="0.9"/>
                    @endforeach
                    {{-- markers — large, bold pointers whose tip touches the fill price --}}
                    @foreach ($c['markers'] as $mk)
                        @if ($mk['kind'] === 'entry')
                            {{-- ▲ ENTRY: sits below the price, points up at it --}}
                            <line x1="{{ $mk['x'] }}" y1="{{ $mk['y'] }}" x2="{{ $mk['x'] }}" y2="{{ $mk['y'] + 30 }}" stroke="#047857" stroke-width="2"/>
                            <path d="M {{ $mk['x'] }},{{ $mk['y'] + 4 }} L {{ $mk['x'] - 11 }},{{ $mk['y'] + 24 }} L {{ $mk['x'] + 11 }},{{ $mk['y'] + 24 }} Z" fill="#059669" stroke="#fff" stroke-width="2.5"/>
                            <text x="{{ $mk['x'] }}" y="{{ $mk['y'] + 20 }}" text-anchor="middle" font-size="11" font-weight="700" fill="#fff">E</text>
                        @elseif ($mk['kind'] === 'partial')
                            {{-- ◎ PARTIAL BOOK: bold ring + core on the price --}}
                            <circle cx="{{ $mk['x'] }}" cy="{{ $mk['y'] }}" r="11" fill="#f59e0b" stroke="#fff" stroke-width="3"/>
                            <circle cx="{{ $mk['x'] }}" cy="{{ $mk['y'] }}" r="4" fill="#fff"/>
                        @else
                            {{-- ▼ EXIT: sits above the price, points down at it --}}
                            <line x1="{{ $mk['x'] }}" y1="{{ $mk['y'] }}" x2="{{ $mk['x'] }}" y2="{{ $mk['y'] - 30 }}" stroke="#be123c" stroke-width="2"/>
                            <path d="M {{ $mk['x'] }},{{ $mk['y'] - 4 }} L {{ $mk['x'] - 11 }},{{ $mk['y'] - 24 }} L {{ $mk['x'] + 11 }},{{ $mk['y'] - 24 }} Z" fill="#e11d48" stroke="#fff" stroke-width="2.5"/>
                            <text x="{{ $mk['x'] }}" y="{{ $mk['y'] - 13 }}" text-anchor="middle" font-size="11" font-weight="700" fill="#fff">X</text>
                        @endif
                    @endforeach
                </svg>
                <div class="flex flex-wrap items-center gap-x-4 gap-y-1 px-1 pt-1 text-xs font-medium">
                    <span class="inline-flex items-center gap-1 text-emerald-700"><span class="text-base leading-none">▲</span> Entry</span>
                    <span class="inline-flex items-center gap-1 text-amber-600"><span class="text-base leading-none">◉</span> Partial book</span>
                    <span class="inline-flex items-center gap-1 text-rose-700"><span class="text-base leading-none">▼</span> Final exit</span>
                </div>
            </div>

            {{-- Three panels --}}
            <div class="mt-4 grid grid-cols-1 gap-4 lg:grid-cols-3">

                {{-- Strategy state at entry --}}
                <div class="rounded-xl border border-slate-200 p-3">
                    <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Strategy state at entry</p>
                    <dl class="mt-2 space-y-1 text-sm">
                        <div class="flex justify-between"><dt class="text-slate-500">Close</dt><dd class="font-mono text-slate-800">{{ $v->strategyState['close'] }}</dd></div>
                        @foreach ($v->strategyState['rows'] as $row)
                            <div class="flex justify-between"><dt class="text-slate-500">{{ $row['name'] }}</dt><dd class="font-mono text-slate-800">{{ $row['value'] }}</dd></div>
                        @endforeach
                    </dl>
                    @if ($v->strategyState['distance'])
                        <p class="mt-2 text-xs text-slate-500">Δ above {{ $v->strategyState['distance']['name'] }} <span class="font-mono font-semibold text-slate-700">{{ $v->strategyState['distance']['pts'] > 0 ? '+' : '' }}{{ number_format($v->strategyState['distance']['pts'], 2) }} pts</span></p>
                    @endif
                    @if ($v->strategyState['structure'])
                        <p class="mt-1 font-mono text-xs text-slate-600">{{ $v->strategyState['structure'] }}</p>
                    @endif
                </div>

                {{-- Trade assessment --}}
                <div class="rounded-xl border border-slate-200 p-3">
                    <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Trade assessment</p>
                    <dl class="mt-2 space-y-1 text-sm">
                        <div class="flex justify-between"><dt class="text-slate-500">MFE</dt><dd class="font-mono text-emerald-700">+{{ number_format($m['mfePts'], 1) }} pts</dd></div>
                        <div class="flex justify-between"><dt class="text-slate-500">MAE</dt><dd class="font-mono text-rose-700">−{{ number_format($m['maePts'], 1) }} pts</dd></div>
                        <div class="flex justify-between"><dt class="text-slate-500">Realized</dt><dd @class(['font-mono', 'text-emerald-700' => $m['realizedPts'] > 0, 'text-rose-700' => $m['realizedPts'] < 0])>{{ $m['realizedPts'] > 0 ? '+' : '' }}{{ number_format($m['realizedPts'], 1) }} pts</dd></div>
                        <div class="flex justify-between"><dt class="text-slate-500">Capture efficiency</dt><dd class="font-mono font-semibold text-slate-800">{{ $m['capturePct'] }}%</dd></div>
                    </dl>
                    <ul class="mt-2 space-y-1 border-t border-slate-100 pt-2 text-xs text-slate-600">
                        @foreach ($v->assessment['lines'] as $line)
                            <li>{{ $line['icon'] }} {{ $line['text'] }}</li>
                        @endforeach
                    </ul>
                    @if ($v->assessment['reviewArea'])
                        <p class="mt-2 rounded-md bg-amber-50 px-2 py-1 text-xs text-amber-700">▸ Potential review area: <span class="font-semibold">{{ $v->assessment['reviewArea'] }}</span></p>
                    @endif
                </div>

                {{-- Entry / exit conditions --}}
                <div class="rounded-xl border border-slate-200 p-3">
                    <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Entry conditions</p>
                    <ul class="mt-2 space-y-1 text-sm">
                        @foreach ($v->entryExplain as $cond)
                            <li>
                                <span class="{{ $cond['met'] ? 'text-emerald-600' : 'text-rose-500' }}">{{ $cond['met'] ? '✓' : '✗' }}</span>
                                <span class="text-slate-700">{{ $cond['text'] }}</span>
                                @if ($cond['detail'])<span class="block pl-4 font-mono text-[11px] text-slate-400">{{ $cond['detail'] }}</span>@endif
                            </li>
                        @endforeach
                    </ul>
                    <p class="mt-3 text-[11px] font-semibold uppercase tracking-wide text-slate-400">Exit conditions</p>
                    <ul class="mt-2 space-y-1 text-sm">
                        @foreach ($v->exitExplain as $cond)
                            <li>
                                <span class="{{ $cond['met'] ? 'text-emerald-600' : 'text-rose-500' }}">{{ $cond['met'] ? '✓' : '✗' }}</span>
                                <span class="text-slate-700">{{ $cond['text'] }}</span>
                                @if ($cond['detail'])<span class="block pl-4 font-mono text-[11px] text-slate-400">{{ $cond['detail'] }}</span>@endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            </div>

            {{-- Post-exit analysis --}}
            <div class="mt-4 rounded-xl border border-slate-200 p-3">
                <div class="flex items-center justify-between">
                    <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Post-exit analysis — what happened after you got out</p>
                    <p class="text-xs text-slate-500">Max move after exit <span class="font-mono font-semibold text-slate-800">{{ $v->postExit['maxMovePts'] > 0 ? '+' : '' }}{{ number_format($v->postExit['maxMovePts'], 1) }} pts</span></p>
                </div>
                <div class="mt-2 flex flex-wrap gap-x-8 gap-y-1 text-sm">
                    @foreach ($v->postExit['rows'] as $row)
                        <div><span class="text-slate-400">{{ $row['label'] }}</span> <span @class(['font-mono font-medium', 'text-emerald-700' => $row['pts'] > 0, 'text-rose-700' => $row['pts'] < 0, 'text-slate-500' => $row['pts'] == 0])>{{ $row['pts'] > 0 ? '+' : '' }}{{ number_format($row['pts'], 1) }} pts</span></div>
                    @endforeach
                </div>
            </div>
        </div>

        {{-- Footer action --}}
        <div class="flex shrink-0 items-center justify-between border-t border-slate-100 px-5 py-3" style="flex-shrink:0">
            <p class="text-[11px] text-slate-400">← → to move between trades · Esc to close</p>
            @if ($v->adjustRulesEnabled)
                <button type="button" wire:click="adjustRules" class="rounded-lg bg-primary-600 px-4 py-1.5 text-sm font-semibold text-white shadow-sm shadow-primary-600/20 hover:bg-primary-700">
                    Adjust Strategy Rules →
                </button>
            @endif
        </div>
    </div>
</div>
