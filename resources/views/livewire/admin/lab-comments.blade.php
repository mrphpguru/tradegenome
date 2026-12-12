<div class="space-y-4">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-lg font-semibold">Lab comments</h1>
            <p class="text-sm opacity-70">Public Truth Lab comments. A comment reported 3 times is hidden until you look at it.</p>
        </div>
        <div class="flex gap-2 text-sm">
            <button type="button" wire:click="$set('status', 'all')" @class(['rounded px-3 py-1 border', 'font-semibold' => $status === 'all'])>All</button>
            @foreach ($statuses as $s)
                <button type="button" wire:click="$set('status', '{{ $s->value }}')" @class(['rounded px-3 py-1 border', 'font-semibold' => $status === $s->value])>{{ $s->label() }}</button>
            @endforeach
        </div>
    </div>
    <div class="divide-y rounded border">
        @forelse ($comments as $c)
            <div class="p-3 text-sm" wire:key="lc{{ $c->id }}">
                <div class="flex flex-wrap justify-between gap-2">
                    <span><b>{{ $c->name ?: 'A visitor' }}</b> · {{ $c->strategy_key }}@if ($c->entry_ms) · trade {{ $c->entry_ms }}@endif · {{ $c->created_at?->diffForHumans() }}</span>
                    <span class="opacity-70">{{ $c->status->label() }} · 👍 {{ $c->helpful }} · ⚑ {{ $c->reports }}</span>
                </div>
                <p class="my-2">{{ $c->body }}</p>
                <div class="flex gap-2">
                    @foreach ($statuses as $s)
                        @if ($s !== $c->status)
                            <button type="button" class="rounded border px-2 py-0.5" wire:click="setStatus({{ $c->id }}, '{{ $s->value }}')">{{ ['shown' => 'Show', 'hidden' => 'Hide', 'removed' => 'Remove'][$s->value] }}</button>
                        @endif
                    @endforeach
                </div>
            </div>
        @empty
            <p class="p-3 text-sm opacity-70">Nothing here.</p>
        @endforelse
    </div>
</div>
