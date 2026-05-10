@php
    use App\Domain\Trades\Support\PnlCalculator;
    $fmt = static fn (?string $v): string => $v === null ? '—' : (rtrim(rtrim($v, '0'), '.') ?: '0');
@endphp

<div class="space-y-6">
    {{-- Header --}}
    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <p class="text-xs font-semibold uppercase tracking-[0.18em] text-amber-600">Legacy</p>
            <h1 class="mt-1 text-2xl font-semibold tracking-tight text-slate-900 sm:text-3xl">Trades</h1>
            <p class="mt-1 max-w-xl text-sm text-slate-500">
                The pre-Phase-4 trading log. New activity should go through <a href="{{ route('executions.index') }}" wire:navigate class="font-medium text-primary-600 hover:text-primary-700">Executions</a> — these records remain for history.
            </p>
        </div>
        <div>
            <a href="{{ route('trades.create') }}" wire:navigate class="inline-flex items-center gap-2 rounded-xl bg-primary-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm shadow-primary-600/20 transition hover:bg-primary-700">
                <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M10 3a1 1 0 011 1v5h5a1 1 0 110 2h-5v5a1 1 0 11-2 0v-5H4a1 1 0 110-2h5V4a1 1 0 011-1z" clip-rule="evenodd"/></svg>
                New trade
            </a>
        </div>
    </div>

    @if (session('status'))
        <div class="flex items-start gap-3 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
            <svg viewBox="0 0 20 20" fill="currentColor" class="mt-0.5 h-5 w-5 shrink-0 text-emerald-600"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/></svg>
            <span>{{ session('status') }}</span>
        </div>
    @endif

    <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
        @if ($trades->isEmpty())
            <x-empty-state
                title="No trades recorded yet"
                description="Start your trading journal by recording your first position. Every trade saved unlocks insights into your edge."
            >
                <x-slot name="icon">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" class="h-6 w-6">
                        <path d="M12 6v12m4-9.5C16 7.12 14.21 6 12 6s-4 1.12-4 2.5S9.79 11 12 11s4 1.12 4 2.5S14.21 16 12 16s-4-1.12-4-2.5"/>
                    </svg>
                </x-slot>
                <x-slot name="action">
                    <a href="{{ route('trades.create') }}" wire:navigate class="inline-flex items-center gap-2 rounded-xl bg-primary-600 px-4 py-2 text-sm font-semibold text-white shadow-sm shadow-primary-600/20 transition hover:bg-primary-700">
                        Record your first trade
                    </a>
                </x-slot>
            </x-empty-state>
        @else
            <div class="flex flex-col gap-3 border-b border-slate-100 bg-slate-50/50 px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
                <p class="text-sm text-slate-500">
                    Showing <span class="font-semibold text-slate-700">{{ $trades->count() }}</span>
                    of <span class="font-semibold text-slate-700">{{ $trades->total() }}</span>
                    {{ \Illuminate\Support\Str::plural('trade', $trades->total()) }}
                </p>
            </div>

            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-slate-50/60 text-xs uppercase tracking-wider text-slate-500">
                        <tr>
                            <th class="whitespace-nowrap px-5 py-3 text-left font-semibold">Opened</th>
                            <th class="whitespace-nowrap px-5 py-3 text-left font-semibold">Symbol</th>
                            <th class="whitespace-nowrap px-5 py-3 text-left font-semibold">Market</th>
                            <th class="whitespace-nowrap px-5 py-3 text-left font-semibold">Side</th>
                            <th class="whitespace-nowrap px-5 py-3 text-right font-semibold">Quantity</th>
                            <th class="whitespace-nowrap px-5 py-3 text-right font-semibold">Entry</th>
                            <th class="whitespace-nowrap px-5 py-3 text-right font-semibold">P&amp;L</th>
                            <th class="whitespace-nowrap px-5 py-3 text-left font-semibold">Status</th>
                            <th class="px-5 py-3 text-right font-semibold"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($trades as $trade)
                            @php
                                $pnl    = $trade->pnl;
                                $isWin  = $pnl !== null && PnlCalculator::isWin((string) $pnl);
                                $isLoss = $pnl !== null && PnlCalculator::isLoss((string) $pnl);
                                $cls    = $isWin ? 'text-emerald-600' : ($isLoss ? 'text-rose-600' : 'text-slate-600');
                                $sign   = $isWin ? '+' : '';
                            @endphp
                            <tr class="transition hover:bg-slate-50/60">
                                <td class="whitespace-nowrap px-5 py-3.5 text-slate-500 tabular-nums">
                                    {{ $trade->opened_at->format('M j, Y') }}
                                    <span class="block text-xs text-slate-400">{{ $trade->opened_at->format('H:i') }}</span>
                                </td>
                                <td class="px-5 py-3.5"><span class="font-semibold text-slate-900">{{ $trade->symbol }}</span></td>
                                <td class="px-5 py-3.5">
                                    <span class="inline-flex items-center rounded-md bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700">{{ strtoupper($trade->market->value) }}</span>
                                </td>
                                <td class="px-5 py-3.5"><x-side-badge :side="$trade->side" /></td>
                                <td class="px-5 py-3.5 text-right font-mono tabular-nums text-slate-900"><x-num :value="$trade->quantity" /></td>
                                <td class="px-5 py-3.5 text-right font-mono tabular-nums text-slate-900"><x-num :value="$trade->entry_price" /></td>
                                <td class="whitespace-nowrap px-5 py-3.5 text-right font-mono tabular-nums">
                                    @if ($pnl !== null)
                                        <span class="font-semibold {{ $cls }}">{{ $sign.$fmt((string) $pnl) }}</span>
                                    @else
                                        <span class="text-slate-300">—</span>
                                    @endif
                                </td>
                                <td class="px-5 py-3.5"><x-status-badge :status="$trade->status" /></td>
                                <td class="whitespace-nowrap px-5 py-3.5 text-right">
                                    <a href="{{ route('trades.show', $trade) }}" wire:navigate class="inline-flex items-center gap-1 text-sm font-semibold text-primary-600 hover:text-primary-700">
                                        Open
                                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-3.5 w-3.5"><path fill-rule="evenodd" d="M10.293 3.293a1 1 0 011.414 0l6 6a1 1 0 010 1.414l-6 6a1 1 0 01-1.414-1.414L14.586 11H3a1 1 0 110-2h11.586l-4.293-4.293a1 1 0 010-1.414z" clip-rule="evenodd"/></svg>
                                    </a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($trades->hasPages())
                <div class="border-t border-slate-100 bg-slate-50/40 px-5 py-3">
                    {{ $trades->links() }}
                </div>
            @endif
        @endif
    </section>
</div>
