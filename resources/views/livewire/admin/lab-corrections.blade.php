<div class="space-y-4">
    <div>
        <h1 class="text-lg font-semibold">Lab corrections</h1>
        <p class="text-sm opacity-70">Visitors' rule flags and creators' page claims. Accept a flag once the rule sheet is fixed in a new version (the page then credits the visitor); keep the rule with a short public reply otherwise.</p>
        @if ($done)<p class="text-sm" role="status">{{ $done }}</p>@endif
    </div>

    <h2 class="font-semibold">Rule flags</h2>
    @forelse ($flags as $f)
        <div class="rounded border p-3 space-y-2 text-sm" wire:key="fl{{ $f->id }}">
            <div class="flex flex-wrap justify-between gap-2">
                <b>{{ $names[$f->strategy_key] ?? $f->strategy_key }} · step {{ $f->step }} · version {{ $f->version }}</b>
                <span class="opacity-70">#{{ $f->id }} · {{ $f->status->label() }}@if ($f->fixed_in_version) ({{ $f->fixed_in_version }})@endif · {{ $f->created_at?->timezone('Asia/Kolkata')->format('j M, g:i A') }}</span>
            </div>
            <p>“{{ $f->source_says }}”@if ($f->video_time) · ▶ {{ $f->video_time }}@endif @if ($f->credit_name) · {{ $f->credit_name }}@endif</p>
            @if ($f->owner_note)<p class="opacity-70">Reply: {{ $f->owner_note }}</p>@endif
            <div class="flex flex-wrap items-center gap-2">
                <input type="text" class="rounded border px-2 py-1 w-24" wire:model="version.{{ $f->id }}" placeholder="version" aria-label="Fixed in version for flag {{ $f->id }}">
                <input type="text" class="rounded border px-2 py-1 flex-1 min-w-40" wire:model="note.{{ $f->id }}" maxlength="300" placeholder="Short public reply (optional)" aria-label="Reply to flag {{ $f->id }}">
                <button type="button" class="rounded border px-3 py-1" wire:click="answer({{ $f->id }}, 'accepted')">Accepted: fixed</button>
                <button type="button" class="rounded border px-3 py-1" wire:click="answer({{ $f->id }}, 'kept')">Rule kept</button>
                <button type="button" class="rounded border px-3 py-1" wire:click="answer({{ $f->id }}, 'review')">Back to review</button>
            </div>
            @error('version.'.$f->id)<p class="text-sm text-red-600">{{ $message }}</p>@enderror
        </div>
    @empty
        <p class="text-sm opacity-70">No flags yet.</p>
    @endforelse

    <h2 class="font-semibold">Creator claims</h2>
    @forelse ($claims as $c)
        <div class="rounded border p-3 space-y-1 text-sm" wire:key="cl{{ $c->id }}">
            <div class="flex flex-wrap justify-between gap-2"><b>{{ $c->name }} · {{ $names[$c->strategy_key] ?? $c->strategy_key }}</b><span class="opacity-70">#{{ $c->id }} · {{ $c->status }} · {{ $c->created_at?->timezone('Asia/Kolkata')->format('j M, g:i A') }}</span></div>
            <p><a class="underline break-all" href="{{ $c->profile_url }}" target="_blank" rel="noopener nofollow">{{ $c->profile_url }}</a> · <a class="underline" href="mailto:{{ $c->email }}">{{ $c->email }}</a></p>
            @if ($c->message)<p>{{ $c->message }}</p>@endif
            @if ($c->status === 'new')<button type="button" class="rounded border px-3 py-1" wire:click="claimDone({{ $c->id }})">Mark answered</button>@endif
        </div>
    @empty
        <p class="text-sm opacity-70">No claims yet.</p>
    @endforelse
</div>
