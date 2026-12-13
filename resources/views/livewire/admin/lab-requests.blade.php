<div class="space-y-4">
    <div>
        <h1 class="text-lg font-semibold">Lab test requests</h1>
        <p class="text-sm opacity-70">What visitors asked to be tested, most votes first. Mark one tested and pick its page: that page then says "tested because N of you asked".</p>
        @if ($done)<p class="text-sm" role="status">{{ $done }}</p>@endif
    </div>
    @forelse ($requests as $r)
        <div class="rounded border p-3 space-y-2 text-sm" wire:key="rq{{ $r->id }}">
            <div class="flex flex-wrap justify-between gap-2">
                <a href="{{ $r->url }}" target="_blank" rel="noopener nofollow" class="break-all underline">{{ $r->url }}</a>
                <span class="opacity-70">#{{ $r->id }} · {{ $r->votes }} {{ \Illuminate\Support\Str::plural('vote', $r->votes) }}@if ($r->credit_name) · {{ $r->credit_name }}@endif · {{ $r->status->label() }}</span>
            </div>
            @if ($r->strategy_key)
                <p class="opacity-70">Page: {{ $strategies[$r->strategy_key] ?? $r->strategy_key }}</p>
            @endif
            <div class="flex flex-wrap items-center gap-2">
                <button type="button" class="rounded border px-3 py-1" wire:click="setStatus({{ $r->id }}, 'testing')">Being tested</button>
                <select class="rounded border px-2 py-1" wire:model="link.{{ $r->id }}" aria-label="Strategy page for request {{ $r->id }}">
                    <option value="">Strategy page…</option>
                    @foreach ($strategies as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </select>
                <button type="button" class="rounded border px-3 py-1" wire:click="setStatus({{ $r->id }}, 'tested')">Tested</button>
                <button type="button" class="rounded border px-3 py-1" wire:click="setStatus({{ $r->id }}, 'declined')">Not testable</button>
                <button type="button" class="rounded border px-3 py-1" wire:click="setStatus({{ $r->id }}, 'queued')">Back to queue</button>
            </div>
            @error('link.'.$r->id)<p class="text-sm text-red-600">{{ $message }}</p>@enderror
        </div>
    @empty
        <p class="text-sm opacity-70">No requests yet.</p>
    @endforelse
</div>
