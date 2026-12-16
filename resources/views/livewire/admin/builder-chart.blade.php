{{-- The rule on the chart (SB-3 §4f): up to three examples from the last 30 days, redrawn about 2 s after a change. --}}
<div @if ($due > 0 || $job) wire:poll.750ms="tick" @endif>
    @vite('resources/js/lab-story.js')
            <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm" aria-labelledby="chart-h">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 bg-slate-50/50 px-5 py-3">
                    <h2 id="chart-h" class="text-sm font-semibold text-slate-900">On the chart</h2>
                    <span class="text-xs text-slate-500" role="status">{{ $due > 0 || $job ? 'Updating…' : 'Last 30 days of our data' }}</span>
                </div>
                <div class="space-y-3 px-4 py-3">
                    @if ($note !== '')
                        <p class="text-sm text-slate-600">{{ $note }}</p>
                    @elseif (($preview['setups'] ?? null) === 0)
                        <p class="text-sm text-slate-600">No setup in {{ $preview['days'] }} days: no day got past <b>Step {{ ($preview['stuck_at'] ?? 0) + 1 }}</b>. Loosen that step and the chart tries again.</p>
                    @elseif ($preview !== [])
                        <p class="text-sm text-slate-600"><b class="text-slate-900">{{ $preview['setups'] }} {{ $preview['setups'] === 1 ? 'setup' : 'setups' }}</b> in {{ $preview['days'] }} days · {{ $preview['wins'] }} won · {{ $preview['net_r'] > 0 ? '+' : '' }}{{ $preview['net_r'] }} R after costs <span class="text-slate-400">(a look, not the test)</span></p>
                        <div class="flex flex-wrap gap-1.5" role="group" aria-label="Examples">
                            @foreach ($preview['examples'] as $k => $e)
                                <button type="button" class="tg-bpick" data-example="{{ $k }}" aria-pressed="{{ $k === 0 ? 'true' : 'false' }}" x-on:click="$dispatch('builder-example', { i: {{ $k }} })">{{ $e['win'] ? 'Win' : 'Loss' }} {{ $e['r'] > 0 ? '+' : '' }}{{ $e['r'] }} R · {{ $e['at'] }}</button>
                            @endforeach
                        </div>
                    @else
                        <p class="text-sm text-slate-500">Drawing this rule on our candles…</p>
                    @endif
                    <div wire:ignore data-builder-chart class="space-y-2">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="tg-bseg" id="lab-tfs" role="group" aria-label="Timeframe">
                                @foreach (['1M', '3M', '5M', '15M', '1H', '4H'] as $tf)<button type="button" data-tf="{{ $tf }}">{{ $tf }}</button>@endforeach
                            </span>
                            <span class="tg-bseg"><button type="button" id="play" class="pri">▶ Play</button><button type="button" id="speed" value="4" aria-label="Play speed">1×</button></span>
                        </div>
                        <div id="chartwrap" class="tg-bchart">
                            <div id="chart"></div><canvas id="storyfg" aria-hidden="true"></canvas>
                            <div id="lab-tip" class="tg-btip" role="tooltip" hidden></div>
                            <div id="lab-cover" class="tg-bcover">The rule's examples show here.</div>
                        </div>
                        <aside class="panel storypanel tg-bsteps" id="storypanel" hidden aria-label="The example's steps"></aside>
                    </div>
                </div>
            </section>
</div>
