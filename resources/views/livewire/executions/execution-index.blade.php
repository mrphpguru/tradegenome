@php
    use App\Domain\Execution\Support\PnlCalculator;
    $fmt = static fn (?string $v): string => $v === null ? '—' : (rtrim(rtrim($v, '0'), '.') ?: '0');
@endphp

<div class="space-y-6">
    {{-- Header --}}
    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <p class="text-xs font-semibold uppercase tracking-[0.18em] text-primary-600">Trade Journal</p>
            <h1 class="mt-1 text-2xl font-semibold tracking-tight text-slate-900 sm:text-3xl">Executions</h1>
            <p class="mt-1 max-w-xl text-sm text-slate-500">
                Every planned, open, and closed run of your strategies. Track P&amp;L, R-multiples, and lifecycle status in one place.
            </p>
        </div>
        <div class="flex items-center gap-2">
            <a href="{{ route('executions.log') }}" wire:navigate
               class="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 shadow-sm transition hover:bg-slate-50"
               title="Record a trade that already happened: its entry fill and exit fills, with the broker's fees">
                Log a completed trade
            </a>
            <a
                href="{{ route('executions.create') }}"
                wire:navigate
                class="inline-flex items-center gap-2 rounded-xl bg-primary-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm shadow-primary-600/20 transition hover:bg-primary-700"
            >
                <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M10 3a1 1 0 011 1v5h5a1 1 0 110 2h-5v5a1 1 0 11-2 0v-5H4a1 1 0 110-2h5V4a1 1 0 011-1z" clip-rule="evenodd"/></svg>
                Plan Execution
            </a>
        </div>
    </div>

    @if (session('status'))
        <div class="flex items-start gap-3 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
            <svg viewBox="0 0 20 20" fill="currentColor" class="mt-0.5 h-5 w-5 shrink-0 text-emerald-600"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/></svg>
            <span>{{ session('status') }}</span>
        </div>
    @endif

    {{-- Table card --}}
    <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
        @if ($executions->isEmpty())
            <x-empty-state
                title="No executions yet"
                description="An execution is one occasion of running a strategy. Plan one to start journaling your trades."
            >
                <x-slot name="icon">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" class="h-6 w-6">
                        <path d="M13 4.5 5 13.5h6.5L11 19.5l8-9h-6.5l.5-6Z"/>
                    </svg>
                </x-slot>
                <x-slot name="action">
                    <a href="{{ route('executions.create') }}" wire:navigate class="inline-flex items-center gap-2 rounded-xl bg-primary-600 px-4 py-2 text-sm font-semibold text-white shadow-sm shadow-primary-600/20 transition hover:bg-primary-700">
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M10 3a1 1 0 011 1v5h5a1 1 0 110 2h-5v5a1 1 0 11-2 0v-5H4a1 1 0 110-2h5V4a1 1 0 011-1z" clip-rule="evenodd"/></svg>
                        Plan your first execution
                    </a>
                </x-slot>
            </x-empty-state>
        @else
            {{-- Toolbar --}}
            <div class="flex flex-col gap-4 border-b border-slate-100 bg-slate-50/50 px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
                <div class="flex flex-wrap items-center gap-3">
                    <div class="relative">
                        <div class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3">
                            <svg class="h-4 w-4 text-slate-400" viewBox="0 0 20 20" fill="currentColor">
                                <path fill-rule="evenodd" d="M9 3.5a5.5 5.5 0 100 11 5.5 5.5 0 000-11zM2 9a7 7 0 1112.452 4.391l3.328 3.329a.75.75 0 11-1.06 1.06l-3.329-3.328A7 7 0 012 9z" clip-rule="evenodd" />
                            </svg>
                        </div>
                        <input wire:model.live.debounce.300ms="search" type="search" placeholder="Search symbol or strategy..." class="block w-full rounded-md border-slate-300 pl-9 sm:text-sm focus:border-primary-500 focus:ring-primary-500" />
                    </div>
                    
                    <select wire:model.live="status" class="rounded-md border-slate-300 py-2 pl-3 pr-8 text-sm focus:border-primary-500 focus:ring-primary-500">
                        <option value="">All Statuses</option>
                        @foreach(App\Domain\Execution\Enums\ExecutionStatus::cases() as $s)
                            <option value="{{ $s->value }}">{{ ucfirst($s->value) }}</option>
                        @endforeach
                    </select>

                    <select wire:model.live="environment" class="rounded-md border-slate-300 py-2 pl-3 pr-8 text-sm focus:border-primary-500 focus:ring-primary-500">
                        <option value="">All Environments</option>
                        @foreach(App\Domain\Execution\Enums\ExecutionEnvironment::cases() as $env)
                            <option value="{{ $env->value }}">{{ strtoupper($env->value) }}</option>
                        @endforeach
                    </select>

                    <select wire:model.live="market" class="rounded-md border-slate-300 py-2 pl-3 pr-8 text-sm focus:border-primary-500 focus:ring-primary-500">
                        <option value="">All Markets</option>
                        @foreach(App\Domain\Trades\Enums\Market::cases() as $mkt)
                            <option value="{{ $mkt->value }}">{{ strtoupper($mkt->value) }}</option>
                        @endforeach
                    </select>

                    <select wire:model.live="setup" class="rounded-md border-slate-300 py-2 pl-3 pr-8 text-sm focus:border-primary-500 focus:ring-primary-500">
                        <option value="">All Setups</option>
                        @foreach(App\Domain\Execution\Enums\SentinelSetup::cases() as $su)
                            <option value="{{ $su->value }}">{{ $su->label() }}</option>
                        @endforeach
                        <option value="untagged">Not tagged</option>
                    </select>

                    <select wire:model.live="wallet" class="rounded-md border-slate-300 py-2 pl-3 pr-8 text-sm focus:border-primary-500 focus:ring-primary-500">
                        <option value="">All Wallets</option>
                        @foreach(App\Domain\Execution\Enums\FundingWallet::cases() as $w)
                            <option value="{{ $w->value }}">{{ $w->label() }}</option>
                        @endforeach
                    </select>

                    @if($search !== '' || $status !== '' || $environment !== '' || $market !== '' || $setup !== '' || $wallet !== '')
                        <button wire:click="resetFilters" type="button" class="text-sm font-medium text-slate-500 hover:text-slate-700">
                            Clear
                        </button>
                    @endif
                </div>
                <p class="text-sm text-slate-500 shrink-0">
                    Showing <span class="font-semibold text-slate-700">{{ $executions->count() }}</span>
                    of <span class="font-semibold text-slate-700">{{ $executions->total() }}</span>
                </p>
            </div>

            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-slate-50/60 text-xs uppercase tracking-wider text-slate-500">
                        <tr>
                            <th class="whitespace-nowrap px-5 py-3 text-left font-semibold">Planned</th>
                            <th class="whitespace-nowrap px-5 py-3 text-left font-semibold">Symbol</th>
                            <th class="whitespace-nowrap px-5 py-3 text-left font-semibold">Strategy</th>
                            <th class="whitespace-nowrap px-5 py-3 text-left font-semibold">Market</th>
                            <th class="whitespace-nowrap px-5 py-3 text-left font-semibold">Direction</th>
                            <th class="whitespace-nowrap px-5 py-3 text-left font-semibold">Env</th>
                            <th class="whitespace-nowrap px-5 py-3 text-right font-semibold">P&amp;L</th>
                            <th class="whitespace-nowrap px-5 py-3 text-right font-semibold">R</th>
                            <th class="whitespace-nowrap px-5 py-3 text-left font-semibold">Status</th>
                            <th class="px-5 py-3 text-right font-semibold"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($executions as $e)
                            @php
                                $pnl    = $e->realized_pnl;
                                $isWin  = $pnl !== null && PnlCalculator::isWin((string) $pnl);
                                $isLoss = $pnl !== null && PnlCalculator::isLoss((string) $pnl);
                                $cls    = $isWin ? 'text-emerald-600' : ($isLoss ? 'text-rose-600' : 'text-slate-600');
                                $sign   = $isWin ? '+' : '';
                                $isPaper = $e->execution_environment->value === 'paper';
                                
                                $groupColor = 'border-transparent';
                                $bgHover = 'hover:bg-slate-50/60';
                                if ($e->execution_group_id) {
                                    $colors = [
                                        'border-indigo-500 bg-indigo-50/30 hover:bg-indigo-50/60',
                                        'border-emerald-500 bg-emerald-50/30 hover:bg-emerald-50/60',
                                        'border-amber-500 bg-amber-50/30 hover:bg-amber-50/60',
                                        'border-rose-500 bg-rose-50/30 hover:bg-rose-50/60',
                                        'border-cyan-500 bg-cyan-50/30 hover:bg-cyan-50/60',
                                    ];
                                    $groupColor = $colors[$e->execution_group_id % 5];
                                    $bgHover = ''; // override since we added it to $groupColor
                                }
                            @endphp
                            <tr class="transition {{ $bgHover }} border-l-4 {{ $groupColor }}">
                                <td class="whitespace-nowrap px-4 py-3.5 text-slate-500 tabular-nums">
                                    {{ $e->localTime($e->planned_at)->format('M j, Y') }}
                                    <span class="block text-xs text-slate-400">{{ $e->localTime($e->planned_at)->format('H:i') }}</span>
                                </td>
                                <td class="px-5 py-3.5">
                                    <span class="font-semibold text-slate-900">{{ $e->symbol }}</span>
                                    <x-trade-source-badges :execution="$e" class="mt-1 flex" />
                                    @if ($e->execution_group_id)
                                        <a href="{{ route('groups.show', $e->execution_group_id) }}" class="mt-1 flex items-center gap-1 text-[10px] font-medium text-slate-500 hover:text-slate-700">
                                            <svg viewBox="0 0 20 20" fill="currentColor" class="h-3 w-3"><path fill-rule="evenodd" d="M12.586 4.586a2 2 0 112.828 2.828l-3 3a2 2 0 01-2.828 0 1 1 0 00-1.414 1.414 4 4 0 005.656 0l3-3a4 4 0 00-5.656-5.656l-1.5 1.5a1 1 0 101.414 1.414l1.5-1.5zm-5 5a2 2 0 012.828 0 1 1 0 101.414-1.414 4 4 0 00-5.656 0l-3 3a4 4 0 105.656 5.656l1.5-1.5a1 1 0 10-1.414-1.414l-1.5 1.5a2 2 0 11-2.828-2.828l3-3z" clip-rule="evenodd"/></svg>
                                            Group #{{ $e->execution_group_id }}
                                        </a>
                                    @endif
                                </td>
                                <td class="px-5 py-3.5">
                                    <div class="flex flex-col">
                                        <span class="text-sm font-medium text-slate-700">{{ $e->strategyVersion->strategy->name }}</span>
                                        <span class="text-xs text-slate-500">v{{ $e->strategyVersion->version_number }}</span>
                                    </div>
                                </td>
                                <td class="px-5 py-3.5">
                                    <span class="inline-flex items-center rounded-md bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700">
                                        {{ strtoupper($e->market->value) }}
                                    </span>
                                </td>
                                <td class="px-5 py-3.5"><x-direction-badge :direction="$e->direction" /></td>
                                <td class="px-5 py-3.5">
                                    <span @class([
                                        'inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-semibold ring-1',
                                        'bg-amber-50 text-amber-700 ring-amber-100' => $isPaper,
                                        'bg-emerald-50 text-emerald-700 ring-emerald-100' => ! $isPaper,
                                    ])>
                                        <span @class([
                                            'h-1.5 w-1.5 rounded-full',
                                            'bg-amber-500' => $isPaper,
                                            'bg-emerald-500' => ! $isPaper,
                                        ])></span>
                                        {{ strtoupper($e->execution_environment->value) }}
                                    </span>
                                </td>
                                <td class="whitespace-nowrap px-5 py-3.5 text-right tabular-nums">
                                    @if ($pnl !== null)
                                        <span class="font-semibold {{ $cls }}">{{ $sign.$fmt((string) $pnl) }}</span>
                                    @else
                                        <span class="text-slate-300">—</span>
                                    @endif
                                </td>
                                <td class="whitespace-nowrap px-5 py-3.5 text-right tabular-nums text-slate-500">
                                    {{ $e->realized_r !== null ? $e->realized_r.'R' : '—' }}
                                </td>
                                <td class="px-5 py-3.5"><x-execution-status-badge :status="$e->status" /></td>
                                <td class="whitespace-nowrap px-5 py-3.5 text-right">
                                    <a href="{{ route('executions.show', $e) }}" wire:navigate class="inline-flex items-center gap-1 text-sm font-semibold text-primary-600 hover:text-primary-700">
                                        Open
                                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-3.5 w-3.5"><path fill-rule="evenodd" d="M10.293 3.293a1 1 0 011.414 0l6 6a1 1 0 010 1.414l-6 6a1 1 0 01-1.414-1.414L14.586 11H3a1 1 0 110-2h11.586l-4.293-4.293a1 1 0 010-1.414z" clip-rule="evenodd"/></svg>
                                    </a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($executions->hasPages())
                <div class="border-t border-slate-100 bg-slate-50/40 px-5 py-3">
                    {{ $executions->links() }}
                </div>
            @endif
        @endif
    </section>
</div>
