{{-- Lines in this box that can never both be true (IrClashes, owner 23 Dec 2026): said in red right under the box, with
     the one-tap fix whose new sentence is on the button itself, so it is read before it is applied. --}}
@foreach ($clashes ?? [] as $ck => $c)
    @if ($c['way'] === $w)
        <div class="tg-st-clash" role="alert" id="p-ir-clash-{{ $ck }}">
            <p>{{ $c['text'] }}</p>
            @if ($c['fix_words'])
                <button type="button" class="tg-st-add" wire:click="fixClash({{ $ck }})">Make it: {{ $c['fix_words'] }}</button>
            @endif
        </div>
    @endif
@endforeach
