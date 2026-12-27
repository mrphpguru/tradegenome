@php
    $card = 'overflow-hidden rounded-xl border border-slate-200 bg-white';
    $btn = 'inline-flex min-h-11 items-center justify-center whitespace-nowrap rounded-lg border border-slate-300 bg-white px-3.5 py-1 text-sm font-medium text-slate-700 transition hover:bg-slate-50 disabled:opacity-60 sm:min-h-9';
    $btnMain = 'inline-flex min-h-11 items-center justify-center whitespace-nowrap rounded-lg bg-primary-600 px-3.5 py-1 text-sm font-medium text-white transition hover:bg-primary-700 disabled:opacity-60 sm:min-h-9';
    $input = 'min-h-11 rounded-lg border border-slate-300 bg-white px-3 py-1 text-base text-slate-900 focus:border-primary-500 focus:ring-primary-500 sm:min-h-10 sm:text-sm';
    $pill = ['queued' => 'bg-slate-100 text-slate-700', 'testing' => 'bg-primary-50 text-primary-700', 'tested' => 'bg-emerald-50 text-emerald-700', 'declined' => 'bg-rose-50 text-rose-700'];
    $draftPill = ['pending' => 'bg-amber-50 text-amber-800', 'needs_person' => 'bg-amber-50 text-amber-800', 'approved' => 'bg-emerald-50 text-emerald-700', 'rejected' => 'bg-slate-100 text-slate-700'];
    $tone = fn ($v) => $v > 0 ? 'text-emerald-600' : ($v < 0 ? 'text-rose-600' : 'text-slate-700');
@endphp

<div class="space-y-4">
    @vite(['resources/js/test-wait.js', 'resources/js/strategy-search.js'])
    @if (! $draft)
        <div class="flex items-center justify-between gap-3">
            <h1 class="min-w-0 text-xl leading-tight font-semibold tracking-tight text-slate-900 sm:text-2xl">{{ $public ? 'Test requests' : 'Ideas and rule drafts' }}</h1>
            @unless ($public)<a href="{{ route('system.strategy-builder') }}" wire:navigate class="{{ $btnMain }} shrink-0">New strategy</a>@endunless
        </div>
    @endif

    @if ($done)
        <p class="rounded-xl bg-emerald-50 px-4 py-2.5 text-sm text-emerald-700" role="status">{{ $done }}</p>
    @endif

    @error('draft')<p class="rounded-xl bg-rose-50 px-4 py-2.5 text-sm text-rose-700" role="alert">{{ $message }}</p>@enderror

    @if ($draft)
        @include('livewire.admin.partials.rule-draft')
    @else
        @unless ($public)
            <div class="flex gap-6 border-b border-slate-200" role="tablist" aria-label="What to show">
                @foreach (['strategies' => ['Strategies', $total], 'requests' => ['Video requests', $requests->count()]] as $k => [$label, $n])
                    <button type="button" role="tab" aria-selected="{{ $tab === $k ? 'true' : 'false' }}" wire:click="$set('view', '{{ $k }}')"
                            class="-mb-px min-h-11 border-b-2 text-sm font-medium transition {{ $tab === $k ? 'border-primary-600 text-slate-900' : 'border-transparent text-slate-600 hover:text-slate-900' }}">{{ $label }} <span class="ml-1 font-mono text-xs tabular-nums text-slate-500">{{ $n }}</span></button>
                @endforeach
            </div>
        @endunless

        @if ($tab === 'strategies')
            @include('livewire.admin.partials.rule-draft-list')
        @else
            <section class="{{ $card }}" aria-label="Video requests">
                @if ($requests->isEmpty())
                    <x-empty-state title="No requests yet" description="Requests appear here when visitors ask for a strategy to be tested." />
                @else
                    <ul class="divide-y divide-slate-100">
                        @foreach ($requests as $r)
                            <li class="space-y-3 px-4 py-4" wire:key="rq{{ $r->id }}" x-data="{ open: false }">
                                <div class="flex flex-wrap items-start justify-between gap-2">
                                    <div class="min-w-0">
                                        <a href="{{ $r->url }}" target="_blank" rel="noopener nofollow" class="break-all text-sm font-semibold text-primary-600 hover:text-primary-700">{{ $r->url }}</a>
                                        <p class="mt-0.5 text-xs text-slate-500">#{{ $r->id }}@if ($r->credit_name) · {{ $r->credit_name }}@endif @if ($r->strategy_key) · Page: {{ $strategies[$r->strategy_key] ?? $r->strategy_key }}@endif</p>
                                    </div>
                                    <div class="flex items-center gap-2 text-xs">
                                        <span class="inline-flex items-center rounded-md px-2 py-0.5 font-medium {{ $pill[$r->status->value] ?? 'bg-slate-100 text-slate-700' }}">{{ $r->status->label() }}</span>
                                        <span class="font-mono tabular-nums text-slate-500">{{ $r->votes }} {{ \Illuminate\Support\Str::plural('vote', $r->votes) }}</span>
                                    </div>
                                </div>
                                <div class="flex flex-wrap items-center gap-2">
                                    @isset ($requestDrafts[$r->id])
                                        <a href="{{ route('system.lab-requests', ['draft' => $requestDrafts[$r->id]]) }}" wire:navigate class="{{ $btn }}">Open the draft</a>
                                    @endisset
                                    <button type="button" class="{{ $btn }}" x-on:click="open = ! open" x-bind:aria-expanded="open">Change status</button>
                                </div>
                                <div class="flex flex-wrap items-center gap-2" x-show="open" x-cloak>
                                    <button type="button" class="{{ $btn }}" wire:click="setStatus({{ $r->id }}, 'testing')">Being tested</button>
                                    <select class="{{ $input }}" wire:model="link.{{ $r->id }}" aria-label="Strategy page for request {{ $r->id }}">
                                        <option value="">Strategy page…</option>
                                        @foreach ($strategies as $key => $label)
                                            <option value="{{ $key }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                    <button type="button" class="{{ $btnMain }}" wire:click="setStatus({{ $r->id }}, 'tested')">Tested</button>
                                    <button type="button" class="{{ $btn }}" wire:click="setStatus({{ $r->id }}, 'declined')">Not testable</button>
                                    <button type="button" class="{{ $btn }}" wire:click="setStatus({{ $r->id }}, 'queued')">Back to queue</button>
                                </div>
                                @error('link.'.$r->id)<p class="text-sm text-rose-600">{{ $message }}</p>@enderror
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        @endif
    @endif

    @unless ($public ?? false)@include('livewire.admin.partials.rule-draft-retire')@endunless
</div>
