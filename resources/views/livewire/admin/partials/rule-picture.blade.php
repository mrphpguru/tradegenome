{{-- The rule as a picture (mockup 118): shapes from App\Domain\StrategyCompiler\Blocks\RulePicture. Needs $pic. Tokens only. --}}
@php
    $stroke = ['ink' => 'var(--tg-ink)', 'ink2' => 'var(--tg-ink-2)', 'accent' => 'var(--tg-accent)', 'box' => 'var(--tg-accent)', 'go' => 'var(--tg-go)',
        'stop' => 'var(--tg-stop)', 'up' => 'var(--tg-up)', 'dn' => 'var(--tg-dn)', 'miss' => 'var(--tg-stop)', 'rule' => 'var(--tg-rule-2)'];
    $r = fn ($v) => round((float) $v, 1);
@endphp
<div class="overflow-x-auto rounded-xl border border-slate-200 bg-slate-50">
    <svg viewBox="0 0 {{ $pic['w'] }} {{ $pic['h'] }}" class="block h-auto w-full min-w-[30rem] lg:min-w-0" role="img" aria-label="A sketch of the rule: each numbered part is a step, then the entry, the stop and the target. Red dashed parts are missing.">
        @foreach ($pic['shapes'] as $s)
            @switch($s['t'])
                @case('rect')
                    <rect x="{{ $r($s['x']) }}" y="{{ $r($s['y']) }}" width="{{ $r($s['w']) }}" height="{{ $r($s['h']) }}"
                          @if ($s['tone'] === 'miss') fill="none" stroke="{{ $stroke['miss'] }}" stroke-width="2" stroke-dasharray="6 5"
                          @else fill="var(--tg-accent-bg)" stroke="{{ $stroke['box'] }}" stroke-width="1.5" @endif />
                    @break
                @case('line')
                    <line x1="{{ $r($s['x1']) }}" y1="{{ $r($s['y1']) }}" x2="{{ $r($s['x2']) }}" y2="{{ $r($s['y2']) }}" stroke="{{ $stroke[$s['tone']] }}"
                          stroke-width="{{ ($s['wide'] ?? false) ? 2 : 1 }}" @if ($s['dash'] ?? null) stroke-dasharray="{{ $s['dash'] }}" @endif />
                    @break
                @case('path')
                    <path d="{{ $s['d'] }}" fill="none" stroke="{{ $stroke[$s['tone']] }}" stroke-width="{{ $s['w'] }}" stroke-linejoin="round" stroke-linecap="round" />
                    @break
                @case('candle')
                    @php $top = min($s['o'], $s['c']); $h = max(3, abs($s['o'] - $s['c'])); @endphp
                    <line x1="{{ $r($s['x'] + 6) }}" y1="{{ $r(min($s['h'], $s['l'])) }}" x2="{{ $r($s['x'] + 6) }}" y2="{{ $r(max($s['h'], $s['l'])) }}" stroke="{{ $stroke[$s['tone']] }}" stroke-width="2" />
                    <rect x="{{ $r($s['x']) }}" y="{{ $r($top) }}" width="12" height="{{ $r($h) }}" fill="{{ $stroke[$s['tone']] }}" />
                    @break
                @case('dot')
                    <circle cx="{{ $r($s['x']) }}" cy="{{ $r($s['y']) }}" r="5" fill="{{ $stroke[$s['tone']] }}" />
                    @break
                @case('num')
                    <circle cx="{{ $r($s['x']) }}" cy="{{ $r($s['y']) }}" r="11" fill="var(--tg-s1)" stroke="{{ $stroke['accent'] }}" stroke-width="1.5" />
                    <text x="{{ $r($s['x']) }}" y="{{ $r($s['y'] + 4) }}" text-anchor="middle" fill="{{ $stroke['accent'] }}" font-size="11" font-weight="700" font-family="Geist Mono, ui-monospace, monospace">{{ $s['s'] }}</text>
                    @break
                @case('text')
                    <text x="{{ $r($s['x']) }}" y="{{ $r($s['y']) }}" fill="{{ $stroke[$s['tone']] }}" font-size="13" @if (($s['anchor'] ?? null) === 'end') text-anchor="end" @endif
                          @if (in_array($s['tone'], ['accent', 'stop', 'go', 'miss'], true)) font-weight="600" @endif>{{ $s['s'] }}</text>
                    @break
            @endswitch
        @endforeach
    </svg>
</div>
