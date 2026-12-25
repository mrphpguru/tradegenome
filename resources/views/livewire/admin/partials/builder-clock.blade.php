{{-- A clock time that can never trade (market shut, or none picked), said in red right under the time with the doctor's one-tap
     fix (owner's test 25 Dec 2026). $field = the time box's id (IrDoctor). --}}
@foreach ($checks ?? [] as $k => $c)
    @if (($c['field'] ?? null) === $field)
        <div class="tg-st-clash" role="alert" id="{{ $field }}-says">
            <p>{{ $c['text'] }}</p>
            @if ($c['fix'] ?? null)<button type="button" class="tg-st-add" wire:click="fix({{ $k }})">{{ $c['fix']['label'] }}</button>@endif
        </div>
    @endif
@endforeach
