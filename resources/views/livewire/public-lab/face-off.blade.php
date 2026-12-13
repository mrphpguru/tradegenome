@php
    $ist = fn ($ms, $f = 'j M') => \Illuminate\Support\Carbon::createFromTimestampMs((int) $ms)->timezone('Asia/Kolkata')->format($f);
    $r = fn ($v) => $v === null ? '–' : (($v > 0 ? '+' : '').number_format((float) $v, 1).'R');
    $page = fn ($s) => isset($s['id'], $s['market']) ? route('publiclab.strategy', ['market' => $s['market'], 'id' => $s['id']]) : null;
@endphp
<div>
    <x-tg.lab-top><span>Face-off</span></x-tg.lab-top>
    <main class="lab-main lab-prose">
        <section class="lab-card">
            <h1>🥊 Face-off: pick the winner</h1>
            <p class="m2">Two tested rules on the same market, both on paper for the same days. Pick the one you think ends the round with more R after fees, before the round starts. The paper record decides. Points only, nothing to win or pay.</p>
            @if ($settled)
                <p><b>Your points: {{ $points }} of {{ $settled }}</b></p>
            @endif
        </section>

        @foreach ([['Picks open', $open], ['Running now', $running], ['Finished rounds', $past]] as [$label, $list])
            @foreach ($list as $round)
                <section class="lab-card" wire:key="round-{{ $round['id'] }}">
                    <p class="m3">{{ $label }}</p>
                    <h2>{{ $round['title'] ?? $round['id'] }}</h2>
                    <p class="m2">
                        {{ $ist($round['from_ms']) }} to {{ $ist($round['to_ms'], 'j M Y') }}.
                        @if ($now < (int) $round['picks_close_ms'])
                            Picks close {{ $ist($round['picks_close_ms'], 'j M, g:i A') }} IST.
                        @elseif (! ($round['final'] ?? false))
                            Picks are closed. Paper results show 1 day late.
                        @else
                            Final result.
                        @endif
                    </p>

                    @foreach ($round['pairs'] as $pair)
                        @php
                            $key = $round['id'].'|'.$pair['id'];
                            $pick = $mine[$key] ?? null;
                            $c = $crowd[$key] ?? null;
                            $res = $pair['result'] ?? [];
                            $winner = $res['winner'] ?? null;
                            $canPick = $now < (int) $round['picks_close_ms'] && $pick === null;
                            $showCrowd = $c && $c['n'] && ($pick !== null || ! $canPick);
                        @endphp
                        <div class="lab-faceoff" wire:key="pair-{{ $key }}">
                            <p class="m3">{{ $pair['market_name'] ?? $pair['market'] ?? '' }}</p>
                            <div class="lab-faceoff-sides">
                                @foreach (['a', 'b'] as $side)
                                    @php($s = $pair[$side])
                                    <div @class(['lab-faceoff-side', 'win' => $winner === $side, 'mine' => $pick === $side])>
                                        <b>@if ($page($s))<a href="{{ $page($s) }}">{{ $s['name'] ?? $s['key'] }}</a>@else{{ $s['name'] ?? $s['key'] }}@endif</b>
                                        @if (isset($res[$side.'_r']) || isset($s['net_r']))
                                            @php($rv = $res[$side.'_r'] ?? $s['net_r'] ?? null)
                                            <span class="lab-faceoff-r {{ $rv > 0 ? 'up' : ($rv < 0 ? 'dn' : '') }}">{{ $r($rv) }}</span>
                                            <span class="m3">{{ (int) ($res[$side.'_n'] ?? $s['trades'] ?? 0) }} {{ \Illuminate\Support\Str::plural('paper trade', (int) ($res[$side.'_n'] ?? $s['trades'] ?? 0)) }}@if (isset($s['win_pct'])) · {{ $s['win_pct'] }} % won @endif</span>
                                        @endif
                                        @if ($winner === $side)<span class="lab-badge yes">🏆 Won this round</span>@endif
                                        @if ($canPick)
                                            <button type="button" class="lab-btn pri" wire:click="pick('{{ $round['id'] }}', '{{ $pair['id'] }}', '{{ $side }}')">Pick this one</button>
                                        @elseif ($pick === $side)
                                            <span class="lab-chip">Your pick</span>
                                        @endif
                                    </div>
                                    @if ($side === 'a')<span class="lab-faceoff-vs" aria-hidden="true">vs</span>@endif
                                @endforeach
                            </div>
                            @if ($winner === 'tie')<p class="m2">Tie: same R and the same number of losing trades.</p>@endif
                            @if ($showCrowd)
                                @php($pa = (int) round(100 * $c['a'] / $c['n']))
                                <div class="lab-bar" role="img" aria-label="{{ $pa }} % picked {{ $pair['a']['name'] ?? 'the first' }}"><i style="width: {{ $pa }}%"></i></div>
                                <p class="m3">Crowd: {{ $pa }} % picked {{ $pair['a']['name'] ?? 'the first' }}, {{ 100 - $pa }} % picked {{ $pair['b']['name'] ?? 'the second' }} ({{ $c['n'] }} {{ \Illuminate\Support\Str::plural('pick', $c['n']) }}).</p>
                            @endif
                        </div>
                    @endforeach
                </section>
            @endforeach
        @endforeach

        @if ($open === [] && $running === [] && $past === [])
            <p class="lab-empty">The first round is on its way.</p>
        @endif
        <section class="lab-card">
            <h2>How a round is decided</h2>
            <p class="m2">Both rules trade on paper exactly as written, fees included. At the end of the round the higher total R wins; on equal R, the one with fewer losing trades. Paper trades show 1 day late, so the final result appears the day after the round ends.</p>
        </section>
    </main>
    <footer class="lab-foot">{{ config('public_lab.disclaimer') }} A face-off compares past paper records; it is not advice. <x-tg.lab-links /></footer>
</div>
