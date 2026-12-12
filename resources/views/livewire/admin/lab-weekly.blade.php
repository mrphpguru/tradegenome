<div class="space-y-4">
    <div>
        <h1 class="text-lg font-semibold">Lab weekly post</h1>
        <p class="text-sm opacity-70">This week's Truth Lab summary, ready to copy into a post. Nothing is sent from here.</p>
    </div>
    @forelse ($posts as $p)
        @php($text = trim(($p['words'] ?? '')."\n".(isset($p['link_path']) ? url($p['link_path']) : '')))
        <div class="rounded border p-3 space-y-3 text-sm" wire:key="wk{{ $p['week'] }}">
            <div class="flex flex-wrap justify-between gap-2">
                <b>{{ $p['week'] }}</b>
                @isset($p['from_ms'], $p['to_ms'])
                    <span class="opacity-70">{{ \Illuminate\Support\Carbon::createFromTimestampMs($p['from_ms'])->timezone('Asia/Kolkata')->format('j M') }} to {{ \Illuminate\Support\Carbon::createFromTimestampMs($p['to_ms'])->timezone('Asia/Kolkata')->format('j M Y') }}</span>
                @endisset
            </div>
            @if ($p['image'])
                <a href="{{ route('publiclab.weekly', ['week' => $p['week']]) }}" target="_blank" rel="noopener"><img class="w-full max-w-xl rounded border" src="{{ route('publiclab.weekly', ['week' => $p['week']]) }}" alt="Weekly picture {{ $p['week'] }}" loading="lazy"></a>
            @endif
            <pre class="whitespace-pre-wrap rounded border p-2">{{ $text }}</pre>
            @if (! empty($p['tested']))
                <ul class="list-disc pl-5">
                    @foreach ($p['tested'] as $t)
                        <li>{{ $t['name'] ?? $t['id'] }} · {{ $t['market_name'] ?? $t['market'] }} · {{ $t['badge'] ?? '' }}</li>
                    @endforeach
                </ul>
            @endif
            <div class="flex gap-2">
                <button type="button" class="rounded border px-3 py-1" x-data x-on:click="navigator.clipboard.writeText(@js($text)); $el.textContent = 'Copied'">Copy text</button>
                @if ($p['image'])<a class="rounded border px-3 py-1" href="{{ route('publiclab.weekly', ['week' => $p['week']]) }}" download="lab-{{ $p['week'] }}.jpg">Download picture</a>@endif
            </div>
        </div>
    @empty
        <p class="text-sm opacity-70">No weekly post yet. The T40 publisher writes one with <code>publiclab weekly</code>.</p>
    @endforelse
</div>
