{{-- "Find a better version" (mockup 129, owner 26 Dec 2026): every test is a dot on one map of profit against worst fall; the
     tiles show the combination, four checks remove the lucky ones, and the tested dates stand on every screen. The map, the
     lines and the exam chart are drawn by resources/js/strategy-search.js from data-search. --}}
@php
    use App\Domain\PublicLab\Support\RuleDraftList;
    use App\Domain\PublicLab\Support\SearchDesk;
    use App\Domain\PublicLab\Support\SearchReport;
    use Illuminate\Support\Str;

    $btn = 'tg-find-btn';
    $chartRule = ($draft->ir['position']['instrument'] ?? null) !== 'options';  // search-luck-1 (1 Jan 2027): chart rules only
    $luckWorlds = (int) (\App\Domain\StrategyCompiler\Blocks\SearchSpace::config()['checks']['luck_worlds'] ?? 0);
    $unitRun = \App\Domain\PublicLab\Support\SearchDesk::test($draft);  // a chart rule counts in its wallet's money or in R (30 Dec 2026)
    $unit = $unitRun ? (\App\Domain\Strategy\Support\TestRunTrades::byDay($unitRun, $draft->ir)['unit'] ?? '₹') : '₹';
    $inr = fn ($v, $sign = true) => $unit === 'R' ? (($sign && $v > 0 ? '+' : '').rtrim(rtrim(number_format((float) $v, 1), '0'), '.').'R') : RuleDraftList::money((float) $v, $unit, $sign);
    $tone = fn ($v) => $v > 0 ? 'up' : ($v < 0 ? 'dn' : '');
    $num = fn ($v) => number_format((int) $v);
    if ($phase === 'before' && $desk) {
        $plan = SearchDesk::count($desk['space'], $on, $desk['rounds']);
        $total = array_sum($plan);
        $minutes = max(1, (int) ceil($total * $desk['per_test'] / 60));
        $dd = $desk['days'];
        $dates = SearchReport::dates($dd['from'], $dd['to'], $dd['priced'], $dd['missed'], $dd['exam'], false);
    }
    $same = $phase === 'before' && $desk ? SearchDesk::already($draft, $on, $desk['days']) : null;
    $second = $phase === 'before' && $desk && $desk['path'] !== [];
    [$title, $lead] = match (true) {
        $phase === 'before' && $second => ['Is there more in version '.$n.'?', 'I start from version '.$n.' and look only where there is room left.'],
        $phase === 'before' => ['Let me find a better version', 'I try many combinations on the same days, and keep only what is not luck.'],
        $phase === 'run' => [match ($step) { 'queued' => 'Starting the search', 'base' => 'The search is running', 'check' => 'Now the hard part: is it luck?', 'exam' => 'The final exam', default => $num($tested).' of '.$num($total).' tests done' },
            'You can close this page. Telegram tells you when it is ready.'],
        $end => [($alive[$levels] === 1 ? '1' : $alive[$levels]).' of '.$num($tried).' survived', 'What changed: '.$changes.'.'],
        default => ['No better version found', $r['base']['net'] > 0 ? 'No combination was better than version '.$n.' without looking like luck. Keep version '.$n.'.' : 'Changing these settings will not fix this strategy. Stop tuning it.'],
    };
    // a trade of weeks: only a few finish, so every test begins one on each day (Sentinel search.chains)
    $held = \App\Domain\StrategyCompiler\Blocks\OpenFor::long($draft->ir);
    $runs = $phase === 'done' ? $r['held'] ?? null : null;
    $checks = [
        ['Tests tried', 'All combinations'],
        ['Beat version '.$n, 'More profit, and a smaller worst fall or more profit for each rupee of it'],
        ['Sit in a safe zone', 'Their neighbours earn too, so it is not one lucky number'],
        $held ? ['Earn on most expiries', 'So one lucky month is not enough'] : ['Earn in most months', 'And on both calm days and big-move days'],
        ($phase === 'done' ? $examined || ! $end : ($dates['exam'] ?? null) !== null)
            ? ['Pass the final exam', 'Hidden days that no search has ever seen'] : ['Pass a new exam', 'On 20 new trading days, during paper trading'],
        ...($chartRule ? [['Beat pure luck', 'The same search on '.$luckWorlds.' price worlds with no edge: the winner must beat the best of each']] : []),
    ];
    $rounds = fn (array $p) => [
        [$p[0], 'One change at a time', 'Everything else stays as in version '.$n.'. This shows which settings matter.'],
        [$p[1], 'Mix only what mattered', 'The settings that moved the result, in new combinations.'],
        [$p[2], 'Small steps around the best', 'It looks at the neighbours, to find the safe zone.'],
    ];
@endphp
<div class="tg-find" data-unit="{{ $unit }}" @if ($phase === 'run') wire:poll.2s @endif>
    @vite(['resources/js/strategy-search.js', 'resources/js/test-wait.js'])
    <a href="{{ route('system.lab-requests', ['draft' => $draft->id]) }}" wire:navigate class="tg-find-back">← {{ $draft->ir['name'] ?? 'Strategy' }}, version {{ $n }}</a>
    @if ($second)
        <p class="tg-find-path">@foreach ($desk['path'] as $i => $p)<b>v{{ $p['from'] }}</b> → search {{ $i + 1 }}, {{ $num($p['tests']) }} tests → @endforeach<b>v{{ $n }}</b> → search {{ count($desk['path']) + 1 }} → ?</p>
    @endif
    <h1>{{ $title }}</h1>
    <p class="tg-find-lead">{{ $lead }}</p>

    @error('search')<p class="tg-find-note bad" role="alert">{{ $message }}</p>@enderror
    @if ($problem ?? null)<p class="tg-find-note bad" role="alert">The last search stopped. {{ $problem }}</p>@endif

    @if ($phase === 'before' && ! $desk)
        <p class="tg-find-note">A search starts from a finished backtest of this version, made by today’s rule engine. Run the backtest of version {{ $n }} first.</p>
        <a class="{{ $btn }} main" href="{{ route('system.lab-requests', ['draft' => $draft->id]) }}" wire:navigate>Open version {{ $n }}</a>
    @else
    @if ($phase === 'run')
        @php
            $at = $day ? 'Now at '.$day.'.' : 'From our own data, minute by minute.';
            [$waiting, $doing] = match ($step) {
                'queued' => ['Saved ✓ Waiting for the T40', 'It starts in a few seconds.'],
                'base' => ['Running version '.$n.' again first', $at],
                'check' => ['Skill or luck?', 'Removing the ones that only look good.'],
                'exam' => ['The final exam', $at],
                default => ['Testing '.count($map['now']).' combinations side by side', $at],
            };
        @endphp
        <x-tg.wait wire:key="wait-{{ $search->id }}" :title="$waiting" :sub="$doing" :draw="$wait['draw']" :share="$wait['share']"
            :foot="$since ? 'Running for '.$since->diffForHumans(null, true).'.' : ''"
            label="The TradeGenome eye reads each day and each test and colours it by its result."
            :tips="[
                ['Every test uses the same days', 'So a better result comes from the rule, not from luckier days.'],
                ['Costs are already counted', 'Brokerage, taxes and exchange charges are taken from every trade.'],
                ['Many tries make luck easier', 'That is why four checks remove the lucky ones at the end.'],
                ['One lucky number is not enough', 'The values beside a winner must earn too.'],
            ]" />
    @endif
    @if ($phase === 'done' && ! $end)
        <section class="tg-find-room tg-find-none" aria-label="What this search changed">
            <h2>Version {{ $n }} is unchanged</h2>
            <p class="s">Nothing was saved. {{ $tries['earned'] === 0 ? 'Not one of the '.$num($tried).' tests made money.' : $num($tries['earned']).' of '.$num($tried).' tests made money, but none of them passed the checks.' }}{{ $tries['searches'] > 1 ? ' That makes '.$tries['searches'].' searches and '.$num($tries['tests']).' tests from version '.$n.' so far.' : '' }}</p>
            <div class="tg-find-win">
                <span></span><span class="h">version {{ $n }}</span><span class="h">best try</span>
                @foreach ($tries['changed'] as [$what, $was, $is])<span>{{ $what }}</span><span class="o">{{ $was }}</span><span class="x">{{ $is }}</span>@endforeach
                <span>Profit after costs</span><span class="o">{{ $inr($r['base']['net']) }}</span><span class="x {{ $tone($best['n']) }}">{{ $inr($best['n']) }}</span>
                <span>Worst fall</span><span class="o">{{ $inr($r['base']['fall'], false) }}</span><span class="x">{{ $inr($best['f'], false) }}</span>
            </div>
            <p class="s">Why the best try was not taken: {{ $best['n'] <= 0 ? 'it still loses money.' : lcfirst($map['tests'][$r['best']]['w']) }}</p>
        </section>
    @endif
    <dl class="tg-find-dates">
        <div>
            <dt>{{ $phase === 'done' ? 'Tested on' : 'Tests run on' }}</dt>
            <dd>{{ $dates['learn'] }}</dd>
            <dd class="s">@if ($dates['days'] !== null){{ $dates['days'] }} trading days {{ $held ? 'to begin a trade on' : ($phase === 'done' ? 'that every test has prices for' : (\App\Domain\StrategyCompiler\Blocks\OptionCatalog::tradesChart($draft->ir['position'] ?? null) ? 'of chart prices' : 'with option prices')) }}{{ $runs ? ', '.$runs['expiries'].' '.Str::plural('expiry', $runs['expiries']) : '' }}{{ $dates['missed'] ? ', '.$dates['missed'].' more left out because prices were missing' : '' }}@else the same days for every test @endif</dd>
        </div>
        <div class="x">
            <dt>Final exam</dt>
            <dd>{{ $dates['exam'] ?? '20 new trading days' }}</dd>
            <dd class="s">{{ match (true) {
                $dates['exam'] === null => 'on paper, because the hidden days were already used once',
                $dates['seen'] => $r['exam']['days'].' days, used once',
                $phase === 'done' && ! $end => 'not used, so it stays fresh for your next idea',
                $phase === 'done' => 'too few of these days had prices, so the exam is on paper',
                default => 'hidden until the end',
            } }}</dd>
        </div>
    </dl>

    @if ($held)
        <p class="tg-find-note" role="note">{{ $phase === 'done' && $runs
            ? 'Every result here is the average of '.$runs['begins'].' runs, each begun on another day, and its worst fall is the worst of any run, open losses included. Begun on the first day only, version '.$n.' made '.$inr($own['net']).', as in its own backtest. '.$runs['expiries'].' expiries are little proof, so a new version must confirm it on paper.'
            : 'A trade here stays open for days or weeks, so a normal backtest finishes only a few. This search begins a trade on every day instead, and each result is the average of those runs.' }}</p>
    @endif

    <div class="tg-find-top" data-search="{{ json_encode($map) }}">
        <div @class(['tg-find-map', 'hidden' => $phase === 'run' && $map['tests'] === []])>
            <div data-find="map" wire:ignore></div>
            <p class="tg-find-cap" data-find="cap" wire:ignore></p>
        </div>

        <div class="tg-find-side" wire:key="side-{{ $phase }}-{{ $search?->id }}">
            @if ($phase === 'before')
                <div>
                    <h2>What it will try</h2>
                    <p class="s">{{ $second ? 'These are version '.$n.'’s settings. They came out of the last search, so I kept them and switched on the trade itself. Tap any to change that.' : 'These are version '.$n.'’s settings. Tap one to choose its values, or to keep it fixed.' }}</p>
                    <div class="tg-find-tiles">
                        @foreach ($desk['space'] as $s)
                            @php $c = $on[$s['id']] ?? []; @endphp
                            <button type="button" wire:key="t-{{ $s['id'] }}" wire:click="tile('{{ $s['id'] }}')" aria-expanded="{{ $edit === $s['id'] ? 'true' : 'false' }}" class="{{ $c === [] ? 'keep' : '' }}">{{ $s['name'] }}<b>{{ $s['now'] }}</b>
                                @if ($c !== [])<i aria-label="{{ count($c) }} values">@foreach ($s['values'] as $i => $v)<u @class(['t' => in_array($i, $c, true)])></u>@endforeach</i>@else<span>{{ $s['group'] === 'trade' ? 'tap to try' : 'kept fixed' }}</span>@endif</button>
                        @endforeach
                    </div>
                    @if ($edit !== null && ($s = collect($desk['space'])->firstWhere('id', $edit)))
                        <div class="tg-find-ed" wire:key="ed-{{ $edit }}">
                            <p><b>{{ $s['long'] }}</b>. Version {{ $n }} uses {{ $s['now'] }}. Tap the values it may try.</p>
                            <div class="chips">@foreach ($s['values'] as $i => $v)<button type="button" wire:key="v-{{ $edit }}-{{ $i }}" wire:click="value('{{ $edit }}', {{ $i }})" aria-pressed="{{ in_array($i, $on[$edit], true) ? 'true' : 'false' }}">{{ $v['label'] }}</button>@endforeach</div>
                            <button type="button" class="lk" wire:click="whole('{{ $edit }}')">{{ $on[$edit] !== [] ? 'Keep it fixed at '.$s['now'] : 'Try all of them' }}</button>
                        </div>
                    @endif
                </div>
                <div class="tg-find-acts">
                    <button type="button" class="{{ $btn }} main" wire:click="start" wire:loading.attr="disabled" @disabled($total === 0 || $same)><span wire:loading wire:target="start">Starting…</span><span wire:loading.remove wire:target="start">{{ $same ? 'Already tried, choose other values' : ($total ? 'Start up to '.$num($total).' tests, about '.$minutes.' '.Str::plural('minute', $minutes).($chartRule && $luckWorlds ? ', more if it finds a winner' : '') : 'Choose something to try') }}</span></button>
                    @if ($same)<p class="tg-find-note" role="status">You ran exactly these {{ $num($same->tests) }} tests on the same days on {{ $same->finished_at->timezone('Asia/Kolkata')->format('j M, H:i') }} IST. The answer would be the same. Tap a tile above to change what it may try.</p>@endif
                    <p class="s">A day that one of the tests has no prices for is left out for all of them, so they are always compared on the same days.</p>
                    @if ($desk['used'] > 0)<p class="s">With these, up to {{ $num($desk['used'] + $total) }} tests will have used the same days. The more tries, the easier luck gets in, so a new version must beat version {{ $n }} clearly.</p>@endif
                    @if ($again)<button type="button" class="{{ $btn }}" wire:click="$set('again', false)">Back to the last result</button>@endif
                </div>
                <div><h2>How it picks the next combination</h2>@include('livewire.admin.partials.search-rounds', ['list' => $rounds($plan), 'now' => 0])</div>
                <div><h2>What a winner must do</h2>@include('livewire.admin.partials.search-checks', ['from' => 1, 'alive' => null, 'press' => false])</div>
            @elseif ($phase === 'run')
                <div>
                    <h2>This combination</h2>
                    <div class="tg-find-tiles live" wire:ignore>
                        @foreach ($search->plan['settings'] as $s)
                            @if ($s['chosen'] !== [] || $s['group'] === 'settings')<div data-tile="{{ $s['id'] }}" data-own="{{ $s['now'] }}" class="{{ $s['chosen'] === [] ? 'keep' : '' }}">{{ $s['name'] }}<b>{{ $s['now'] }}</b></div>@endif
                        @endforeach
                    </div>
                    <p class="s">{{ match ($step) { 'queued' => 'It starts in a few seconds.', 'base' => 'Running version '.$n.' again first, to compare with.', 'check' => 'Removing the ones that only look good.', 'exam' => 'The best ones meet the hidden days, once.', default => 'Now at '.($day ?? 'the first day').'. It tests '.count($map['now']).' combinations side by side, day by day.' } }}</p>
                </div>
                <div><h2>How it picks the next one</h2>@include('livewire.admin.partials.search-rounds', ['list' => $rounds($plan), 'now' => in_array($step, ['check', 'exam'], true) ? 4 : $round])</div>
                <button type="button" class="{{ $btn }}" wire:click="stop" wire:confirm="Stop this search? What it has tried so far is not kept.">Stop the search</button>
            @elseif (! $end)
                <div class="tg-find-acts">
                    @if (collect($room)->contains('says', 'not tried yet'))
                        <p class="s">Times and limits were not the problem. A bought hedge or strikes further away change the risk itself.</p>
                        <button type="button" class="{{ $btn }} main" wire:click="retry">Search again, also the trade</button>
                    @else
                        <p class="s">Times, limits and the trade itself were all tried. Searching again on the same days will not help. Try another market or another idea.</p>
                        <button type="button" class="{{ $btn }}" wire:click="retry">Choose other values and search again</button>
                    @endif
                    <button type="button" class="{{ $btn }}" wire:click="archive" wire:confirm="Archive version {{ $n }}? You can restore it from the list.">Archive version {{ $n }}</button>
                </div>
                <div><h2>How they went out</h2>@include('livewire.admin.partials.search-checks', ['from' => 0, 'press' => true])</div>
            @else
                @if ($failed)<p class="tg-find-note bad" role="alert">These same settings already sat the final exam and did not pass. On {{ \App\Domain\PublicLab\Support\SearchReport::range($failed['from'], $failed['to']) }} they made {{ $inr($failed['net']) }}, version {{ $failed['version'] }} made {{ $inr($failed['base']) }}. So it is not shown to be better than version {{ $failed['version'] }}.</p>@endif
                <div class="tg-find-win">
                    <span></span><span class="h">version {{ $n }}</span><span class="h">version {{ $next }}</span>
                    <span>Profit after costs</span><span class="o">{{ $inr($r['base']['net']) }}</span><span class="x {{ $tone($best['n']) }}">{{ $inr($best['n']) }}</span>
                    <span>Worst fall</span><span class="o">{{ $inr($r['base']['fall'], false) }}</span><span class="x">{{ $inr($best['f'], false) }}</span>
                </div>
                @if (count($own['left'] ?? []) > 0)<p class="s">Both on the same {{ $dates['days'] }} days. On all its {{ $own['days'] }} days version {{ $n }} made <span class="n">{{ $inr($own['net']) }}</span>, as on its own page.</p>@endif
                <div class="tg-find-acts">
                    @if ($saved)
                        <a class="{{ $btn }} main" href="{{ route('system.lab-requests', ['draft' => $saved]) }}" wire:navigate>Open version {{ $next }}</a>
                    @else
                        <button type="button" class="{{ $btn }} main" wire:click="save" wire:loading.attr="disabled">Save as version {{ $next }}</button>
                    @endif
                </div>
                <div class="tg-find-room">
                    <h2>Is there more to find?</h2>
                    <dl>@foreach ($room as $x)<div><dt>{{ $x['name'] }}<span>{{ $x['says'] }}</span></dt><dd><u style="width: {{ $x['left'] }}%"></u></dd></div>@endforeach</dl>
                    @if (collect($room)->every(fn ($x) => $x['says'] === 'little left'))
                        <p class="s">More tests on the same days would mostly find luck, so new days help more now.</p>
                    @endif
                    <button type="button" class="{{ $btn }}" wire:click="save(true)" wire:loading.attr="disabled">Search further from version {{ $next }}</button>
                </div>
                <div><h2>How the others went out</h2>@include('livewire.admin.partials.search-checks', ['from' => 0, 'press' => true])</div>
            @endif
        </div>
    </div>

    @if ($phase === 'done')
        <section wire:key="lanes-{{ $search->id }}">
            <h2>{{ $end ? 'What to change, and how far it is safe' : 'Why the best try is not real' }}</h2>
            <p class="s">{{ $end ? 'Slide along a line. Inside the green zone it still earns, so a small difference in live trading does not break it.' : 'The best try was '.lcfirst($changes).' with '.$inr($best['n']).'. '.$map['tests'][$r['best']]['w'] }}</p>
            <div class="tg-find-lanes" wire:ignore>
                @foreach ($lanes as $l)
                    <div data-lane="{{ json_encode(['labels' => $l['labels'], 'nets' => $l['nets'], 'zone' => $end ? $l['zone'] : null, 'at' => $l['at']]) }}">
                        <h3>{{ $l['long'] }}</h3>
                        <p class="chg"><s>{{ $l['now'] }}</s> → {{ $l['labels'][$l['at']] }}</p>
                        <div class="g"><input type="range" min="0" max="{{ count($l['labels']) - 1 }}" value="{{ $l['at'] }}" aria-label="{{ $l['long'] }}"><svg></svg></div>
                        <p class="rd"></p>
                    </div>
                @endforeach
            </div>
            @if ($flat !== [])<p class="tg-find-flat">{{ Str::ucfirst(Str::replaceLast(', ', ' and ', implode(', ', $flat))) }} made almost no difference{{ $end ? ', so '.(count($flat) > 1 ? 'they stay' : 'it stays').' as in version '.$n : '' }}.</p>@endif
        </section>
        @if ($end)
            <section wire:key="exam-{{ $search->id }}-{{ $next }}">
                <h2>{{ $examined ? 'It also earned on days it had never seen' : ($failed ? 'Version '.$next.' did not pass its exam' : 'Version '.$next.' still has its exam ahead') }}</h2>
                <p class="s">@if ($r['big'] !== null)On the learning days it made <span class="n">{{ $inr($r['calm']) }}</span> on calm days and <span class="n">{{ $inr($r['big']) }}</span> on big-move days.@endif
                    @if ($examined) In the exam it made <span class="n">{{ $inr(collect($r['exam']['tries'])->firstWhere(0, $r['winner'])[1]) }}</span>, version {{ $n }} <span class="n">{{ $inr($r['exam']['base']) }}</span>.
                    @elseif ($failed) The hidden days were its test, and version {{ $failed['version'] }} did better on them.
                    @else An exam seen once is no longer an exam, and the hidden days are used or too few. So version {{ $next }} trades on paper for 20 new trading days, about a month, before you trust it.@endif</p>
                <div data-exam="{{ json_encode(['learn' => $r['learn'], 'exam' => $r['exam']['series'] ?? [], 'base' => 'version '.$n, 'win' => 'version '.$next, 'from' => $dates['learn'], 'to' => $examined ? $dates['exam'] : null]) }}" wire:ignore></div>
                @php $months = array_merge(array_map(fn ($m) => [...$m, false], $r['months']), array_map(fn ($m) => [...$m, true], $r['exam']['months'] ?? [])); @endphp
                <div class="tg-find-months" style="grid-template-columns: repeat({{ count($months) }}, minmax(0, 1fr))">@foreach ($months as [$m, $v, $d, $x])<div @class(['x' => $x])><span>{{ \Carbon\CarbonImmutable::parse($m.'-01')->format('M') }}</span><b class="{{ $tone($v) }}">{{ ($v > 0 ? '+' : ($v < 0 ? '−' : '')).($unit === '₹' ? number_format(abs($v) / 1000, 1) : number_format(abs($v), $unit === 'R' ? 1 : 0)) }}</b></div>@endforeach</div>
                <p class="s">Version {{ $next }} by month, {{ $unit === '₹' ? 'in ₹ thousand' : 'in '.$unit }}. Next it must prove itself on paper, before any real money.</p>
            </section>
        @endif
    @endif
    @endif
</div>
