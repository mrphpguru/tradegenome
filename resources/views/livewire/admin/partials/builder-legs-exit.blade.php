{{-- 2 · Each leg on its own (owner 26 Dec 2026, mockup 126; NSE and MCX). $lx = StrategyBuilder::legRulesView(). Two legs show
     as cards; from three on, short rows with one setting for the sold and one for the bought legs. One is open at a time. --}}
@php
    $lib = \App\Domain\StrategyCompiler\Blocks\OptionCatalog::legExits();
    $n = count($lx['legs']);
    $rowsOf = [...$lx['groups'], ...$lx['legs']];
    $isOpen = fn (string $s) => $legOpen === $s || ($legOpen === 'saved' && ($n === 2 || $s === ($rowsOf[0]['scope'] ?? null)));
    $toggle = fn (string $s) => ! $isOpen($s) ? "'{$s}'" : ($legOpen === 'saved' && $n === 2 ? ($s === '1' ? "'2'" : "'1'") : 'null');
@endphp
<section class="tg-st-card" aria-labelledby="ex-legs" data-legs-exit>
    <h2 id="ex-legs"><span class="tg-st-n">2</span>Each leg on its own</h2>
    <p class="tg-st-help">A leg that closes here books its own profit or loss.</p>
    <div class="tg-lg-mode"><div class="tg-bseg" role="group" aria-label="Each leg on its own">
        @foreach (['off' => 'Off', 'all' => 'Same for all', 'own' => $n > 2 ? 'By leg' : 'Different'] as $m => $t)
            <button type="button" wire:click="setLegMode('{{ $m }}')" aria-pressed="{{ $lx['mode'] === $m ? 'true' : 'false' }}">{{ $t }}</button>
        @endforeach
    </div></div>
    @if ($lx['mode'] === 'all')
        <div class="tg-lg-wrap"><div class="tg-lg-legs"><div class="tg-lg">
            <div class="tg-lg-head"><b>Every {{ collect($lx['legs'])->contains('future', true) ? 'option leg' : 'leg' }}</b><small>{{ collect($lx['legs'])->reject(fn ($l) => $l['future'])->map(fn ($l) => ucfirst($l['side'] === 'buy' ? 'buy ' : 'sell ').$l['what'])->unique()->implode(' · ') }}</small></div>
            @include('livewire.admin.partials.builder-leg-rule', ['scope' => 'all', 'rule' => $lx['all'], 'side' => 'sell', 'future' => false, 'others' => 'Others', 'alone' => $n < 2])
        </div></div></div>
    @elseif ($lx['mode'] === 'own')
        <div class="tg-lg-wrap"><div @class(['tg-lg-legs', 'two' => $n === 2])>
            @foreach ($rowsOf as $l)
                @php $open = $isOpen($l['scope']); $group = ! ctype_digit($l['scope']); $other = $n === 2 && ! $group ? $lx['legs'][$l['scope'] === '1' ? 1 : 0]['what'] : null; @endphp
                <div @class(['tg-lg', 'group' => $group, 'shut' => ! $open]) wire:key="leg-{{ $l['scope'] }}">
                    <button type="button" class="tg-lg-head" aria-expanded="{{ $open ? 'true' : 'false' }}" wire:click="$set('legOpen', {{ $toggle($l['scope']) }})">
                        <b>{{ $l['name'] }}</b>@unless ($group)<small>{{ $l['where'] }}</small>@endunless
                        <small class="w">{{ $l['words'] }}@if ($n > 2 && ($l['own'] ?? false)) · <b>its own setting</b>@endif</small>
                    </button>
                    @if ($l['unguards'] ?? false)
                        <div class="tg-lg-warn" role="note"><p><b>This leg protects a sold one.</b> If it closes first, your risk and margin jump.</p>
                            <button type="button" class="tg-bpick" wire:click="resetLeg('{{ $l['scope'] }}', true)">Keep it open</button>
                            @if (isset($l['rule']['stop']) || isset($l['rule']['trail']))<button type="button" class="tg-bpick" wire:click="setLeg('{{ $l['scope'] }}', 'then', 'close')">Close the others with it</button>@endif</div>
                    @endif
                    @if ($open || $n === 2)
                        <div class="tg-lg-body">
                        @include('livewire.admin.partials.builder-leg-rule', ['scope' => $l['scope'], 'rule' => $l['rule'], 'side' => $l['side'], 'future' => $l['future'], 'others' => $other !== null && strlen($other) < 8 ? ucfirst($other) : 'Others', 'alone' => $n < 2])
                        @if ($n > 2 && ($l['own'] ?? false) && ! $l['future'])
                            <div class="tg-lg-foot"><button type="button" class="tg-bpick" wire:click="resetLeg('{{ $l['scope'] }}')">Same as the other {{ $l['side'] === 'buy' ? 'bought' : 'sold' }} legs</button></div>
                        @endif
                        </div>
                    @endif
                </div>
            @endforeach
        </div></div>
    @endif
</section>
