{{-- The crypto view's six steps (owner 23 Dec 2026, mockup 122 v2): Market · Start · Which way · How much · Exit · Check.
     Done steps are ticked and open on a tap; NSE and MCX keep their own step line. --}}
@php
    $steps = ['market' => 'Market', 'start' => 'Start', 'way' => 'Which way', 'size' => 'How much', 'exit' => 'Exit', 'review' => 'Check'];
    $cur = array_search($stage, array_keys($steps), true);
@endphp
<ol class="tg-rv-stages tg-st-steps" aria-label="Your steps">
    @foreach (array_keys($steps) as $i => $key)
        <li class="{{ $i < $cur ? 'done' : '' }} {{ $i === $cur ? 'cur' : '' }}" @if ($i === $cur) aria-current="step" @endif>
            @if ($i < $cur)
                <button type="button" wire:click="goStep('{{ $key }}')"><b>✓</b>{{ $steps[$key] }}</button>
            @else
                <b>{{ $i + 1 }}</b>{{ $steps[$key] }}
            @endif
        </li>
    @endforeach
</ol>
