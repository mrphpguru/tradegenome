<div wire:poll.30s class="min-h-full">
    {{-- Top bar --}}
    <header class="sticky top-0 z-30 flex flex-wrap items-center justify-between gap-3 border-b border-slate-700 bg-slate-900 px-5 py-2.5">
        <div class="flex min-w-0 max-w-full items-center gap-5">
            <a href="{{ route('dashboard') }}" class="text-xs text-slate-400 hover:text-slate-200">← Admin</a>
            <span class="text-sm font-bold tracking-[0.25em] text-white">OI&nbsp;TERMINAL</span>
            <div class="flex min-w-0 items-center gap-1 overflow-x-auto rounded-lg bg-slate-800/70 p-1">{{-- swipes inside the bar, never widens the page (F49) --}}
                @foreach ($instruments as $i)
                    <button wire:click="setInstrument('{{ $i }}')" @class([
                        'rounded-md px-3 py-1 text-xs font-semibold transition',
                        'bg-white text-slate-900' => $instrument === $i,
                        'text-slate-300 hover:bg-slate-700/60 hover:text-white' => $instrument !== $i,
                    ])>{{ $i }}</button>
                @endforeach
            </div>
        </div>
        <div class="flex items-center gap-3">
            <a href="{{ route('price-terminal') }}" class="rounded-md bg-slate-800/70 px-3 py-1 text-xs font-medium text-slate-300 hover:bg-slate-700 hover:text-white">Price →</a>
            <a href="{{ route('oi-terminal.replay', ['instrument' => $instrument]) }}" class="rounded-md bg-slate-800/70 px-3 py-1 text-xs font-medium text-slate-300 hover:bg-slate-700 hover:text-white">↻ Replay</a>
            @if ($view)
                <span class="flex items-center gap-2 rounded-md bg-slate-800/70 px-3 py-1 text-xs font-medium text-slate-300">
                    <span class="h-2 w-2 animate-pulse rounded-full bg-emerald-400"></span>
                    Live · {{ $view->currentAt->format('H:i:s') }} IST
                </span>
            @endif
        </div>
    </header>

    @unless ($view)
        <div class="flex h-[70vh] items-center justify-center px-4 text-center">
            <div>
                <div class="text-lg font-semibold text-slate-200">Waiting for today's baseline + captures</div>
                <p class="mt-1 text-sm text-slate-400">{{ $instrument }} migration needs the session's opening baseline and at least one live capture. It populates once the market is open and capture is running.</p>
            </div>
        </div>
    @else
        <div class="space-y-3 p-5">
            @include('livewire.market._oi-panels')
        </div>
    @endunless
</div>
