@php
    use App\Domain\Trades\Enums\TradeStatus;
    use App\Domain\Trades\Support\PnlCalculator;

    $isOpen      = $trade->status === TradeStatus::Open;
    $isClosed    = $trade->status === TradeStatus::Closed;
    $isCancelled = $trade->status === TradeStatus::Cancelled;

    $rMultiple   = null;
    $isWin       = $isBreakeven = false;
    $holdMinutes = null;

    if ($isClosed) {
        $rMultiple = PnlCalculator::rMultiple(
            side: $trade->side,
            entryPrice: (string) $trade->entry_price,
            exitPrice: (string) $trade->exit_price,
            stopLoss: $trade->stop_loss !== null ? (string) $trade->stop_loss : null,
        );
        $isWin       = PnlCalculator::isWin((string) $trade->pnl);
        $isBreakeven = ! $isWin && ! PnlCalculator::isLoss((string) $trade->pnl);
        $holdMinutes = $trade->closed_at && $trade->opened_at
            ? $trade->opened_at->diffInMinutes($trade->closed_at)
            : null;
    }

    $fmt = static fn (?string $v): string => $v === null ? '—' : (rtrim(rtrim($v, '0'), '.') ?: '0');

    $timeline = collect()
        ->push(['ts' => $trade->opened_at, 'tone' => 'primary', 'icon' => 'play',     'label' => 'Trade opened'])
        ->when($trade->journalEntry, fn ($c) => $c
            ->push(['ts' => $trade->journalEntry->created_at, 'tone' => 'amber', 'icon' => 'book', 'label' => 'Journal created'])
            ->when(
                $trade->journalEntry->updated_at->ne($trade->journalEntry->created_at),
                fn ($c2) => $c2->push(['ts' => $trade->journalEntry->updated_at, 'tone' => 'amber', 'icon' => 'edit', 'label' => 'Journal updated'])
            )
        )
        ->concat($trade->screenshots->map(fn ($s) => [
            'ts' => $s->created_at, 'tone' => 'slate', 'icon' => 'image',
            'label' => 'Screenshot uploaded'.($s->caption ? ' — '.$s->caption : ''),
        ]))
        ->when($trade->closed_at, fn ($c) => $c->push(['ts' => $trade->closed_at, 'tone' => 'emerald', 'icon' => 'flag', 'label' => 'Trade closed']))
        ->sortByDesc('ts')
        ->values();

    $dotTone = static fn (string $tone): string => match ($tone) {
        'primary' => 'bg-primary-500',
        'amber'   => 'bg-amber-500',
        'emerald' => 'bg-emerald-500',
        default   => 'bg-slate-400',
    };
@endphp

<x-app-layout>
    <div class="space-y-6">
        {{-- Header --}}
        <div>
            <nav class="flex items-center gap-2 text-xs text-slate-500">
                <a href="{{ route('trades.index') }}" wire:navigate class="hover:text-slate-700">Trades</a>
                <svg viewBox="0 0 20 20" fill="currentColor" class="h-3 w-3 text-slate-300"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 01.02-1.06L11.168 10 7.23 6.29a.75.75 0 111.04-1.08l4.5 4.25a.75.75 0 010 1.08l-4.5 4.25a.75.75 0 01-1.06-.02z" clip-rule="evenodd"/></svg>
                <span class="font-medium text-slate-700">#{{ $trade->id }}</span>
            </nav>

            <div class="mt-3 flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                <div class="space-y-2">
                    <div class="flex flex-wrap items-center gap-2">
                        <h1 class="text-2xl font-semibold tracking-tight text-slate-900 sm:text-3xl">{{ $trade->symbol }}</h1>
                        <span class="inline-flex items-center rounded-md bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700">{{ strtoupper($trade->market->value) }}</span>
                        <x-side-badge :side="$trade->side" />
                        <x-status-badge :status="$trade->status" />
                    </div>
                    <p class="text-sm text-slate-500">Legacy trade record · opened <span class="font-mono text-slate-700">{{ $trade->opened_at->format('M j, Y · H:i') }}</span></p>
                </div>
                <a href="{{ route('trades.index') }}" wire:navigate class="inline-flex items-center gap-2 self-start rounded-xl border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 shadow-sm transition hover:border-slate-300 hover:bg-slate-50">
                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4 text-slate-400"><path fill-rule="evenodd" d="M9.707 16.707a1 1 0 01-1.414 0l-6-6a1 1 0 010-1.414l6-6a1 1 0 011.414 1.414L5.414 9H17a1 1 0 110 2H5.414l4.293 4.293a1 1 0 010 1.414z" clip-rule="evenodd"/></svg>
                    Back to trades
                </a>
            </div>
        </div>

        @if (session('status'))
            <div class="flex items-start gap-3 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                <svg viewBox="0 0 20 20" fill="currentColor" class="mt-0.5 h-5 w-5 shrink-0 text-emerald-600"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/></svg>
                <span>{{ session('status') }}</span>
            </div>
        @endif

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
            {{-- Main column --}}
            <div class="space-y-6 lg:col-span-2">
                {{-- Trade summary --}}
                <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
                    <header class="flex items-center gap-2 border-b border-slate-100 px-6 py-4">
                        <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-slate-100 text-slate-600 ring-1 ring-slate-200">
                            <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M4 4a2 2 0 012-2h8a2 2 0 012 2v12a2 2 0 01-2 2H6a2 2 0 01-2-2V4zm3 1h6v2H7V5zm0 4h6v2H7V9zm0 4h4v2H7v-2z" clip-rule="evenodd"/></svg>
                        </span>
                        <h2 class="text-base font-semibold text-slate-900">Trade summary</h2>
                    </header>
                    <dl class="grid grid-cols-2 gap-x-6 gap-y-4 px-6 py-5 sm:grid-cols-4">
                        <div>
                            <dt class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Quantity</dt>
                            <dd class="mt-1 font-mono text-sm tabular-nums text-slate-900"><x-num :value="$trade->quantity" /></dd>
                        </div>
                        <div>
                            <dt class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Entry</dt>
                            <dd class="mt-1 font-mono text-sm tabular-nums text-slate-900"><x-num :value="$trade->entry_price" /></dd>
                        </div>
                        <div>
                            <dt class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Stop</dt>
                            <dd class="mt-1 font-mono text-sm tabular-nums text-rose-600"><x-num :value="$trade->stop_loss" /></dd>
                        </div>
                        <div>
                            <dt class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Target</dt>
                            <dd class="mt-1 font-mono text-sm tabular-nums text-emerald-600"><x-num :value="$trade->take_profit" /></dd>
                        </div>
                        @if ($trade->notes)
                            <div class="col-span-2 sm:col-span-4">
                                <dt class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Quick note</dt>
                                <dd class="mt-1 whitespace-pre-wrap text-sm text-slate-700">{{ $trade->notes }}</dd>
                            </div>
                        @endif
                    </dl>
                </section>

                {{-- Lifecycle --}}
                @if ($isOpen)
                    @livewire('trades.close-trade-form', ['trade' => $trade])
                @elseif ($isClosed)
                    @php
                        $pnlTone = $isWin ? 'long' : ($isBreakeven ? 'default' : 'short');
                        $pnlSign = $isWin ? '+' : '';
                    @endphp
                    <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
                        <header class="flex items-center justify-between border-b border-slate-100 px-6 py-4">
                            <div class="flex items-center gap-2">
                                <span class="flex h-7 w-7 items-center justify-center rounded-lg {{ $isWin ? 'bg-emerald-50 text-emerald-600 ring-emerald-100' : ($isBreakeven ? 'bg-slate-50 text-slate-500 ring-slate-100' : 'bg-rose-50 text-rose-600 ring-rose-100') }} ring-1">
                                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm.707-10.293a1 1 0 00-1.414 0L6.586 10.414a1 1 0 001.414 1.414L10 9.828l1.293 1.293a1 1 0 001.414 0l3.293-3.293a1 1 0 00-1.414-1.414L13 9 10.707 7.707z" clip-rule="evenodd"/></svg>
                                </span>
                                <div>
                                    <h2 class="text-base font-semibold text-slate-900">Realized P&amp;L</h2>
                                    <p class="text-xs text-slate-500">{{ $isWin ? 'Winner' : ($isBreakeven ? 'Breakeven' : 'Loser') }}</p>
                                </div>
                            </div>
                            <span class="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-mono font-semibold text-slate-600 tabular-nums">
                                Closed {{ $trade->closed_at->format('M j · H:i') }}
                            </span>
                        </header>
                        <div class="grid grid-cols-1 gap-4 px-6 py-5 sm:grid-cols-3">
                            <x-stat-card label="P&L" :tone="$pnlTone"
                                :value="$pnlSign.$fmt((string) $trade->pnl)"
                                :meta="$isWin ? 'Winner' : ($isBreakeven ? 'Breakeven' : 'Loser')" />
                            <x-stat-card label="Exit price"
                                :value="$fmt((string) $trade->exit_price)"
                                :meta="'Entry was '.$fmt((string) $trade->entry_price)" />
                            <x-stat-card label="R-Multiple"
                                :value="$rMultiple !== null ? $rMultiple.'R' : '—'"
                                :meta="$rMultiple !== null ? 'Realized vs planned risk' : 'Stop loss not set'" />
                        </div>
                        @if ($holdMinutes !== null)
                            <p class="border-t border-slate-100 bg-slate-50/50 px-6 py-3 text-xs text-slate-500">
                                Held for <strong class="font-mono tabular-nums text-slate-700">{{ $holdMinutes }}</strong> minutes
                                ({{ $trade->opened_at->diffForHumans($trade->closed_at, ['parts' => 2, 'syntax' => \Carbon\CarbonInterface::DIFF_ABSOLUTE]) }}).
                            </p>
                        @endif
                    </section>
                @elseif ($isCancelled)
                    <div class="flex items-center justify-center gap-3 rounded-2xl border border-dashed border-slate-300 bg-slate-50 px-6 py-10 text-sm text-slate-500">
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-5 w-5 text-slate-400"><path fill-rule="evenodd" d="M13.477 14.89A6 6 0 015.11 6.524l8.367 8.368zm1.414-1.414L6.524 5.11a6 6 0 018.367 8.367zM18 10a8 8 0 11-16 0 8 8 0 0116 0z" clip-rule="evenodd"/></svg>
                        Trade was cancelled — never executed in market.
                    </div>
                @endif

                {{-- Journal moved notice --}}
                <div class="flex items-start gap-3 rounded-2xl border border-amber-200 bg-amber-50 px-5 py-4 text-sm text-amber-900">
                    <svg viewBox="0 0 20 20" fill="currentColor" class="mt-0.5 h-5 w-5 shrink-0 text-amber-600"><path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a1 1 0 000 2v3a1 1 0 001 1h1a1 1 0 100-2v-3a1 1 0 00-1-1H9z" clip-rule="evenodd"/></svg>
                    <p>
                        Journal entries have moved to the new <a href="{{ route('executions.index') }}" wire:navigate class="font-semibold underline hover:text-amber-950">Executions</a> flow.
                        This legacy trade is read-only for journals; screenshots remain attached below.
                    </p>
                </div>

                @livewire('media.trade-screenshot-uploader', ['trade' => $trade])
            </div>

            {{-- Right rail --}}
            <aside>
                <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
                    <header class="flex items-center gap-2 border-b border-slate-100 px-5 py-4">
                        <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-slate-100 text-slate-600 ring-1 ring-slate-200">
                            <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM9 9V5a1 1 0 112 0v3.586l1.707 1.707a1 1 0 01-1.414 1.414L9 9z" clip-rule="evenodd"/></svg>
                        </span>
                        <h3 class="text-sm font-semibold text-slate-900">Timeline</h3>
                    </header>
                    <ol class="relative space-y-0 px-5 py-3">
                        @foreach ($timeline as $event)
                            <li class="relative flex gap-3 py-3">
                                <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full {{ $dotTone($event['tone']) }}/15 ring-1 ring-{{ $event['tone'] === 'primary' ? 'primary-100' : ($event['tone'] === 'amber' ? 'amber-100' : ($event['tone'] === 'emerald' ? 'emerald-100' : 'slate-200')) }}">
                                    <span class="h-2 w-2 rounded-full {{ $dotTone($event['tone']) }}"></span>
                                </span>
                                <div class="min-w-0 flex-1">
                                    <p class="text-sm font-medium text-slate-900">{{ $event['label'] }}</p>
                                    <p class="font-mono text-xs text-slate-400 tabular-nums">{{ $event['ts']->format('M j, Y · H:i') }}</p>
                                </div>
                            </li>
                        @endforeach
                    </ol>
                </section>
            </aside>
        </div>
    </div>
</x-app-layout>
