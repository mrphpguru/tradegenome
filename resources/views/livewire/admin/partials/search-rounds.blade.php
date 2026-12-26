{{-- The three rounds of a search: $list of [tests, name, words], $now = the round that is running (0 = none, 4 = all done). --}}
<ol class="tg-find-list">
    @foreach ($list as $i => [$tests, $name, $words])
        <li @class(['now' => $now === $i + 1, 'was' => $now > $i + 1])><span class="c">{{ $now === 0 && $i > 0 && $tests ? '≤ ' : '' }}{{ $tests }}</span><span><b>{{ $name }}</b><small>{{ $words }}</small></span></li>
    @endforeach
</ol>
