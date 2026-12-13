@php
    $card = 'overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm';
    $btn = 'inline-flex min-h-9 items-center rounded-xl border border-slate-200 bg-white px-3 py-1.5 text-sm font-medium text-slate-700 transition hover:bg-slate-50';
    $pill = ['shown' => 'bg-emerald-50 text-emerald-700', 'hidden' => 'bg-amber-50 text-amber-700', 'removed' => 'bg-rose-50 text-rose-700'];
    $verb = ['shown' => 'Show', 'hidden' => 'Hide', 'removed' => 'Remove'];
@endphp

<div class="space-y-6">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <p class="text-xs font-semibold uppercase tracking-[0.18em] text-primary-600">Strategy Lab</p>
            <h1 class="mt-1 text-2xl font-semibold tracking-tight text-slate-900 sm:text-3xl">Comments</h1>
            <p class="mt-1 max-w-xl text-sm text-slate-500">Public Truth Lab comments. A comment reported 3 times is hidden until you look at it.</p>
        </div>
        <div class="flex flex-wrap gap-2" role="tablist" aria-label="Status">
            @foreach (array_merge(['all' => 'All'], collect($statuses)->mapWithKeys(fn ($s) => [$s->value => ucfirst($s->value)])->all()) as $value => $label)
                <button type="button" role="tab" aria-selected="{{ $status === $value ? 'true' : 'false' }}" wire:click="$set('status', '{{ $value }}')"
                        class="rounded-xl px-3.5 py-2 text-sm font-medium transition {{ $status === $value ? 'bg-primary-600 text-white' : 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-50' }}">{{ $label }}</button>
            @endforeach
        </div>
    </div>

    <section class="{{ $card }}">
        @if ($comments->isEmpty())
            <x-empty-state title="Nothing here" description="No comments with this status." />
        @else
            <div class="border-b border-slate-100 bg-slate-50/50 px-5 py-3">
                <p class="text-sm text-slate-500"><span class="font-semibold text-slate-700">{{ $comments->count() }}</span> {{ \Illuminate\Support\Str::plural('comment', $comments->count()) }}</p>
            </div>
            <ul class="divide-y divide-slate-100">
                @foreach ($comments as $c)
                    <li class="space-y-3 px-5 py-4" wire:key="lc{{ $c->id }}">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div class="min-w-0">
                                <p class="text-sm font-semibold text-slate-900">{{ $c->name ?: 'A visitor' }}</p>
                                <p class="text-xs text-slate-500">{{ $c->strategy_key }}@if ($c->entry_ms) · trade of {{ \Illuminate\Support\Carbon::createFromTimestampMs($c->entry_ms)->timezone('Asia/Kolkata')->format('j M Y, g:i A') }}@endif · {{ $c->created_at?->diffForHumans() }}</p>
                            </div>
                            <div class="flex items-center gap-2 text-xs text-slate-500">
                                <span class="inline-flex items-center rounded-md px-2 py-0.5 font-medium {{ $pill[$c->status->value] ?? 'bg-slate-100 text-slate-700' }}">{{ $c->status->label() }}</span>
                                <span class="tabular-nums">👍 {{ $c->helpful }}</span>
                                <span class="tabular-nums">⚑ {{ $c->reports }}</span>
                            </div>
                        </div>
                        <p class="text-sm text-slate-700">{{ $c->body }}</p>
                        <div class="flex flex-wrap gap-2">
                            @foreach ($statuses as $s)
                                @if ($s !== $c->status)
                                    <button type="button" class="{{ $btn }}" wire:click="setStatus({{ $c->id }}, '{{ $s->value }}')">{{ $verb[$s->value] }}</button>
                                @endif
                            @endforeach
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
</div>
