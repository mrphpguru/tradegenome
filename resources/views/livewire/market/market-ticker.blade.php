<div wire:poll.30s class="border-t border-slate-100 bg-white">
    @if (count($items) > 0)
        {{-- Viewport clips; the track holds the items TWICE and scrolls left by 50% for a seamless loop. --}}
        <div class="tg-no-scrollbar overflow-hidden">
            <div class="tg-marquee flex w-max divide-x divide-slate-100">
                @foreach (array_merge($items, $items) as $it)
                    @php
                        $isClone = ! $loop->first && $loop->index >= count($items);
                        $pct = $it['changePct'];
                        $up = $pct !== null && $pct > 0;
                        $down = $pct !== null && $pct < 0;
                        $pill = $up ? 'bg-emerald-50 text-emerald-700' : ($down ? 'bg-rose-50 text-rose-700' : 'bg-slate-100 text-slate-500');
                        $ageLabel = $it['age'] < 90
                            ? $it['age'].'s'
                            : ($it['age'] < 5400 ? floor($it['age'] / 60).'m' : floor($it['age'] / 3600).'h');
                    @endphp
                    <a href="{{ route('markets.detail', $it['symbol']) }}" wire:navigate
                         @class(['flex shrink-0 cursor-pointer items-center gap-2 whitespace-nowrap px-3.5 py-1.5 transition hover:bg-slate-50', 'opacity-50' => ! $it['fresh']])
                         @if ($isClone) aria-hidden="true" tabindex="-1" @endif
                         title="{{ $it['symbol'] }} · {{ $it['market'] }} · {{ $it['fresh'] ? 'live' : 'updated '.$ageLabel.' ago' }} — open detail">
                        <span class="flex items-center gap-1 text-[11px] font-bold uppercase tracking-wide text-slate-500">
                            @if ($it['fresh'])
                                <span class="relative flex h-1.5 w-1.5">
                                    <span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-emerald-400 opacity-75"></span>
                                    <span class="relative inline-flex h-1.5 w-1.5 rounded-full bg-emerald-500"></span>
                                </span>
                            @endif
                            {{ $it['symbol'] }}
                        </span>
                        <span class="text-[13px] font-semibold tabular-nums text-slate-900">{{ number_format($it['price'], 2) }}</span>
                        @if ($pct !== null)
                            <span class="inline-flex items-center gap-0.5 rounded px-1.5 py-0.5 text-[11px] font-semibold tabular-nums {{ $pill }}">
                                @if ($up)
                                    <svg viewBox="0 0 24 24" fill="currentColor" class="h-2.5 w-2.5"><path d="M12 5l7 9H5z"/></svg>
                                @elseif ($down)
                                    <svg viewBox="0 0 24 24" fill="currentColor" class="h-2.5 w-2.5"><path d="M12 19l-7-9H19z"/></svg>
                                @endif
                                {{ number_format(abs($pct), 2) }}%
                            </span>
                        @endif
                    </a>
                @endforeach
            </div>
        </div>
    @endif
</div>
