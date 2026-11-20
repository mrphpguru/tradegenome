<div x-data="{ iv: null, init() { this.iv = setInterval(() => { if (this.$wire.playing) this.$wire.step() }, 1000) } }" class="min-h-full">
    {{-- Top bar --}}
    <header class="sticky top-0 z-30 flex flex-wrap items-center justify-between gap-3 border-b border-slate-700 bg-slate-900 px-5 py-2.5">
        <div class="flex items-center gap-5">
            <a href="{{ route('oi-terminal') }}" class="text-xs text-slate-400 hover:text-slate-200">← Live Terminal</a>
            <span class="text-sm font-bold tracking-[0.25em] text-white">OI&nbsp;REPLAY</span>
            <div class="flex min-w-0 items-center gap-1 overflow-x-auto rounded-lg bg-slate-800/70 p-1">{{-- swipes inside the bar, never widens the page (F49) --}}
                @foreach ($instruments as $i)
                    <button wire:click="setInstrument('{{ $i }}')" @class([
                        'rounded-md px-3 py-1 text-xs font-semibold transition',
                        'bg-white text-slate-900' => $instrument === $i,
                        'text-slate-300 hover:bg-slate-700/60 hover:text-white' => $instrument !== $i,
                    ])>{{ $i }}</button>
                @endforeach
            </div>
            <select wire:change="setDate($event.target.value)" class="rounded-md border-slate-700 bg-slate-800 text-xs text-slate-100 focus:border-slate-500 focus:ring-0">
                @forelse ($dates as $d)
                    <option value="{{ $d }}" @selected($d === $date)>{{ \Illuminate\Support\Carbon::parse($d)->format('D d M Y') }}</option>
                @empty
                    <option>No sessions</option>
                @endforelse
            </select>
        </div>
        <span class="text-[11px] text-slate-500">Reconstructed from stored captures · sharable URL</span>
    </header>

    @unless ($view)
        <div class="flex h-[70vh] items-center justify-center px-4 text-center">
            <div>
                <div class="text-lg font-semibold text-slate-200">No replay data for this session</div>
                <p class="mt-1 text-sm text-slate-400">{{ $instrument }} on {{ $date ?: '—' }} has no stored captures + baseline. Pick another date, or let capture run a session.</p>
            </div>
        </div>
    @else
        {{-- Playback controls + scrubber --}}
        <section class="sticky top-[49px] z-20 border-b border-slate-800 bg-slate-950/95 px-5 py-3 backdrop-blur">
            <div class="flex flex-wrap items-center gap-4">
                <div class="flex items-center gap-1.5">
                    <button wire:click="stepBack" class="rounded-md bg-slate-800 px-2.5 py-1.5 text-slate-200 hover:bg-slate-700" title="Step back">⏮</button>
                    <button wire:click="togglePlay" @class(['rounded-md px-4 py-1.5 font-semibold', 'bg-rose-500 text-white' => $playing, 'bg-emerald-500 text-white' => ! $playing])>{{ $playing ? '❚❚ Pause' : '▶ Play' }}</button>
                    <button wire:click="step" class="rounded-md bg-slate-800 px-2.5 py-1.5 text-slate-200 hover:bg-slate-700" title="Step forward">⏭</button>
                </div>
                <div class="flex min-w-0 items-center gap-1 overflow-x-auto rounded-lg bg-slate-800/70 p-1">{{-- swipes inside the bar, never widens the page (F49) --}}
                    @foreach ([1, 2, 5, 10] as $sp)
                        <button wire:click="setSpeed({{ $sp }})" @class([
                            'rounded px-2 py-0.5 text-xs font-semibold transition',
                            'bg-white text-slate-900' => $speed === $sp,
                            'text-slate-300 hover:text-white' => $speed !== $sp,
                        ])>{{ $sp }}x</button>
                    @endforeach
                </div>
                <div class="flex flex-1 items-center gap-3">
                    <span class="font-mono text-sm font-bold text-white">{{ $frames->first()['time'] ?? '' }}</span>
                    <input type="range" min="0" max="{{ max(0, $frames->count() - 1) }}" wire:model.live="frameIndex"
                        class="h-1.5 flex-1 cursor-pointer appearance-none rounded-full bg-slate-700 accent-emerald-500">
                    <span class="font-mono text-sm font-bold text-white">{{ $frames->last()['time'] ?? '' }}</span>
                </div>
                <div class="rounded-md bg-slate-800 px-3 py-1 text-center">
                    <div class="font-mono text-base font-bold text-amber-300">{{ $view->currentAt->format('H:i') }}</div>
                    <div class="text-[10px] text-slate-500">frame {{ $frameIndex + 1 }} / {{ $frames->count() }}</div>
                </div>
            </div>
        </section>

        <div class="space-y-3 p-5">
            {{-- Replay validation: what happened after THIS signal --}}
            @if ($currentOutcome && $currentOutcome->result !== 'Pending')
                <section class="flex flex-wrap items-center gap-x-6 gap-y-1 rounded-xl border border-slate-700 bg-slate-900 px-4 py-3">
                    <span class="text-[11px] font-semibold uppercase tracking-wider text-slate-300">What happened after this signal</span>
                    <span class="text-xs text-slate-400">+30m <span @class(['font-bold', 'text-emerald-400' => $currentOutcome->ret30 > 0, 'text-rose-400' => $currentOutcome->ret30 < 0, 'text-slate-300' => ! $currentOutcome->ret30])>{{ $currentOutcome->ret30 !== null ? ($currentOutcome->ret30 > 0 ? '+' : '').$currentOutcome->ret30.'%' : '—' }}</span></span>
                    <span class="text-xs text-slate-400">Close <span @class(['font-bold', 'text-emerald-400' => $currentOutcome->retClose > 0, 'text-rose-400' => $currentOutcome->retClose < 0, 'text-slate-300' => ! $currentOutcome->retClose])>{{ $currentOutcome->retClose !== null ? ($currentOutcome->retClose > 0 ? '+' : '').$currentOutcome->retClose.'%' : '—' }}</span></span>
                    <span @class([
                        'ml-auto rounded px-2.5 py-0.5 text-xs font-bold',
                        'bg-emerald-500/20 text-emerald-300' => $currentOutcome->result === 'Correct',
                        'bg-rose-500/20 text-rose-300' => $currentOutcome->result === 'Incorrect',
                        'bg-slate-700 text-slate-400' => ! in_array($currentOutcome->result, ['Correct', 'Incorrect'], true),
                    ])>{{ $currentOutcome->result }}</span>
                </section>
            @endif

            {{-- End-of-day summary (only at the final frame) --}}
            @if ($atLast)
                @php($eodCe = $view->resistanceByAddition->first())
                @php($eodPe = $view->supportByAddition->first())
                <section class="rounded-xl border border-amber-500/40 bg-amber-500/[0.07] p-4">
                    <div class="mb-3 flex items-center gap-2">
                        <span class="text-[11px] font-semibold uppercase tracking-wider text-amber-300">Session Summary</span>
                        <span class="text-[11px] text-slate-400">{{ \Illuminate\Support\Carbon::parse($date)->format('D d M Y') }}</span>
                    </div>
                    <div class="grid grid-cols-2 gap-4 sm:grid-cols-4 lg:grid-cols-7">
                        <div><div class="text-[10px] uppercase tracking-wider text-slate-400">Opening ATM</div><div class="text-lg font-bold text-white">{{ number_format($view->structure->openAtm, 0) }}</div></div>
                        <div><div class="text-[10px] uppercase tracking-wider text-slate-400">Closing ATM</div><div class="text-lg font-bold text-white">{{ number_format($view->structure->curAtm, 0) }}</div></div>
                        <div><div class="text-[10px] uppercase tracking-wider text-slate-400">Net Shift</div><div @class(['text-lg font-bold', 'text-emerald-400' => $view->structure->atmShift > 0, 'text-rose-400' => $view->structure->atmShift < 0, 'text-slate-300' => ! $view->structure->atmShift])>{{ $view->structure->atmShift > 0 ? '+' : '' }}{{ number_format($view->structure->atmShift, 0) }}</div></div>
                        <div><div class="text-[10px] uppercase tracking-wider text-rose-400">Call Wall</div><div class="text-sm font-bold text-white">{{ number_format($view->structure->callWall->openStrike, 0) }} → {{ number_format($view->structure->callWall->curStrike, 0) }}</div></div>
                        <div><div class="text-[10px] uppercase tracking-wider text-emerald-400">Put Wall</div><div class="text-sm font-bold text-white">{{ number_format($view->structure->putWall->openStrike, 0) }} → {{ number_format($view->structure->putWall->curStrike, 0) }}</div></div>
                        <div><div class="text-[10px] uppercase tracking-wider text-slate-400">Largest PE / CE Add</div><div class="text-sm font-bold text-white">{{ $eodPe ? number_format($eodPe->strike, 0) : '—' }} / {{ $eodCe ? number_format($eodCe->strike, 0) : '—' }}</div></div>
                        <div><div class="text-[10px] uppercase tracking-wider text-slate-400">Structure</div><div @class(['text-sm font-bold', 'text-emerald-300' => $tone === 'bull', 'text-rose-300' => $tone === 'bear', 'text-amber-300' => $tone === 'neutral'])>{{ $view->structure->classification }}</div></div>
                    </div>
                </section>
            @endif

            @include('livewire.market._oi-panels')

            {{-- Commentary timeline — click to jump --}}
            <section class="overflow-hidden rounded-xl border border-slate-700 bg-slate-900">
                <div class="border-b border-slate-700 px-4 py-2.5 text-[11px] font-semibold uppercase tracking-wider text-slate-300">Commentary Timeline · click to jump</div>
                <div class="max-h-72 divide-y divide-slate-800/60 overflow-auto">
                    @forelse ($snapshots as $snap)
                        <button type="button" wire:click="jumpToCapture({{ $snap->capture_id }})" @class([
                            'flex w-full items-center gap-3 px-4 py-2 text-left hover:bg-slate-800/50',
                            'bg-amber-500/10' => $snap->capture_id === ($frames[$frameIndex]['id'] ?? null),
                        ])>
                            <span class="font-mono text-xs font-bold text-slate-300">{{ $snap->capture?->captured_at?->timezone('Asia/Kolkata')->format('H:i') }}</span>
                            <span class="flex-1 truncate text-sm text-slate-200">{{ $snap->headline }}</span>
                            <span class="text-[11px] text-slate-500">conf {{ $snap->confidence }}%</span>
                            @php($oc = $outcomes[$snap->capture_id] ?? null)
                            <span class="w-14 text-right text-[11px] @if($oc && $oc->retClose > 0) text-emerald-400 @elseif($oc && $oc->retClose < 0) text-rose-400 @else text-slate-500 @endif">{{ $oc && $oc->retClose !== null ? ($oc->retClose > 0 ? '+' : '').$oc->retClose.'%' : '—' }}</span>
                            <span @class([
                                'w-16 rounded px-1.5 py-0.5 text-center text-[10px] font-bold',
                                'bg-emerald-500/20 text-emerald-300' => $oc && $oc->result === 'Correct',
                                'bg-rose-500/20 text-rose-300' => $oc && $oc->result === 'Incorrect',
                                'bg-slate-800 text-slate-500' => ! ($oc && in_array($oc->result, ['Correct', 'Incorrect'], true)),
                            ])>{{ $oc?->result ?? '—' }}</span>
                        </button>
                    @empty
                        <div class="px-4 py-3 text-xs text-slate-500">No stored commentary snapshots for this session (they accrue every 15 min during capture).</div>
                    @endforelse
                </div>
            </section>
        </div>
    @endunless
</div>
