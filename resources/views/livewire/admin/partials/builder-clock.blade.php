{{-- A setting that cannot be used (a time the market is shut, a number out of range), said in red right under it with the doctor's
     one-tap fix (owner's test 25 Dec 2026). $field = the setting's id, or the start of it (IrDoctor); $skip = one the card says itself. --}}
@foreach ($checks ?? [] as $k => $c)
    @if (str_starts_with($c['field'] ?? '', $field) && $c['field'] !== ($skip ?? null))
        <div class="tg-st-clash" role="alert" id="{{ $c['field'] }}-says">
            <p>{{ $c['text'] }}</p>
            @if ($c['fix'] ?? null)<button type="button" class="tg-st-add" wire:click="fix({{ $k }})">{{ $c['fix']['label'] }}</button>@endif
        </div>
    @endif
@endforeach
