@php
    $bt = $page->backtest;
    $replays = $page->replayableTrades();
    $story = fn ($t, $challenge = false) => route('publiclab.trade', ['market' => $page->marketKey, 'id' => $page->id, 'entryMs' => $t->entryMs()] + ($challenge ? ['challenge' => 1] : []));
    $ist = fn ($t) => $t->entryAt->timezone('Asia/Kolkata');
    $withStory = count(array_filter($page->backtestTrades, fn ($t) => $t->replay !== null));
    $flagCount = $flags->where('status', \App\Domain\PublicLab\Enums\LabFlagStatus::Review)->count();
    $url = route('publiclab.strategy', ['market' => $page->marketKey, 'id' => $page->id]);
@endphp
<div data-lab-page>
    <x-tg.lab-top><span>{{ $page->marketName }}: {{ \Illuminate\Support\Str::before($page->tag->label, ' · education only') }}</span></x-tg.lab-top>

    <main class="lab-main two">
        <section class="lab-card" aria-labelledby="t">
            <div class="lab-row">
                @if (! empty($page->tryIt['cells']) && $guessed)
        <x-tg.lab-overlay id="tryit" title="Try it yourself">
            <div data-tryit>
                <script type="application/json" data-tryit-cells>@json(['dials' => $page->tryIt['dials'] ?? [], 'cells' => $page->tryIt['cells']])</script>
                @foreach ($page->tryIt['dials'] ?? [] as $d)
                    <fieldset class="lab-stopset">
                        <legend class="m2">{{ $d['label'] ?? $d['id'] }}</legend>
                        <div class="lab-chips" role="radiogroup">
                            @foreach ($d['options'] ?? [] as $o)
                                <label class="lab-chip"><input type="radio" name="try-{{ $d['id'] }}" value="{{ $o['v'] }}" data-dial="{{ $d['id'] }}" @checked((string) $o['v'] === (string) ($d['default'] ?? ''))> {{ $o['label'] ?? $o['v'] }}</label>
                            @endforeach
                        </div>
                    </fieldset>
                @endforeach
                <div class="lab-risk" aria-live="polite">
                    <div class="lab-kv"><span class="m2">Net after fees</span><b class="mono" data-out="net_r">—</b></div>
                    <div class="lab-kv"><span class="m2">Trades · won</span><b class="mono" data-out="trades">—</b></div>
                    <div class="lab-kv"><span class="m2">Deepest drop</span><b class="mono dn" data-out="worst_drop_r">—</b></div>
                </div>
                <p class="m2" data-out="vs"></p>
            </div>
            <p class="m3">{{ $page->tryIt['note'] ?? 'Same entries; only the exit changed.' }} Past test, not a forecast.</p>
        </x-tg.lab-overlay>
    @endif

    @if ($page->source && ! empty($page->source['url']))
                    <button type="button" class="lab-chip lab-src" data-open="source">▶ Source: {{ \Illuminate\Support\Str::limit($page->source['title'] ?? 'public video', 60) }}</button>
                @else
                    <span class="lab-chip">Rule: our own</span>
                @endif
                <span class="lab-chip">{{ $page->marketName }}</span>
                @if ($page->timeframe)<span class="lab-chip">{{ $page->timeframe }}</span>@endif
                <span class="lab-chip">version {{ $page->version }}</span>
            </div>
            <h1 id="t">{{ $page->name }}</h1>
            @if ($page->idea)<p class="m2">{{ $page->idea }}</p>@endif
            @if ($lessons !== [])
                <div class="lab-chips lab-learn-chips"><span class="m3">📚 Learn:</span>@foreach ($lessons as $l)<a class="lab-chip" href="{{ route('publiclab.learn', ['slug' => $l['slug']]) }}">{{ $l['title'] }}</a>@endforeach</div>
            @endif
            @if ($reviewLeft)
                <div class="lab-review" role="note">🆕 <b>Open review:</b> version {{ $page->version }} of these rules is new. For {{ $reviewLeft }} more {{ \Illuminate\Support\Str::plural('hour', $reviewLeft) }} (until {{ $page->rulesSince->addHours(48)->timezone('Asia/Kolkata')->format('j M, g:i A') }} IST) anyone can flag a step that differs from the source. <button type="button" class="lab-chip" data-open="rules">📋 Check the rules</button></div>
            @endif

            <div class="lab-row lab-between">
                <x-tg.lab-tag :tag="$page->tag" :until="$page->shownUntil" />
                @if ($page->testing())
                    <span class="lab-badge lock">🧪 In the test queue</span>
                @elseif (! $guessed)
                    <span class="lab-badge lock">🔒 Guess first to see the result</span>
                @elseif ($page->verdict)
                    @php($badge = \App\Domain\PublicLab\DTOs\LabStrategyPage::badge($page->verdict))<span class="lab-badge {{ $badge['tone'] }}" title="{{ $badge['basis'] }}">{{ $badge['text'] }}</span>
                @elseif ($bt->netR === null)
                    <span class="lab-badge lock">Backtest: not enough data yet (n = {{ $bt->trades }})</span>
                @elseif ($bt->netR >= 0)
                    <span class="lab-badge yes">▲ Gained in the test · {{ sprintf('%+.1f R', $bt->netR) }}</span>
                @else
                    <span class="lab-badge no">▼ Lost in the test · {{ sprintf('%+.1f R', $bt->netR) }}</span>
                @endif
            </div>
            @if ($guessed && $page->verdict && ($badge['words'] || $badge['basis']))
                <p class="m3 lab-basis">{{ collect([$badge['words'], $badge['basis']])->filter()->implode(' · ') }}</p>
            @endif
            @if ($asked)
                <p class="m3 lab-asked">🗳 Tested because {{ $asked->votes }} of you asked @if ($asked->credit_name)· first asked by {{ $asked->credit_name }}@endif</p>
            @elseif (! empty($page->test['request']['id']))
                <p class="m3 lab-asked">🗳 Tested because a visitor asked (request #{{ (int) $page->test['request']['id'] }})</p>
            @endif

            @if ($page->testing())
                <p class="lab-review" role="note">The rules below are written and fixed before the test. The test runs on our own data with fees, against random entries at the same risk, with the last months kept sealed. The result appears here whatever it shows.</p>
            @else
            <div class="lab-stats {{ $guessed ? '' : 'locked' }}" @unless ($guessed) aria-hidden="true" @endunless>
                <div class="lab-stat"><div class="v {{ $guessed ? (($bt->netR ?? 0) >= 0 ? 'up' : 'dn') : '' }}">{{ $guessed && $bt->netR !== null ? sprintf('%+.1f R', $bt->netR) : '±0.0 R' }}</div><div class="l">backtest, {{ $bt->trades }} trades, after fees</div></div>
                @if ($page->randomBeatenPct !== null)
                    <div class="lab-stat"><div class="v">{{ $guessed ? number_format($page->randomBeatenPct, 1).' %' : '00.0 %' }}</div><div class="l">of random entries at the same risk did worse</div></div>
                @else
                    <div class="lab-stat"><div class="v">{{ $guessed && $bt->winPct !== null ? number_format($bt->winPct, 1).' %' : '00.0 %' }}</div><div class="l">trades that won</div></div>
                @endif
                @if ($page->otherMarkets !== [])
                    <div class="lab-stat"><div class="v">{{ $guessed ? count($page->otherMarkets) : '0' }}</div><div class="l">other markets tested{{ $guessed ? ': '.collect($page->otherMarkets)->map(fn ($m) => ($m['name'] ?? $m['market']).(isset($m['net_r']) ? sprintf(' %+.1f R', $m['net_r']) : ''))->implode(', ') : '' }}</div></div>
                @else
                    <div class="lab-stat"><div class="v">{{ $guessed ? ($bt->worstLosingStreak ?? '—') : '0' }}</div><div class="l">longest losing streak</div></div>
                @endif
                @if ($page->onPaper)
                    <div class="lab-stat"><div class="v">{{ $page->paper->trades }}</div><div class="l">paper trades closed so far @if ($page->paperSince)(from {{ $page->paperSince->timezone('Asia/Kolkata')->format('j M') }})@endif</div></div>
                @elseif (isset($page->test['sealed']['net_r']))
                    @php($sealed = $page->test['sealed'])
                    <div class="lab-stat"><div class="v {{ $guessed ? (($sealed['net_r'] ?? 0) >= 0 ? 'up' : 'dn') : '' }}">{{ $guessed ? sprintf('%+.1f R', $sealed['net_r']) : '±0.0 R' }}</div><div class="l">sealed months, {{ $sealed['trades'] ?? 0 }} trades, kept unseen until the end</div></div>
                @else
                    <div class="lab-stat"><div class="v">—</div><div class="l">not followed on paper</div></div>
                @endif
            </div>

            <div class="lab-curve {{ $guessed ? '' : 'locked' }}">
                @if ($curve !== '')
                    <svg viewBox="0 0 400 120" preserveAspectRatio="none" role="img" aria-label="{{ $curveLabel }}">
                        <polyline fill="none" stroke="var(--tg-accent)" stroke-width="2" points="{{ $curve }}" />
                    </svg>
                    <div class="m3">{{ $curveLabel }}</div>
                @else
                    <p class="lab-empty">{{ $page->onPaper ? 'Paper record curve' : 'Backtest curve' }}: not enough data yet (n = {{ $page->onPaper ? $page->paper->trades : $bt->trades }}, need 2).</p>
                @endif
            </div>

            <div class="lab-row lab-gap">
                @if ($guessed)
                    <button type="button" class="lab-btn" data-open="guess">✓ Your guess</button>
                @else
                    <button type="button" class="lab-btn pri" data-open="guess">🎯 Guess first</button>
                @endif
                @if ($replays !== [])
                    <a class="lab-btn" href="{{ $story($replays[array_rand($replays)], true) }}">🕹 Would you take it?</a>
                @endif
                <button type="button" class="lab-btn" data-open="share">↗ Share</button>
            </div>
            @endif
        </section>

        <div class="lab-side">
            @if ($page->nextSession && $page->onPaper)
                <section class="lab-card"><b>Next session</b> <span class="m3">{{ $page->marketName }}</span>
                    <div class="mono m2">{{ $page->nextSession->timezone('Asia/Kolkata')->format('D j M, H:i') }} IST</div>
                    <div class="m3">Its paper trade appears here {{ $page->tag->lagDays }} {{ \Illuminate\Support\Str::plural('day', $page->tag->lagDays) }} after it closes.</div>
                    @if ($hasSessions)<a class="lab-btn" href="{{ route('publiclab.session', ['market' => $page->marketKey, 'id' => $page->id]) }}">📺 Replay the last session</a>@endif</section>
            @endif
            <div class="lab-tiles">
                @if ($page->gallery !== [])
                    @php($first = $page->pictureStory()['slides'][0])
                    @php($pic = fn ($f) => route('publiclab.picture', ['market' => $page->marketKey, 'id' => $page->id, 'file' => basename($f)]))
                    <a class="lab-tile lab-pic-tile" href="{{ route('publiclab.pictures', ['market' => $page->marketKey, 'id' => $page->id]) }}">
                        <img class="lt" src="{{ $pic($first['light']) }}" width="800" height="450" alt="" loading="lazy"><img class="dk" src="{{ $pic($first['dark']) }}" width="800" height="450" alt="" loading="lazy">
                        <b>🖼 See the rule in {{ count($page->gallery) }} pictures</b><span>Real moments from past trades: setup, entry, exit, stop, a win and a loss</span>
                    </a>
                @endif
                <button type="button" class="lab-tile {{ $flagCount ? 'hot' : '' }}" data-open="rules"><b>📋 {{ $page->testing() ? 'Rules we will test' : 'Rules we tested' }}</b><span>{{ $page->ruleSections() ? 'Entry, stop, target, exit and risk in full' : count($page->rules).' steps' }}, fixed before testing</span>@if ($flagCount)<span class="n">{{ $flagCount }} {{ \Illuminate\Support\Str::plural('correction', $flagCount) }} under review</span>@endif</button>
                @if ($page->test && $guessed && ! $page->testing())
                    <button type="button" class="lab-tile" data-open="howtested"><b>🧪 How we tested it</b><span>{{ $page->testDates()['from']->format('M Y') }} to {{ $page->testDates()['to']->format('M Y') }} · sealed months · random control @if (! empty($page->test['second_market']))· second market @endif</span></button>
                @endif
                @unless ($page->testing())
                <button type="button" class="lab-tile" data-open="backtest"><b>📈 Backtest trades</b><span>{{ count($page->backtestTrades) }} trades · {{ $withStory }} with their story on the chart</span></button>
                @if ($page->onPaper)
                    <button type="button" class="lab-tile" data-open="paper"><b>📒 Paper record</b><span>n = {{ $page->paper->trades }} closed · {{ $page->tag->lagDays }} {{ \Illuminate\Support\Str::plural('day', $page->tag->lagDays) }} late</span></button>
                @endif
                <button type="button" class="lab-tile" data-open="tests"><b>🧾 Test record</b><span>{{ count($page->evidence) }} {{ \Illuminate\Support\Str::plural('check', count($page->evidence)) }} on file</span></button>
                @endunless
                <button type="button" class="lab-tile" data-open="talk"><b>💬 Comments</b><span>{{ $talk['strategy'] }} on the rules · {{ $talk['trades'] }} on single trades</span></button>
                @if ($page->whatIf && $guessed)
                    <button type="button" class="lab-tile" data-open="whatif"><b>₹ ₹1 lakh what-if</b><span>{{ \App\Domain\PublicLab\DTOs\LabStrategyPage::rupees($page->whatIf['start'] ?? 100000) }} at 1 % risk a trade, after fees · past test</span></button>
                @endif
                @if ($page->why && $guessed)
                    <button type="button" class="lab-tile" data-open="why"><b>🔍 {{ $page->whyTitle() }}</b><span>Where the {{ $page->why['unit'] }} came from: long or short, session, exits, over time</span></button>
                @endif
                @if ($page->risk && $guessed)
                    @php($dd = $page->risk['drawdown'] ?? null)
                    <button type="button" class="lab-tile" data-open="risk"><b>⚖️ Risk box</b><span>{{ $dd ? sprintf('Deepest drop %+.1f R', $dd['r']).' · ' : '' }}{{ $page->risk['losing_run'] }} {{ \Illuminate\Support\Str::plural('loss', $page->risk['losing_run']) }} in a row at worst</span></button>
                @endif
                @if ($page->versions !== [])
                    <button type="button" class="lab-tile" data-open="versions"><b>🗂 Versions</b><span>{{ count($page->versions) }} {{ \Illuminate\Support\Str::plural('version', count($page->versions)) }}, all shown</span></button>
                @endif
                @if ($page->stillFailsIf)
                    <button type="button" class="lab-tile" data-open="stillfails"><b>🔁 Still fails if…</b><span>{{ count($page->stillFailsIf) }} nearby {{ \Illuminate\Support\Str::plural('version', count($page->stillFailsIf)) }}, already tested</span></button>
                @endif
                @if (! empty($page->tryIt['cells']) && $guessed)
                    <button type="button" class="lab-tile" data-open="tryit"><b>🎛 Try it yourself</b><span>change the stop or target, same entries, see the result</span></button>
                @endif
            </div>
        </div>
    </main>
    <footer class="lab-foot">{{ $page->tag->disclaimer }} Results are past tests of the rules exactly as written here. We test rules as written, never judge people: a creator can ask us to remove their quote and link. <x-tg.lab-links /></footer>

    {{-- guess first (doc 111 §3.1) --}}
    @if (! $page->testing())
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
    @endif

    {{-- ₹1 lakh what-if (owner 12 Dec 2026: start ₹1,00,000, risk 1 % of the balance a trade, after fees): numbers written by
         the publisher, the page only shows them; a past test, never a forecast --}}
    @if ($page->whatIf && $guessed)
        <x-tg.lab-overlay id="whatif" title="₹1 lakh what-if">
            @php($W = \App\Domain\PublicLab\DTOs\LabStrategyPage::class)
            <p class="m2">If someone had followed every backtest trade from {{ $W::rupees($page->whatIf['start'] ?? 100000) }}, risking a share of the balance on each trade, after fees and slippage:</p>
            <div class="lab-whatif" role="radiogroup" aria-label="Risk a trade">
                @foreach ($page->whatIf['choices'] ?? [] as $i => $c)
                    <input type="radio" name="wi" id="wi-{{ $i }}" @checked(abs(($c['risk_pct'] ?? 0) - (float) ($page->whatIf['default_risk_pct'] ?? 1.0)) < 0.001)>
                    <label for="wi-{{ $i }}">{{ rtrim(rtrim(number_format((float) $c['risk_pct'], 1), '0'), '.') }} % a trade</label>
                @endforeach
                @foreach ($page->whatIf['choices'] ?? [] as $i => $c)
                    <div class="lab-wi" data-wi="{{ $i }}">
                        <b class="mono {{ ($c['end'] ?? 0) >= ($page->whatIf['start'] ?? 100000) ? 'up' : 'dn' }}">{{ $W::rupees($c['end'] ?? null) }}</b>
                        <span class="m2">would have been the balance after {{ $page->backtest->trades }} trades <span class="nw">({{ $W::rupees(($c['end'] ?? 0) - ($page->whatIf['start'] ?? 100000), true) }})</span></span>
                        @isset($c['max_drawdown_pct'])<span class="m3">Deepest fall from a high on the way: {{ number_format((float) $c['max_drawdown_pct'], 1) }} %</span>@endisset
                        @if (! empty($c['worst_month']))<span class="m3">Weakest month: {{ $c['worst_month']['month'] }} ({{ sprintf('%+.1f', (float) $c['worst_month']['change_pct']) }} %)</span>@endif
                    </div>
                @endforeach
            </div>
            @if ($page->paperWhatIf)
                <p class="m2">Paper record so far at 1 %: {{ $W::rupees($page->paperWhatIf['start'] ?? 100000) }} → {{ $W::rupees(collect($page->paperWhatIf['choices'] ?? [])->first(fn ($c) => abs(($c['risk_pct'] ?? 0) - 1.0) < 0.001)['end'] ?? null) }} (n = {{ $page->paper->trades }}).</p>
            @endif
            <p class="m3">{{ $page->whatIf['label'] ?? 'Past test, not a forecast.' }} Hypothetical: no real money was traded. Fees and slippage as stated in the rules.</p>
        </x-tg.lab-overlay>
    @endif

    {{-- the rules in pictures (owner 12 Dec 2026: "image speak louder"): real past trades drawn by the publisher (contract v6) --}}
    @if ($page->gallery !== [])
        <x-tg.lab-overlay id="gallery" title="The rules in pictures">
            <p class="m2">Each picture is a real moment from a past trade of this strategy, on the chart. Tap one to see it large or play that trade.</p>
            <div class="lab-gallery">
                @foreach ($page->gallery as $g)
                    @include('livewire.public-lab.partials.lab-picture', ['g' => $g, 'label' => true])
                @endforeach
            </div>
        </x-tg.lab-overlay>
        <x-tg.lab-overlay id="pic" title="Picture" kind="pop" :static="true">
            <figure class="lab-pic-big"><a class="lt" data-pic-full target="_blank" rel="noopener" title="Open full size (pinch to zoom)"><img alt=""></a><a class="dk" data-pic-full target="_blank" rel="noopener" title="Open full size (pinch to zoom)"><img alt=""></a><figcaption></figcaption></figure>
            <a class="lab-btn pri" data-pic-play href="#">▶ Play this trade from here</a>
        </x-tg.lab-overlay>
    @endif

    <x-tg.lab-overlay id="talk" title="Comments: {{ $page->name }}">
        <livewire:public-lab.comments :market="$page->marketKey" :strategy-id="$page->id" :key="'talk-'.$page->key()" />
    </x-tg.lab-overlay>

    {{-- rule sheet + corrections (doc 111 §3.6) --}}
    <x-tg.lab-overlay id="rules" title="Rules we tested (version {{ $page->version }})">
        <p class="m2">Written in full before any result existed: setup, entry, stop loss, target, exit, risk and costs. Spot a part that differs from the source? Flag it.</p>
        @php($sections = $page->ruleSections())
        @if ($sections)
            {{-- the full rule sheet (owner 12 Dec 2026: "entry exit risk target etc must be in details") --}}
            <div class="lab-rulesheet">
                @foreach ($sections as $sec)
                    <section class="lab-rule" data-part="{{ $sec['part'] }}">
                        <h3>{{ $sec['heading'] }}</h3>
                        @foreach ($page->picturesOf($sec['part']) as $g)
                            @include('livewire.public-lab.partials.lab-picture', ['g' => $g])
                        @endforeach
                        @foreach ($sec['steps'] as $r)
                            <p>@if ($r['title'] && $r['title'] !== $sec['heading'])<b>{{ $r['title'] }}.</b> @endif{{ $r['text'] }}@if ($r['at'] && $page->sourceAt($r['at'])) <a class="lab-chip" href="{{ $page->sourceAt($r['at']) }}" rel="noopener nofollow" target="_blank">▶ {{ $r['at'] }}</a>@endif <button type="button" class="lab-chip" wire:click="$set('flagStep', '{{ $r['step'] }}')" data-focus="flag-says">⚑ Flag</button></p>
                        @endforeach
                    </section>
                @endforeach
            </div>
        @else
            <ol class="rules">
                @foreach ($page->rules as $r)
                    <li>{{ $r['text'] }}@if ($r['at'] && $page->sourceAt($r['at'])) <a class="lab-chip" href="{{ $page->sourceAt($r['at']) }}" rel="noopener nofollow" target="_blank">▶ {{ $r['at'] }}</a>@endif <button type="button" class="lab-chip" wire:click="$set('flagStep', '{{ $r['step'] }}')" data-focus="flag-says">⚑ Flag</button></li>
                @endforeach
            </ol>
        @endif
        <form wire:submit="flag" class="{{ $flagStep === '' ? 'lab-hidden' : '' }}">
            <h3>Flag {{ $page->stepName($flagStep) }}</h3>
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
            <div class="lab-cm"><b>{{ ucfirst($page->stepName($f->step)) }} · {{ $f->status->label() }}@if ($f->fixed_in_version) (version {{ $f->fixed_in_version }})@endif</b>@if ($f->owner_note)<div class="m2">Our reply: {{ $f->owner_note }}</div>@endif<div class="m2">“{{ $f->source_says }}”@if ($f->video_time) · ▶ {{ $f->video_time }}@endif @if ($f->credit_name) · {{ $f->credit_name }}@endif · {{ $f->created_at?->diffForHumans() }}</div></div>
        @empty
            <p class="lab-empty">No corrections yet.</p>
        @endforelse
        <p class="m3">An accepted correction becomes a new version beside this one; the old version stays visible with its result.</p>
    </x-tg.lab-overlay>

    {{-- every backtest trade (contract v3), each with its story on Sentinel's own chart when one is published --}}
    @if (! $page->testing())
    <x-tg.lab-overlay id="backtest" title="Backtest trades ({{ count($page->backtestTrades) }})">
        @if ($page->backtestTrades === [])
            <p class="lab-empty">Not enough data yet (n = 0): the backtest trades appear with the next publish.</p>
        @elseif (! $guessed)
            <p class="m2">{{ count($page->backtestTrades) }} trades, fees included. The results stay hidden until you guess.</p>
            <button type="button" class="lab-btn pri" data-open="guess">🎯 Guess first</button>
        @else
            <p class="m2">Every trade of the test, newest first, fees included. ▶ Story replays the trade on the chart, step by step, as the rule saw it ({{ $withStory }} newest).</p>
            <table class="lab-trades"><thead><tr><th>Day (IST)</th><th>Side</th><th>Entry → exit</th><th class="r">Result</th><th></th></tr></thead><tbody>
                @foreach (array_reverse($page->backtestTrades) as $t)
                    <tr><td>{{ $ist($t)->format('j M Y') }}<small>{{ $ist($t)->format('H:i') }}</small></td><td>{{ $t->side === 'long' ? '▲ long' : '▼ short' }}</td>
                        <td class="mono">{{ $t->entry ?? '—' }} → {{ $t->exit ?? '—' }}<small>SL {{ $t->stop ?? '—' }} · target {{ $t->target ?? '—' }}</small></td>
                        <td class="r mono {{ ($t->r ?? 0) >= 0 ? 'up' : 'dn' }}">{{ $t->r === null ? $t->result : sprintf('%+.2f R', $t->r) }}</td>
                        <td>@if ($t->replay)<a class="lab-chip" href="{{ $story($t) }}">▶ Story</a>@endif</td></tr>
                @endforeach
            </tbody></table>
        @endif
    </x-tg.lab-overlay>
    @endif

    {{-- how the queue's test bench tested it (contract v9 test block) --}}
    @if ($page->test && $guessed && ! $page->testing())
        @php($tt = $page->test)
        @php($td = $page->testDates())
        @php($rr = fn ($v) => $v === null ? '—' : sprintf('%+.1f R', $v))
        <x-tg.lab-overlay id="howtested" title="How we tested it">
            <p class="m2">Rules fixed first, then tested once on {{ $tt['data'] ?? 'our own recorded data' }}, with fees and slippage in every trade. Past test, not a forecast.</p>
            <div class="lab-risk">
                <div class="lab-kv"><span class="m2">Period</span><b class="mono">{{ $td['from']->format('j M Y') }} – {{ $td['to']->format('j M Y') }}</b></div>
                @if ($td['sealed'])
                    <div class="lab-kv"><span class="m2">Sealed part</span><b class="mono {{ ($tt['sealed']['net_r'] ?? 0) >= 0 ? 'up' : 'dn' }}">{{ $rr($tt['sealed']['net_r'] ?? null) }}</b><span class="m3">from {{ $td['sealed']->format('j M Y') }}, kept unseen while the rules were written · {{ $tt['sealed']['trades'] ?? 0 }} trades{{ isset($tt['sealed']['win_pct']) ? ' · '.number_format($tt['sealed']['win_pct'], 0).' % won' : '' }}</span></div>
                @endif
                @if (isset($tt['random_beaten_pct']))
                    <div class="lab-kv"><span class="m2">Random control</span><b class="mono">{{ number_format($tt['random_beaten_pct'], 1) }} %</b><span class="m3">of {{ number_format($tt['random_runs'] ?? 1000) }} runs of random entries at the same risk did worse</span></div>
                @endif
                @if (! empty($tt['second_market']))
                    <div class="lab-kv"><span class="m2">Second market</span><b class="mono {{ ($tt['second_market']['net_r'] ?? 0) >= 0 ? 'up' : 'dn' }}">{{ $rr($tt['second_market']['net_r'] ?? null) }}</b><span class="m3">{{ $tt['second_market']['market_name'] ?? $tt['second_market']['market'] }}, same rules · {{ $tt['second_market']['trades'] ?? 0 }} trades</span></div>
                @endif
            </div>
            @foreach (['by_session' => ['By session', 'session'], 'by_month' => ['By month', 'month']] as $k => [$title, $col])
                @if (! empty($tt[$k]))
                    <h3>{{ $title }}</h3>
                    <table><thead><tr><th>{{ ucfirst($col) }}</th><th class="r">Trades</th><th class="r">Won</th><th class="r">Net after fees</th></tr></thead><tbody>
                        @foreach ($tt[$k] as $row)
                            <tr><td>{{ $row[$col] ?? $row['label'] ?? '' }}</td><td class="r mono">{{ $row['trades'] ?? 0 }}</td><td class="r mono">{{ isset($row['win_pct']) ? number_format($row['win_pct'], 0).' %' : '—' }}</td><td class="r mono {{ ($row['net_r'] ?? 0) >= 0 ? 'up' : 'dn' }}">{{ $rr($row['net_r'] ?? null) }}</td></tr>
                        @endforeach
                    </tbody></table>
                @endif
            @endforeach
        </x-tg.lab-overlay>
    @endif

    {{-- paper record --}}
    @if ($page->onPaper && ! $page->testing())
    <x-tg.lab-overlay id="paper" title="Paper record (public, cannot be edited)">
        <div class="lab-row"><x-tg.lab-tag :tag="$page->tag" :until="$page->shownUntil" /></div>
        <p class="m2">Closed paper trades: <b>n = {{ $page->paper->trades }} so far</b>@if ($page->paper->netR !== null), {{ sprintf('%+.2f R', $page->paper->netR) }} after fees @endif. The paper record shows from its first trade, always with its count.</p>
        <table><thead><tr><th>Day</th><th>Side</th><th class="r">Result</th><th></th></tr></thead><tbody>
            @forelse (array_reverse($page->paperTrades) as $t)
                <tr><td>{{ $t->entryAt->timezone('Asia/Kolkata')->format('j M Y') }}</td><td>{{ $t->side === 'long' ? '▲ long' : '▼ short' }}</td><td class="r mono {{ ($t->r ?? 0) >= 0 ? 'up' : 'dn' }}">{{ $t->r === null ? $t->result : sprintf('%+.2f R', $t->r) }}</td>
                    <td>@if ($t->replay)<a class="lab-chip" href="{{ $story($t) }}">▶ Story</a>@endif</td></tr>
            @empty
                <tr><td colspan="4" class="lab-empty">Not enough data yet (n = 0). A trade appears here once it closes and passes the delay.</td></tr>
            @endforelse
        </tbody></table>
    </x-tg.lab-overlay>
    @endif

    {{-- test record (evidence lines from the strategy library) --}}
    @if (! $page->testing())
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
            @if ($page->verdict)<p><b>{{ \App\Domain\PublicLab\DTOs\LabStrategyPage::badge($page->verdict)['text'] }}</b> <span class="m3">{{ $page->verdict['basis'] ?? '' }}</span></p>@endif
            @if ($page->randomNote)<p class="m2">{{ $page->randomNote }}</p>@endif
            @foreach ($page->otherMarkets as $m)
                <div class="lab-cm"><b>{{ $m['name'] ?? $m['market'] }}</b> <span class="m3">· {{ $m['status'] }}</span><div class="m2 mono">{{ isset($m['net_r']) ? sprintf('%+.1f R', $m['net_r']) : '—' }}@if (isset($m['trades'])) · n = {{ $m['trades'] }}@endif</div></div>
            @endforeach
            <p class="m3">Backtest: {{ $bt->trades }} trades, fees {{ $bt->feesIncluded ? 'included' : 'not included' }}@if ($bt->netPts !== null), {{ sprintf('%+.1f', $bt->netPts) }} points @endif.</p>
        @endif
    </x-tg.lab-overlay>
    @endif

    @if ($page->versions !== [])
        <x-tg.lab-overlay id="versions" title="Versions (nothing is hidden)">
            @foreach (array_reverse($page->versions) as $v)
                <div class="lab-cm"><b>Version {{ $v['version'] ?? '' }}</b>@if (! empty($v['current'])) <span class="lab-chip">current</span>@endif @if (! empty($v['date']))<span class="m3"> · {{ $v['date'] }}</span>@endif
                    @if (! empty($v['change']))<div class="m2">{{ $v['change'] }}</div>@endif
                    @if (! empty($v['credit']))<div class="m3">🙏 Correction credited to {{ $v['credit'] }}</div>@endif
                    @foreach ($flags->where('fixed_in_version', $v['version'] ?? '') as $f)
                        <div class="m3">🙏 {{ ucfirst($page->stepName($f->step)) }} corrected after a flag by {{ $f->credit_name ?: 'a visitor' }}</div>
                    @endforeach</div>
            @endforeach
        </x-tg.lab-overlay>
    @endif

    @if ($page->why && $guessed)
        @php($u = $page->why['unit'] ?? 'R')
        <x-tg.lab-overlay id="why" title="{{ $page->whyTitle() }}">
            @if (! empty($page->why['lines']) && is_array($page->why['lines']))
                <ul class="lab-why-lines">@foreach ($page->why['lines'] as $line)<li>{{ $line }}</li>@endforeach</ul>
            @else
                <p>{{ $page->why['text'] }}</p>
            @endif
            @if (! empty($page->why['top']))
                @php($tp = $page->why['top'])
                <div class="lab-why-top">
                    <div><b class="mono {{ ($tp['net'] ?? 0) >= 0 ? 'up' : 'dn' }}">{{ sprintf('%+.1f', $tp['net'] ?? 0) }} {{ $u }}</b><span class="m2">{{ $tp['label'] }}</span></div>
                    <div><b class="mono {{ ($tp['rest_net'] ?? 0) >= 0 ? 'up' : 'dn' }}">{{ sprintf('%+.1f', $tp['rest_net'] ?? 0) }} {{ $u }}</b><span class="m2">{{ $tp['rest_label'] }}</span></div>
                </div>
            @endif
            @foreach ($page->why['groups'] as $g)
                <h3>{{ $g['title'] }}</h3>
                <table><thead><tr><th></th><th class="r">Trades</th><th class="r">Won</th><th class="r">Net {{ $u }}</th></tr></thead><tbody>
                    @foreach ($g['rows'] ?? [] as $r)
                        <tr><td>{{ $r['label'] }}@if (! empty($r['small'])) <span class="m3">· few trades</span>@endif</td>
                            <td class="r mono">{{ $r['trades'] }}</td>
                            <td class="r mono">{{ isset($r['win_pct']) ? number_format($r['win_pct'], 0).' %' : '—' }}</td>
                            <td class="r mono {{ ($r['net'] ?? 0) >= 0 ? 'up' : 'dn' }}">{{ sprintf('%+.1f', $r['net'] ?? 0) }}</td></tr>
                    @endforeach
                </tbody></table>
            @endforeach
            <p class="m3">Counted from the backtest trades listed on this page, after fees. Groups under 5 trades are marked “few trades”. Past test, not a forecast.</p>
        </x-tg.lab-overlay>
    @endif

    @if ($page->risk && $guessed)
        @php($rk = $page->risk)
        @php($dd = $rk['drawdown'] ?? null)
        <x-tg.lab-overlay id="risk" title="Risk box">
            <p class="m2">What following every backtest trade in a row looked like, from the {{ $rk['trades'] }} trades on this page, after fees.</p>
            <div class="lab-risk">
                @if (($rk['stop_pts'] ?? null) !== null)
                    <div class="lab-kv"><span class="m2">Typical stop</span><b class="mono">{{ rtrim(rtrim(number_format($rk['stop_pts'], 2), '0'), '.') }} pts{{ ($rk['stop_pct'] ?? null) !== null ? ' · '.number_format($rk['stop_pct'], 2).' % of price' : '' }}</b><span class="m3">middle distance from entry to stop</span></div>
                @endif
                @if (($rk['fee_share_pct'] ?? null) !== null)
                    <div class="lab-kv"><span class="m2">Fees and slippage</span><b class="mono">{{ number_format($rk['fee_share_pct'], 1) }} % of the stop</b><span class="m3">a typical trade's costs, against its risk</span></div>
                @endif
                @if (($rk['stop_hit_pct'] ?? null) !== null)
                    <div class="lab-kv"><span class="m2">Stop hit</span><b class="mono">{{ number_format($rk['stop_hit_pct'], 0) }} %</b><span class="m3">{{ $rk['stop_hits'] }} of {{ $rk['exits_known'] ?? $rk['trades'] }} trades ended at the stop</span></div>
                @endif
                <div class="lab-kv"><span class="m2">Longest losing run</span><b class="mono dn">{{ $rk['losing_run'] }} in a row{{ $rk['losing_run_r'] !== null ? sprintf(' · %+.1f R', $rk['losing_run_r']) : '' }}</b><span class="m3">losses one after another</span></div>
                @if ($dd)
                    <div class="lab-kv"><span class="m2">Deepest drop</span><b class="mono dn">{{ sprintf('%+.1f R', $dd['r']) }}</b><span class="m3">from a high, over {{ $dd['trades'] }} {{ \Illuminate\Support\Str::plural('trade', $dd['trades']) }} · {{ $dd['back_after'] !== null ? 'back to that high '.$dd['back_after'].' '.\Illuminate\Support\Str::plural('trade', $dd['back_after']).' later' : ($dd['r'] < 0 ? 'not back to that high by the end of the test' : 'no drop') }}</span></div>
                @endif
                @if ($rk['avg_win_r'] !== null || $rk['avg_loss_r'] !== null)
                    <div class="lab-kv"><span class="m2">Average win / loss</span><b class="mono"><span class="up">{{ $rk['avg_win_r'] !== null ? sprintf('%+.2f', $rk['avg_win_r']) : '—' }}</span> / <span class="dn">{{ $rk['avg_loss_r'] !== null ? sprintf('%+.2f', $rk['avg_loss_r']) : '—' }}</span> R</b><span class="m3">worst single trade {{ $rk['worst_r'] !== null ? sprintf('%+.2f R', $rk['worst_r']) : '—' }}</span></div>
                @endif
            </div>
            @if ($dd && $dd['r'] < 0)
                <p class="m2">At 1 % risk a trade, a drop of {{ sprintf('%.1f R', abs($dd['r'])) }} is roughly {{ sprintf('%.1f', abs($dd['r'])) }} % of the balance.</p>
            @endif
            <p class="m3">R = the amount risked on one trade (entry to stop). Past test, not a forecast.</p>
        </x-tg.lab-overlay>
    @endif

    @if ($page->stillFailsIf)
        <x-tg.lab-overlay id="stillfails" title="Still fails if…?">
            <p class="m2">The changes people usually suggest, already tested. If “you did it wrong” would change the answer, it shows here.</p>
            @if (! $guessed)
                <button type="button" class="lab-btn pri" data-open="guess">🎯 Guess first</button>
            @else
                <table><thead><tr><th>Change</th><th class="r">Trades</th><th class="r">Won</th><th class="r">Net R</th></tr></thead><tbody>
                    <tr class="lab-base"><td>As written</td><td class="r mono">{{ $bt->trades }}</td><td class="r mono">{{ $bt->winPct !== null ? number_format($bt->winPct, 0).' %' : '—' }}</td>
                        <td class="r mono {{ ($bt->netR ?? 0) >= 0 ? 'up' : 'dn' }}">{{ $bt->netR !== null ? sprintf('%+.1f', $bt->netR) : '—' }}</td></tr>
                    @foreach ($page->stillFailsIf as $row)
                        <tr><td>{{ $row['change'] ?? '' }}</td><td class="r mono">{{ $row['trades'] ?? '—' }}</td>
                            <td class="r mono">{{ isset($row['win_pct']) ? number_format($row['win_pct'], 0).' %' : '—' }}</td>
                            <td class="r mono {{ ($row['net_r'] ?? 0) >= 0 ? 'up' : 'dn' }}">{{ isset($row['net_r']) ? sprintf('%+.1f', $row['net_r']) : '—' }}</td></tr>
                    @endforeach
                </tbody></table>
                <p class="m3">Nearby versions of the rule, on the same data with the same fees. Past test, not a forecast.</p>
            @endif
        </x-tg.lab-overlay>
    @endif

    @if ($page->source && ! empty($page->source['url']))
        <x-tg.lab-overlay id="source" title="The claim, as published" kind="pop">
            <p><a href="{{ $page->source['url'] }}" rel="noopener nofollow" target="_blank">{{ $page->source['title'] ?? 'Open the source' }} ↗</a></p>
            <p class="m3">We quote at most one line and link the source. The creator can ask us to remove both, or confirm or correct our rule sheet.</p>
            <h3>Is this your video or post?</h3>
            @if ($claimDone)
                <p class="m2" role="status">{{ $claimDone }}</p>
            @else
                <form wire:submit="claim" class="lab-form">
                    <label class="f">Your name or channel name<input type="text" wire:model="claimName" maxlength="80" required></label>
                    <label class="f">Link to your channel or profile<input type="url" wire:model="claimUrl" maxlength="300" placeholder="https://youtube.com/@…" required></label>
                    <label class="f">Email we can reply to (only we see it)<input type="email" wire:model="claimEmail" maxlength="160" required></label>
                    <label class="f">What would you like? (confirm, correct, credit, or remove)<textarea wire:model="claimMessage" maxlength="1000" rows="3"></textarea></label>
                    @error('claimName')<div class="lab-err">{{ $message }}</div>@enderror
                    @error('claimUrl')<div class="lab-err">{{ $message }}</div>@enderror
                    @error('claimEmail')<div class="lab-err">{{ $message }}</div>@enderror
                    <button type="submit" class="lab-btn pri">Claim this page</button>
                </form>
            @endif
        </x-tg.lab-overlay>
    @endif

    @if (! $page->testing())
    <x-tg.lab-overlay id="share" title="Share" kind="pop">
        @php($shareUrl = $beatCrowd ? $url.'?card=crowd' : $url)
        @php($shareText = $beatCrowd ? 'I beat the crowd on '.$page->name.'. Can you? Guess first, then see the test.' : $page->name.' · '.$page->marketName.' · tested on real data, fees included.')
        @php($pic = $page->cover ? route('publiclab.cover', ['market' => $page->marketKey, 'id' => $page->id, 'size' => $beatCrowd ? 'crowd' : 'og']) : null)
        @if ($guessed && $right !== null)
            <p class="m2">{{ $right ? 'You called it.' : 'Not this time.' }}@if ($crowdRight !== null) {{ $crowdRight }} % of {{ $crowd['total'] }} {{ \Illuminate\Support\Str::plural('visitor', $crowd['total']) }} got it right.@endif</p>
        @endif
        @if ($pic && $guessed)
            <img class="lab-share-pic" src="{{ $pic }}?v={{ $page->publishedAt->timestamp }}" alt="{{ $beatCrowd ? 'I beat the crowd card' : 'Result card' }} for {{ $page->name }}" width="1200" height="630" loading="lazy">
        @else
            <div class="lab-card"><b>{{ $page->name }}</b><div class="m2">{{ $page->marketName }} · tested by TradeGenome Lab · education only</div></div>
        @endif
        <div class="lab-row lab-gap">
            @if ($pic && $guessed)
                <button type="button" class="lab-btn pri" data-count="share_native" data-count-s="{{ $page->key() }}" data-share-pic="{{ $pic }}" data-share-text="{{ $shareText }}" data-share-url="{{ $shareUrl }}" hidden>📤 Share picture</button>
            @endif
            <a class="lab-btn" data-count="share_whatsapp" data-count-s="{{ $page->key() }}" target="_blank" rel="noopener" href="https://wa.me/?text={{ urlencode($shareText.' '.$shareUrl) }}">WhatsApp</a>
            <a class="lab-btn" data-count="share_x" data-count-s="{{ $page->key() }}" target="_blank" rel="noopener" href="https://x.com/intent/post?text={{ urlencode($shareText) }}&url={{ urlencode($shareUrl) }}">X</a>
            <button type="button" class="lab-btn" data-count="share_copy" data-count-s="{{ $page->key() }}" data-copy="{{ $shareUrl }}">Copy link</button>
            @if ($pic && $guessed)
                <a class="lab-btn" data-count="share_save" data-count-s="{{ $page->key() }}" href="{{ $pic }}" download="{{ $page->id }}-{{ $page->marketKey }}{{ $beatCrowd ? '-crowd' : '' }}.jpg">⬇ Save picture</a>
            @endif
        </div>
        <p class="m3">The link shows this card as its preview on WhatsApp and X. Past test, education only.</p>
    </x-tg.lab-overlay>
    @endif
</div>
