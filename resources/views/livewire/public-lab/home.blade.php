<div>
    <x-tg.lab-top :home="true"><span>Paper trades shown 1 day late · Indian markets 30+ days late</span></x-tg.lab-top>

    <main class="lab-main">
        <section class="lab-card">
            <h1>Strategies from YouTube and social media, tested on real data</h1>
            <p class="m2">Each rule is written down as numbered steps, tested with fees, compared with random entries and then followed on paper in public. Results that lost stay on the list.</p>
            <div class="lab-row">
                <button type="button" class="lab-btn pri" data-open="queue">🗳 Request a test</button>
                <span class="m3">{{ count($rows) }} {{ \Illuminate\Support\Str::plural('strategy', count($rows)) }} @if ($publishedAt) · updated {{ $publishedAt->timezone('Asia/Kolkata')->format('j M, H:i') }} IST @endif</span>
            </div>
        </section>

        <section class="lab-card" aria-labelledby="lb">
            <div class="lab-row lab-between">
                <h2 id="lb">Leaderboard · net R after fees</h2>
                <div class="lab-row lab-chips" role="group" aria-label="Market">
                    <button type="button" class="lab-btn" wire:click="$set('market', '')" aria-pressed="{{ $market === '' ? 'true' : 'false' }}">All</button>
                    @foreach ($markets as $m => $label)
                        <button type="button" class="lab-btn" wire:click="$set('market', '{{ $m }}')" aria-pressed="{{ $market === $m ? 'true' : 'false' }}">{{ $label }}</button>
                    @endforeach
                </div>
            </div>
            @if ($rows === [])
                <p class="lab-empty">Not enough data yet (n = 0): the first results appear here once they are published.</p>
            @else
                <div class="lab-scroll"><table class="lab-board">
                    <thead><tr><th><span class="sr-only">Picture</span></th><th>Strategy</th><th class="r">Backtest</th><th class="r">Paper</th><th>Delay</th></tr></thead>
                    <tbody>
                        @foreach ($rows as $s)
                            @php($seen = in_array($s->key(), $guessed, true))
                            <tr>
                                <td class="lab-cover-cell">@if ($s->coverThumb)<a href="{{ route('publiclab.strategy', ['market' => $s->market, 'id' => $s->id]) }}" tabindex="-1" aria-hidden="true"><img class="lab-thumb{{ $seen ? '' : ' locked' }}" src="{{ route('publiclab.cover', ['market' => $s->market, 'id' => $s->id, 'size' => 'thumb', 'v' => $publishedAt?->getTimestamp()]) }}" width="480" height="270" loading="lazy" alt=""></a>@endif</td>
                                <td><a href="{{ route('publiclab.strategy', ['market' => $s->market, 'id' => $s->id]) }}">{{ $s->name }}</a><br><span class="m3">{{ $s->marketLabel() }}@if ($s->timeframe) · {{ $s->timeframe }}@endif</span></td>
                                @if ($s->testing())
                                    <td class="r" colspan="2"><span class="lab-badge lock">🧪 In the test queue</span> <span class="m3">rules fixed, result to come</span></td>
                                @elseif ($seen)
                                    @php($badge = $s->verdict ? \App\Domain\PublicLab\DTOs\LabStrategyPage::badge($s->verdict) : null)
                                    <td class="r lab-num"><span class="lab-ph">Backtest </span><b class="mono {{ ($s->backtest->netR ?? 0) >= 0 ? 'up' : 'dn' }}">{{ $s->backtest->netR === null ? '—' : sprintf('%+.1f', $s->backtest->netR) }}</b><small> R · {{ $s->backtest->trades }} trades</small>@if ($badge)<br><span class="lab-badge {{ $badge['tone'] }}" title="{{ collect([$badge['words'], $badge['basis']])->filter()->implode(' · ') }}">{{ $badge['text'] }}</span>@endif</td>
                                    <td class="r lab-num">@if ($s->paper->trades > 0 && $s->paper->netR !== null)<span class="lab-ph">Paper </span><b class="mono">{{ sprintf('%+.1f', $s->paper->netR) }}</b><small> R · {{ $s->paper->trades }} {{ \Illuminate\Support\Str::plural('trade', $s->paper->trades) }}</small>@elseif (! $s->onPaper)<span class="m3">Not on paper</span>@else<span class="m3">Paper: no trades yet</span>@endif</td>
                                @else
                                    <td class="r" colspan="2"><a class="lab-chip" href="{{ route('publiclab.strategy', ['market' => $s->market, 'id' => $s->id]) }}">🔒 Guess first</a> <span class="m3">{{ $s->backtest->trades }} trades tested</span></td>
                                @endif
                                <td><x-tg.lab-tag :tag="$s->tag" /></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table></div>
            @endif
        </section>
    </main>
    <footer class="lab-foot">{{ config('public_lab.disclaimer') }} We test rules as written, never judge people. <x-tg.lab-links /></footer>

    <x-tg.lab-overlay id="queue" title="Request a test + vote">
        <form wire:submit="requestTest">
            <label class="f">Public video or post link<input type="url" wire:model="requestUrl" placeholder="https://youtube.com/…" required></label>
            @error('requestUrl')<div class="lab-err">{{ $message }}</div>@enderror
            <label class="f">Your name for the credit (optional)<input type="text" wire:model="creditName" maxlength="40"></label>
            <button type="submit" class="lab-btn pri">Request</button>
            @if ($requestDone)<p class="m2" role="status">{{ $requestDone }}</p>@endif
        </form>
        @if ($tested !== [])
            <h3>Tested because you asked</h3>
            @foreach ($tested as $t)
                <div class="lab-cm"><a href="{{ route('publiclab.strategy', ['market' => $t['page']->market, 'id' => $t['page']->id]) }}"><b>{{ $t['page']->name }}</b></a> · {{ $t['page']->marketLabel() }}<br>
                    <span class="m3">tested because {{ $t['request']->votes }} of you asked @if ($t['request']->credit_name)· first asked by {{ $t['request']->credit_name }}@endif</span></div>
            @endforeach
        @endif
        <h3>Queue: the most votes are tested next</h3>
        @forelse ($queue as $i => $q)
            <div class="lab-cm lab-row lab-between">
                <span><b>#{{ $i + 1 }}</b> <a href="{{ $q->url }}" rel="noopener nofollow ugc" target="_blank">{{ \Illuminate\Support\Str::limit(preg_replace('~^https://~', '', $q->url), 48) }}</a><br>
                    <span class="m3">{{ $q->status->label() }} · {{ $q->votes }} {{ \Illuminate\Support\Str::plural('vote', $q->votes) }}@if ($q->credit_name) · first asked by {{ $q->credit_name }}@endif @isset($mine[$q->id])· <b>yours, #{{ $mine[$q->id] }} in the line</b>@endisset</span></span>
                @if (in_array($q->id, $voted, true))
                    <span class="lab-chip">✓ Voted</span>
                @else
                    <button type="button" class="lab-chip" wire:click="vote({{ $q->id }})">▲ Vote</button>
                @endif
            </div>
        @empty
            <p class="lab-empty">No requests yet. Be the first.</p>
        @endforelse
    </x-tg.lab-overlay>

    @if (in_array($open, ['queue', 'how'], true))
        <span data-open-on-load="{{ $open }}" hidden></span>
    @endif
</div>
