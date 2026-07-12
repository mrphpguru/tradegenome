@php
    /** @var \App\Domain\StrategyCompiler\Slice\Projection\BuilderBlock $block */
    $typeStyles = [
        'strategy'   => 'bg-primary-50 text-primary-700 ring-primary-600/20',
        'entry'      => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
        'condition'  => 'bg-amber-50 text-amber-700 ring-amber-600/20',
        'comparison' => 'bg-sky-50 text-sky-700 ring-sky-600/20',
        'field'      => 'bg-slate-100 text-slate-700 ring-slate-500/20',
        'indicator'  => 'bg-violet-50 text-violet-700 ring-violet-600/20',
    ];
    $style = $typeStyles[$block->type()] ?? 'bg-slate-100 text-slate-600 ring-slate-500/20';
@endphp
<div class="space-y-2">
    <div class="flex flex-wrap items-center gap-2">
        <span class="inline-flex items-center rounded-md px-2 py-0.5 text-[11px] font-semibold uppercase tracking-wide ring-1 ring-inset {{ $style }}">
            {{ $block->type() }}
        </span>
        <span class="text-sm font-semibold text-slate-900">{{ $block->label() }}</span>
        @foreach ($block->attributes() as $key => $value)
            <span class="text-xs text-slate-400">{{ $key }}: <span class="font-medium text-slate-600">{{ $value }}</span></span>
        @endforeach
    </div>

    @if ($block->children() !== [])
        <div class="ml-3 space-y-2 border-l-2 border-slate-100 pl-4">
            @foreach ($block->children() as $child)
                @include('livewire.labs.partials.builder-block', ['block' => $child])
            @endforeach
        </div>
    @endif
</div>
