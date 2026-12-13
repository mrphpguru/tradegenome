@php
    $pic = fn ($f) => route('publiclab.concept.picture', ['slug' => $lesson['slug'], 'file' => basename($f)]);
    $quiz = $lesson['quiz'] ?? [];
@endphp
<div>
    <x-tg.lab-top><span>Learn · {{ $lesson['title'] }}</span></x-tg.lab-top>
    <main class="lab-main lab-prose">
        <section class="lab-card">
            <p class="m3"><a href="{{ route('publiclab.learn.index') }}">📚 All lessons</a></p>
            <h1>{{ $lesson['title'] }}</h1>
            <p class="m2">{{ $lesson['summary'] ?? '' }}</p>
        </section>

        @foreach ($lesson['sections'] ?? [] as $i => $sec)
            <section class="lab-card">
                @if (! empty($sec['h']))<h2>{{ $sec['h'] }}</h2>@endif
                <p>{{ $sec['text'] ?? '' }}</p>
                @if ($i === 0 && ! empty($lesson['pictures']))
                    @foreach ($lesson['pictures'] as $p)
                        <figure class="lab-lesson-pic">
                            <img class="lt" src="{{ $pic($p['light']) }}" alt="{{ $p['caption'] ?? $lesson['title'] }}" width="{{ $p['w'] ?? 800 }}" height="{{ $p['h'] ?? 450 }}" loading="lazy">
                            <img class="dk" src="{{ $pic($p['dark']) }}" alt="{{ $p['caption'] ?? $lesson['title'] }}" width="{{ $p['w'] ?? 800 }}" height="{{ $p['h'] ?? 450 }}" loading="lazy">
                            <figcaption class="m2">{{ $p['caption'] ?? '' }}
                                @if (! empty($p['entry_ms']) && ! empty($p['id']) && ! empty($p['market']))
                                    <a class="lab-chip" href="{{ route('publiclab.trade', ['market' => $p['market'], 'id' => $p['id'], 'entryMs' => $p['entry_ms']]) }}">▶ Play this trade</a>
                                @endif
                            </figcaption>
                        </figure>
                    @endforeach
                @endif
            </section>
        @endforeach

        @if ($quiz !== [])
            <section class="lab-card" id="quiz">
                <h2>Quick quiz</h2>
                @foreach ($quiz as $qi => $q)
                    @php($mine = $picked[$qi] ?? null)
                    <div class="lab-quiz" wire:key="q{{ $qi }}">
                        <p><b>{{ $qi + 1 }}. {{ $q['q'] }}</b></p>
                        <div class="lab-quiz-opts">
                            @foreach ($q['options'] ?? [] as $oi => $o)
                                @php($state = $mine === null ? '' : ($oi === (int) $q['answer'] ? 'ok' : ($oi === $mine ? 'no' : '')))
                                <button type="button" class="lab-btn {{ $state }}" wire:click="pick({{ $qi }}, {{ $oi }})" @disabled($mine !== null) aria-pressed="{{ $mine === $oi ? 'true' : 'false' }}">{{ $state === 'ok' ? '✓ ' : ($state === 'no' ? '✗ ' : '') }}{{ $o }}</button>
                            @endforeach
                        </div>
                        @if ($mine !== null)
                            @php($c = $crowd[$qi] ?? null)
                            <p class="m2" role="status">{{ $mine === (int) $q['answer'] ? 'Right.' : 'Not quite.' }} {{ $q['why'] ?? '' }}@if ($c && $c->n) <span class="m3">· {{ (int) round(100 * $c->ok / $c->n) }} % of {{ $c->n }} got this right.</span>@endif</p>
                        @endif
                    </div>
                @endforeach
                @if (count($picked) === count($quiz))
                    <p><b>Your score: {{ $score }} of {{ count($quiz) }}.</b></p>
                @endif
            </section>
        @endif

        @if (! empty($lesson['strategies']))
            <section class="lab-card">
                <h2>Tested rules that use it</h2>
                <div class="lab-chips">
                    @foreach ($lesson['strategies'] as $s)
                        <a class="lab-chip" href="{{ route('publiclab.strategy', ['market' => $s['market'], 'id' => $s['id']]) }}">{{ $s['name'] ?? $s['id'] }}</a>
                    @endforeach
                </div>
            </section>
        @endif
        @if ($next && $next['slug'] !== $lesson['slug'])
            <p><a class="lab-btn pri" href="{{ route('publiclab.learn', ['slug' => $next['slug']]) }}">Next lesson: {{ $next['title'] }} ›</a></p>
        @endif
    </main>
    <footer class="lab-foot">{{ config('public_lab.disclaimer') }} Lessons describe past tests and ideas; they are not advice. <x-tg.lab-links /></footer>
</div>
