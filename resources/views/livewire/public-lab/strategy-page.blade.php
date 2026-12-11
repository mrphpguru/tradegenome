@php
    $bt = $page->backtest;
    $replays = array_values(array_filter($page->paperTrades, fn ($t) => $t->replay !== null));
    $flagCount = $flags->where('status', \App\Domain\PublicLab\Enums\LabFlagStatus::Review)->count();
    $url = route('publiclab.strategy', ['market' => $page->marketKey, 'id' => $page->id]);
@endphp
<div data-lab-page data-replay-base="{{ route('publiclab.replay', ['market' => $page->marketKey, 'id' => $page->id, 'entryMs' => 0]) }}">
    <x-tg.lab-top><span>{{ $page->marketName }}: {{ \Illuminate\Support\Str::before($page->tag->label, ' · education only') }}</span></x-tg.lab-top>

    <main class="lab-main two">
        <section class="lab-card" aria-labelledby="t">
            <div class="lab-row">
                @if ($page->source && ! empty($page->source['url']))
                    <button type="button" class="lab-chip" data-open="source">▶ Source: {{ \Illuminate\Support\Str::limit($page->source['title'] ?? 'public video', 60) }}</button>
                @else
                    <span class="lab-chip">Rule: our own</span>
                @endif
                <span class="lab-chip">{{ $page->marketName }}</span>
                @if ($page->timeframe)<span class="lab-chip">{{ $page->timeframe }}</span>@endif
                <span class="lab-chip">version {{ $page->version }}</span>
            </div>
            <h1 id="t">{{ $page->name }}</h1>
            @if ($page->idea)<p class="m2">{{ $page->idea }}</p>@endif

            <div class="lab-row lab-between">
                <x-tg.lab-tag :tag="$page->tag" :until="$page->shownUntil" />
                @if (! $guessed)
                    <span class="lab-badge lock">🔒 Guess first to see the result</span>
                @elseif ($bt->netR === null)
                    <span class="lab-badge lock">Backtest: not enough data yet (n = {{ $bt->trades }})</span>
                @elseif ($bt->netR >= 0)
                    <span class="lab-badge yes">▲ Gained in the test · {{ sprintf('%+.1f R', $bt->netR) }}</span>
                @else
                    <span class="lab-badge no">▼ Lost in the test · {{ sprintf('%+.1f R', $bt->netR) }}</span>
                @endif
            </div>

            <div class="lab-stats {{ $guessed ? '' : 'locked' }}" @unless ($guessed) aria-hidden="true" @endunless>
                <div class="lab-stat"><div class="v {{ $guessed ? (($bt->netR ?? 0) >= 0 ? 'up' : 'dn') : '' }}">{{ $guessed && $bt->netR !== null ? sprintf('%+.1f R', $bt->netR) : '±0.0 R' }}</div><div class="l">backtest, {{ $bt->trades }} trades, after fees</div></div>
                <div class="lab-stat"><div class="v">{{ $guessed && $bt->winPct !== null ? number_format($bt->winPct, 1).' %' : '00.0 %' }}</div><div class="l">trades that won</div></div>
                <div class="lab-stat"><div class="v">{{ $guessed ? ($bt->worstLosingStreak ?? '—') : '0' }}</div><div class="l">longest losing streak</div></div>
                <div class="lab-stat"><div class="v">{{ $page->paper->trades }}</div><div class="l">paper trades closed so far @if ($page->paperSince)(from {{ $page->paperSince->timezone('Asia/Kolkata')->format('j M') }})@endif</div></div>
            </div>

            <div class="lab-curve {{ $guessed ? '' : 'locked' }}">
                @if ($curve !== '')
                    <svg viewBox="0 0 400 120" preserveAspectRatio="none" role="img" aria-label="Paper record: cumulative R after fees, {{ $page->paper->trades }} trades">
                        <polyline fill="none" stroke="var(--tg-accent)" stroke-width="2" points="{{ $curve }}" />
                    </svg>
                    <div class="m3">Paper record in R, fees included, {{ $page->paper->trades }} trades</div>
                @else
                    <p class="lab-empty">Paper record curve: not enough data yet (n = {{ $page->paper->trades }}, need 2).</p>
                @endif
            </div>

            <div class="lab-row lab-gap">
                @if ($guessed)
                    <button type="button" class="lab-btn" data-open="guess">✓ Your guess</button>
                @else
                    <button type="button" class="lab-btn pri" data-open="guess">🎯 Guess first</button>
                @endif
                @if ($replays !== [])
                    <button type="button" class="lab-btn" data-challenge="{{ $replays[array_rand($replays)]->entryMs() }}">🕹 Would you take it?</button>
                @endif
                <button type="button" class="lab-btn" data-open="share">↗ Share</button>
            </div>
        </section>

        <div class="lab-side">
            <div class="lab-tiles">
                <button type="button" class="lab-tile {{ $flagCount ? 'hot' : '' }}" data-open="rules"><b>📋 Rules we tested</b><span>{{ count($page->rules) }} steps, fixed before testing</span>@if ($flagCount)<span class="n">{{ $flagCount }} {{ \Illuminate\Support\Str::plural('correction', $flagCount) }} under review</span>@endif</button>
                <button type="button" class="lab-tile" data-open="trades"><b>▶ Replay trades</b><span>{{ count($replays) }} paper trades, step by step</span></button>
                <button type="button" class="lab-tile" data-open="paper"><b>📒 Paper record</b><span>n = {{ $page->paper->trades }} closed · {{ $page->tag->lagDays }} {{ \Illuminate\Support\Str::plural('day', $page->tag->lagDays) }} late</span></button>
                <button type="button" class="lab-tile" data-open="tests"><b>🧾 Test record</b><span>{{ count($page->evidence) }} {{ \Illuminate\Support\Str::plural('check', count($page->evidence)) }} on file</span></button>
            </div>
        </div>
    </main>
    <footer class="lab-foot">{{ $page->tag->disclaimer }} Results are past tests of the rules exactly as written here. We test rules as written, never judge people: a creator can ask us to remove their quote and link.</footer>

    {{-- guess first (doc 111 §3.1) --}}
    <x-tg.lab-overlay id="guess" title="Guess first: does it hold up?" kind="pop">
        @if ($guessed)
            <p>Your guess: <b>{{ $mine->holds_up ? 'it holds up' : 'it does not' }}</b>.</p>
            <p class="m2">The crowd: {{ $crowd['holds_up_pct'] ?? 0 }} % of {{ $crowd['total'] }} said it holds up.</p>
            <div class="lab-bar"><i style="width: {{ (int) ($crowd['holds_up_pct'] ?? 0) }}%"></i></div>
            <p>The test: {{ $bt->netR === null ? 'not enough data yet' : sprintf('%+.1f R on %d trades after fees', $bt->netR, $bt->trades) }}.</p>
        @else
            <p class="m2">The result stays hidden until you guess.</p>
            <h3>Win rate guess (optional)</h3>
            <div class="lab-row" role="group" aria-label="Win rate">
                @foreach (['lt30' => '< 30 %', '30-45' => '30–45 %', '45-60' => '45–60 %', 'gt60' => '> 60 %'] as $band => $label)
                    <button type="button" class="lab-btn" wire:click="$set('winBand', '{{ $band }}')" aria-pressed="{{ $winBand === $band ? 'true' : 'false' }}">{{ $label }}</button>
                @endforeach
            </div>
            <h3>Does it hold up after fees?</h3>
            <div class="lab-row"><button type="button" class="lab-btn pri" wire:click="guess(true)">👍 It holds up</button><button type="button" class="lab-btn pri" wire:click="guess(false)">👎 It does not</button></div>
        @endif
    </x-tg.lab-overlay>

    {{-- rule sheet + corrections (doc 111 §3.6) --}}
    <x-tg.lab-overlay id="rules" title="Rules we tested (version {{ $page->version }})">
        <p class="m2">Written as numbered steps before any result existed. Spot a step that differs from the source? Flag it.</p>
        <ol class="rules">
            @foreach ($page->rules as $r)
                <li>{{ $r['text'] }} <button type="button" class="lab-chip" wire:click="$set('flagStep', '{{ $r['step'] }}')" data-focus="flag-says">⚑ Flag</button></li>
            @endforeach
        </ol>
        <form wire:submit="flag" class="{{ $flagStep === '' ? 'lab-hidden' : '' }}">
            <h3>Flag step {{ $flagStep }}</h3>
            <label class="f">What the source says<textarea id="flag-says" rows="3" wire:model="flagSays" maxlength="600" placeholder="e.g. the stop goes above the wick, not the body"></textarea></label>
            @error('flagSays')<div class="lab-err">{{ $message }}</div>@enderror
            <label class="f">Video time (optional)<input type="text" wire:model="flagTime" placeholder="4:12" maxlength="8"></label>
            @error('flagTime')<div class="lab-err">{{ $message }}</div>@enderror
            <label class="f">Your name for the credit (optional)<input type="text" wire:model="flagCredit" maxlength="40"></label>
            <button type="submit" class="lab-btn pri">Send flag</button>
        </form>
        @if ($flagDone)<p class="m2" role="status">{{ $flagDone }}</p>@endif
        <h3>Corrections</h3>
        @forelse ($flags as $f)
            <div class="lab-cm"><b>Step {{ $f->step }} · {{ $f->status->label() }}</b><div class="m2">“{{ $f->source_says }}”@if ($f->video_time) · ▶ {{ $f->video_time }}@endif @if ($f->credit_name) · {{ $f->credit_name }}@endif · {{ $f->created_at?->diffForHumans() }}</div></div>
        @empty
            <p class="lab-empty">No corrections yet.</p>
        @endforelse
        <p class="m3">An accepted correction becomes a new version beside this one; the old version stays visible with its result.</p>
    </x-tg.lab-overlay>

    {{-- trade list --}}
    <x-tg.lab-overlay id="trades" title="Replay trades">
        @if ($replays === [])
            <p class="lab-empty">Not enough data yet (n = 0): replays appear once paper trades close and pass the delay.</p>
        @else
            <table><thead><tr><th>Day</th><th>Side</th><th class="r">Result</th><th></th></tr></thead><tbody>
                @foreach (array_reverse($replays) as $t)
                    <tr><td>{{ $t->entryAt->timezone('Asia/Kolkata')->format('j M') }}</td><td>{{ $t->side === 'long' ? '▲ long' : '▼ short' }}</td>
                        <td class="r mono {{ ($t->r ?? 0) >= 0 ? 'up' : 'dn' }}">{{ $t->r === null ? $t->result : sprintf('%+.2f R', $t->r) }}</td>
                        <td><button type="button" class="lab-chip" data-replay="{{ $t->entryMs() }}">▶ Replay</button></td></tr>
                @endforeach
            </tbody></table>
        @endif
    </x-tg.lab-overlay>

    {{-- paper record --}}
    <x-tg.lab-overlay id="paper" title="Paper record (public, cannot be edited)">
        <div class="lab-row"><x-tg.lab-tag :tag="$page->tag" :until="$page->shownUntil" /></div>
        <p class="m2">Closed paper trades: <b>n = {{ $page->paper->trades }} so far</b>@if ($page->paper->netR !== null), {{ sprintf('%+.2f R', $page->paper->netR) }} after fees @endif. The paper record shows from its first trade, always with its count.</p>
        <table><thead><tr><th>Day</th><th>Side</th><th class="r">Result</th></tr></thead><tbody>
            @forelse (array_reverse($page->paperTrades) as $t)
                <tr><td>{{ $t->entryAt->timezone('Asia/Kolkata')->format('j M Y') }}</td><td>{{ $t->side === 'long' ? '▲ long' : '▼ short' }}</td><td class="r mono {{ ($t->r ?? 0) >= 0 ? 'up' : 'dn' }}">{{ $t->r === null ? $t->result : sprintf('%+.2f R', $t->r) }}</td></tr>
            @empty
                <tr><td colspan="3" class="lab-empty">Not enough data yet (n = 0). A trade appears here once it closes and passes the delay.</td></tr>
            @endforelse
        </tbody></table>
    </x-tg.lab-overlay>

    {{-- test record (evidence lines from the strategy library) --}}
    <x-tg.lab-overlay id="tests" title="Test record">
        @if (! $guessed)
            <p class="m2">The test record opens after your guess.</p>
            <button type="button" class="lab-btn pri" data-open="guess">🎯 Guess first</button>
        @else
            @forelse ($page->evidence as $e)
                <div class="lab-cm"><b>{{ $e['period'] ?? '' }}</b><div class="m2">{{ is_scalar($e['result'] ?? null) ? $e['result'] : '' }}</div></div>
            @empty
                <p class="lab-empty">No test lines published yet.</p>
            @endforelse
            <p class="m3">Backtest: {{ $bt->trades }} trades, fees {{ $bt->feesIncluded ? 'included' : 'not included' }}@if ($bt->netPts !== null), {{ sprintf('%+.1f', $bt->netPts) }} points @endif.</p>
        @endif
    </x-tg.lab-overlay>

    @if ($page->source && ! empty($page->source['url']))
        <x-tg.lab-overlay id="source" title="The claim, as published" kind="pop">
            <p><a href="{{ $page->source['url'] }}" rel="noopener nofollow" target="_blank">{{ $page->source['title'] ?? 'Open the source' }} ↗</a></p>
            <p class="m3">We quote at most one line and link the source. The creator can ask us to remove both, or confirm or correct our rule sheet.</p>
        </x-tg.lab-overlay>
    @endif

    <x-tg.lab-overlay id="share" title="Share" kind="pop">
        <div class="lab-card"><b>{{ $page->name }}</b><div class="m2">{{ $page->marketName }} · tested by TradeGenome Lab · education only</div></div>
        <div class="lab-row lab-gap">
            <a class="lab-btn" target="_blank" rel="noopener" href="https://x.com/intent/post?url={{ urlencode($url) }}">X</a>
            <a class="lab-btn" target="_blank" rel="noopener" href="https://wa.me/?text={{ urlencode($page->name.' '.$url) }}">WhatsApp</a>
            <button type="button" class="lab-btn" data-copy="{{ $url }}">Copy link</button>
        </div>
    </x-tg.lab-overlay>

    {{-- one replay player for both the replay and the "Would you take it?" challenge (doc 111 §3.1) --}}
    <x-tg.lab-overlay id="player" title="Replay" kind="pop wide" :static="true">
        <div class="lab-chart"><canvas width="800" height="260" data-player-canvas aria-label="Replay chart"></canvas></div>
        <p class="lab-step" data-player-step aria-live="polite"></p>
        <div class="lab-row" data-player-replay>
            <button type="button" class="lab-btn" data-player-prev>◀ Back</button><button type="button" class="lab-btn pri" data-player-next>Next step ▶</button><span class="m3" data-player-count></span>
        </div>
        <div class="lab-row lab-hidden" data-player-challenge>
            <button type="button" class="lab-btn" data-choice="take">✓ Take it</button><button type="button" class="lab-btn" data-choice="skip">✗ Skip it</button>
        </div>
        <p class="m3"><x-tg.lab-tag :tag="$page->tag" /></p>
    </x-tg.lab-overlay>
</div>
