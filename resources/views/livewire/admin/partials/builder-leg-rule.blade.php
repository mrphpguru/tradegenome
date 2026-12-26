{{-- One leg's own settings (mockup 126): $scope ('all' | 'sold' | 'bought' | leg number), $rule, $side, $future, $what
     (its name in "When it stops"), $others (the other legs' words), $alone (no other leg), $lib (option_rules › leg_exits). --}}
@php
    $id = 'lg-'.$scope;
    $e = fn ($v) => \App\Domain\StrategyCompiler\Blocks\OptionCatalog::amountWords($v);
    $all = $scope === 'all';
    $def = $lib['defaults'];
    $lose = $all ? 'moves' : ($side === 'buy' ? 'falls' : 'rises');
    $gain = $all ? 'moves' : ($side === 'buy' ? 'rises' : 'falls');
    $sw = fn (bool $on, string $row, string $label) => '<button type="button" class="tg-st-sw" role="switch" aria-checked="'.($on ? 'true' : 'false').'" wire:click="toggleLeg(\''.$scope.'\', \''.$row.'\')" aria-label="'.e($label).'"></button>';
    $usual = fn (string $row) => $future ? $def['future'] : ($row === 'stop' ? $def['stop'][$side] : $def[$row]);
    $st = $rule['stop'] ?? null;
    $ex = $st !== null && $st['unit'] !== 'inr' && is_numeric($st['value']) ? 100 + ($side === 'buy' ? -1 : 1) * $st['value'] : null;
    $rows = [
        'stop' => ["Stop: price {$lose}", $all ? 'against it' : ''],
        'target' => ["Target: price {$gain}", $all ? 'your way' : ''],
        'trail' => ['Trail the stop', 'behind its best price'],
    ];
@endphp
@foreach ($rows as $row => [$before, $after])
    <div class="tg-st-row" wire:key="{{ $id }}-{{ $row }}">{!! $sw(isset($rule[$row]), $row, $before) !!}
        <span class="t">{{ $before }}
            @if (isset($rule[$row]))
                <span class="tg-lg-amt"><label class="sr-only" for="{{ $id }}-{{ $row }}">{{ $before }}</label><input id="{{ $id }}-{{ $row }}" type="number" min="0.01" step="any" class="tg-st-pill" wire:key="{{ $id }}-{{ $row }}-{{ $rule[$row]['value'] }}" value="{{ $rule[$row]['value'] }}" wire:change="setLeg('{{ $scope }}', '{{ $row }}.value', $event.target.value)">
                <label class="sr-only" for="{{ $id }}-{{ $row }}-u">Unit</label><select id="{{ $id }}-{{ $row }}-u" class="tg-st-pill" wire:change="setLeg('{{ $scope }}', '{{ $row }}.unit', $event.target.value)">
                    @foreach ($lib['units'] as $u)<option value="{{ $u['id'] }}" @selected($u['id'] === $rule[$row]['unit'])>{{ $u['name'] }}</option>@endforeach
                </select></span>
                {{ $after }}
                @if ($row === 'stop' && $ex !== null && $ex > 0)<span class="sub">Example: {{ $side === 'buy' ? 'bought' : 'sold' }} at 100, closes at {{ rtrim(rtrim(number_format($ex, 2, '.', ''), '0'), '.') }}</span>@endif
                @if ($row === 'trail')<span class="sub">Starts once it would lock in a profit</span>@endif
            @else
                {{ $e($usual($row)) }} {{ $after }}
            @endif
        </span></div>
@endforeach
<div class="tg-st-row">{!! $sw(isset($rule['at']), 'at', 'Close at a time') !!}
    <span class="t">Close {{ $all ? 'each leg' : ($scope === 'sold' || $scope === 'bought' ? 'them' : 'this leg') }} at @if (isset($rule['at']))<label class="sr-only" for="{{ $id }}-at">Time</label><input id="{{ $id }}-at" type="time" class="tg-st-pill" value="{{ $rule['at'] }}" wire:key="{{ $id }}-at-{{ $rule['at'] }}" wire:change="setLeg('{{ $scope }}', 'at', $event.target.value)"> IST @else {{ $lx['at'] ?? '' }} IST @endif</span></div>
@if (isset($rule['stop']) || isset($rule['trail']))
    @unless ($alone)
        <h3>When it stops</h3>
        <div class="tg-lg-then"><div class="tg-bseg" role="group" aria-label="When it stops">
            @foreach ($others === 'Others' ? ['stay' => ['Others stay', 'Others stay open'], 'to_cost' => ['To cost', 'Others move to cost'], 'close' => ['Close all', 'Others close too']]
                : ['stay' => [$others.' stays', 'Others stay open'], 'to_cost' => [$others.' to cost', 'Others move to cost'], 'close' => [$others.' closes', 'Others close too']] as $v => [$t, $label])
                <button type="button" wire:click="setLeg('{{ $scope }}', 'then', '{{ $v }}')" aria-pressed="{{ $rule['then'] === $v ? 'true' : 'false' }}" aria-label="{{ $label }}">{{ $t }}</button>
            @endforeach
        </div>
        @if ($rule['then'] === 'to_cost')<p>To cost: it closes if its price gets back to where it opened</p>@endif
        </div>
    @endunless
    @if ($rule['then'] !== 'close')
        @php $ag = $rule['again'] ?? null; @endphp
        <div class="tg-st-row">{!! $sw($ag !== null, 'again', 'Enter it again after a stop') !!}
            <span class="t">@if ($ag === null)Enter it again after a stop @else Enter it again when
                <label class="sr-only" for="{{ $id }}-how">When</label><select id="{{ $id }}-how" class="tg-st-pill" wire:change="setLeg('{{ $scope }}', 'again.how', $event.target.value)">
                    @foreach ($lib['again'] as $h)<option value="{{ $h['id'] }}" @selected($h['id'] === $ag['how'])>{{ $h['name'] }}</option>@endforeach
                </select>@endif</span></div>
        @if ($ag !== null)
            <div class="tg-st-row tg-lg-again"><span class="t">
                @if ($ag['how'] === 'new_strike')After <label class="sr-only" for="{{ $id }}-min">Minutes</label><input id="{{ $id }}-min" type="number" min="{{ $lib['minutes']['min'] }}" max="{{ $lib['minutes']['max'] }}" class="tg-st-pill" value="{{ $ag['minutes'] }}" wire:key="{{ $id }}-min-{{ $ag['minutes'] }}" wire:change="setLeg('{{ $scope }}', 'again.minutes', $event.target.value)"> minutes, at @else At @endif most
                <label class="sr-only" for="{{ $id }}-times">Times a day</label><select id="{{ $id }}-times" class="tg-st-pill" wire:change="setLeg('{{ $scope }}', 'again.times', $event.target.value)">
                    @for ($k = $lib['times']['min']; $k <= $lib['times']['max']; $k++)<option value="{{ $k }}" @selected($k === $ag['times'])>{{ $k }} time{{ $k > 1 ? 's' : '' }}</option>@endfor
                </select> a day, not after
                <label class="sr-only" for="{{ $id }}-until">Last time</label><input id="{{ $id }}-until" type="time" class="tg-st-pill" value="{{ $ag['until'] }}" wire:key="{{ $id }}-until-{{ $ag['until'] }}" wire:change="setLeg('{{ $scope }}', 'again.until', $event.target.value)"> IST
                <span class="sub">{{ $ag['how'] === 'new_strike' ? 'The strike is picked again by this leg\'s own rule from step 2. ' : '' }}Each new entry pays charges again</span></span></div>
        @endif
    @endif
@endif
