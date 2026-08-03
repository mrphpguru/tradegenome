{{-- Advanced · original control-center surfaces (docs/api-work/MARKET_DATA_CONTROL_CENTER.md) --}}
@php
    use App\Domain\MarketData\MarketServices\StorageEstimator;
@endphp

<div class="space-y-4">
    <div class="rounded-xl border border-gray-200 bg-white dark:border-gray-800 dark:bg-gray-900">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-100 px-5 py-3 dark:border-gray-800">
            <div>
                <h2 class="text-[13px] font-semibold text-gray-900 dark:text-gray-100">Market Universe (option chain)</h2>
                <p class="text-[11px] text-gray-500">OFF stops collection — identities and history stay. Prefer the onboard wizard above for new markets.</p>
            </div>
            <button type="button" wire:click="seedUniverseFromConfig"
                    class="rounded-md border border-gray-300 px-3 py-1.5 text-[11px] font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:text-gray-200"
                    wire:confirm="Seed/refresh option_chain policies from config underlyings?">
                Seed from capture config
            </button>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full text-left text-[12px]">
                <thead class="bg-gray-50 text-[10px] uppercase tracking-wide text-gray-500 dark:bg-gray-800/60">
                    <tr>
                        <th class="px-5 py-2">Market</th>
                        <th class="px-3 py-2">Product</th>
                        <th class="px-3 py-2">Collecting</th>
                        <th class="px-5 py-2 text-right">Action</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                    @forelse ($markets as $m)
                        @php $on = (bool) $m->is_active && (bool) $m->live_enabled; @endphp
                        <tr>
                            <td class="px-5 py-2.5 font-medium">{{ $m->symbol }}</td>
                            <td class="px-3 py-2.5 font-mono text-[11px]">{{ $m->product_code }}</td>
                            <td class="px-3 py-2.5">{{ $on ? 'ON' : 'OFF' }}</td>
                            <td class="px-5 py-2.5 text-right">
                                @if ($on)
                                    <button type="button" wire:click="toggleMarket({{ $m->asset_id }}, false)" class="text-[11px] text-rose-600">Turn OFF</button>
                                @else
                                    <button type="button" wire:click="toggleMarket({{ $m->asset_id }}, true)" class="text-[11px] text-emerald-700">Turn ON</button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="px-5 py-6 text-center text-gray-500">No option markets seeded.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @if ($proposal)
        <div class="rounded-xl border-2 border-gray-900 bg-white p-5 dark:border-gray-100 dark:bg-gray-900">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <div class="text-[10px] font-semibold uppercase tracking-wide text-gray-400">Impact preview — nothing applied yet</div>
                    <h2 class="mt-0.5 text-[15px] font-semibold text-gray-900 dark:text-gray-100">{{ $proposal['summary'] }}</h2>
                </div>
                <button type="button" wire:click="discardProposal" class="shrink-0 text-[11px] text-gray-500 underline">Discard</button>
            </div>

            <p class="mt-2 text-[12px] text-gray-600 dark:text-gray-300">
                {{ $proposal['rows_delta_label'] }} rows/day · {{ $proposal['bytes_delta_label'] }}/day
            </p>

            @if ($proposal['warnings'] !== [])
                <ul class="mt-3 space-y-1.5">
                    @foreach ($proposal['warnings'] as $warning)
                        <li class="rounded-lg px-3 py-2 text-[12px] {{ $warning['tone'] }}">
                            <span class="font-medium">{{ $warning['title'] }}</span>
                            @if (($warning['detail'] ?? '') !== '')
                                <span class="block opacity-80">{{ $warning['detail'] }}</span>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif

            @if ($proposal['requires_budget'])
                <label class="mt-3 flex items-start gap-2 text-[12px] text-gray-700 dark:text-gray-300">
                    <input type="checkbox" wire:model="acknowledgeBudget" class="mt-0.5 rounded border-gray-300" />
                    <span>I accept the storage impact of this change.</span>
                </label>
                @error('acknowledgeBudget') <p class="mt-1 text-[11px] text-rose-600">{{ $message }}</p> @enderror
            @endif

            {{-- Turning collection off cannot be undone for the window it was off — the operator
                 must retype the scope name, so this can never be a single misplaced click. --}}
            @if ($proposal['requires_typed'])
                <div class="mt-3 rounded-lg border border-rose-200 bg-rose-50 p-3 dark:border-rose-800 dark:bg-rose-500/10">
                    <p class="text-[12px] font-medium text-rose-800 dark:text-rose-200">
                        Permanent data loss — nothing will be captured for this scope while it is off, and that
                        window cannot be backfilled later.
                    </p>
                    <label class="mt-2 block text-[11px] text-rose-800 dark:text-rose-200">
                        Type <span class="font-mono font-semibold">{{ $proposal['scope_label'] }}</span> to confirm
                        <input type="text" wire:model.live="confirmName" autocomplete="off"
                               class="mt-1 w-full max-w-xs rounded-lg border-rose-300 text-[12px] dark:border-rose-700 dark:bg-gray-900" />
                    </label>
                    @error('confirmName') <p class="mt-1 text-[11px] text-rose-700">{{ $message }}</p> @enderror
                </div>
            @endif

            <input type="text" wire:model="changeReason" placeholder="Reason for the audit trail (optional)"
                   class="mt-3 w-full max-w-md rounded-lg border-gray-300 text-[12px] dark:border-gray-700 dark:bg-gray-800" />

            <div class="mt-4 flex flex-wrap items-center gap-2">
                <button type="button" wire:click="confirm"
                        @disabled($proposal['blocked'])
                        class="rounded-lg bg-gray-900 px-4 py-2 text-[13px] font-medium text-white disabled:cursor-not-allowed disabled:opacity-40 dark:bg-gray-100 dark:text-gray-900">
                    Apply
                </button>
                @if ($proposal['blocked'])
                    <span class="text-[11px] text-gray-500">This change is blocked and cannot be applied.</span>
                @endif
            </div>
        </div>
    @endif

    <div class="flex flex-wrap items-center gap-2 rounded-xl border border-gray-200 bg-white p-2 dark:border-gray-800 dark:bg-gray-900">
        <input type="search" wire:model.live.debounce.300ms="search" placeholder="Search identities…"
               class="h-8 min-w-[200px] flex-1 rounded-lg border-gray-200 text-[12px] dark:border-gray-700 dark:bg-gray-800" />
        <div class="flex rounded-lg bg-gray-100 p-0.5 dark:bg-gray-800">
            @foreach (['asset' => 'Asset', 'product' => 'Product', 'instrument' => 'Instrument'] as $value => $label)
                <button type="button" wire:click="setGrain('{{ $value }}')"
                        @class(['rounded-md px-2.5 py-1 text-[11px]', 'bg-white shadow-sm' => $grain === $value])>{{ $label }}</button>
            @endforeach
        </div>
    </div>

    <div class="overflow-hidden rounded-xl border border-gray-200 bg-white dark:border-gray-800 dark:bg-gray-900">
        <table class="w-full text-left text-[12px]">
            <thead class="border-b bg-gray-50 text-[10px] uppercase text-gray-500 dark:border-gray-800 dark:bg-gray-800/50">
                <tr>
                    <th class="px-4 py-2">Entity</th>
                    <th class="px-3 py-2">Kind</th>
                    <th class="px-3 py-2">Venue</th>
                    <th class="px-3 py-2 text-right">Rows/day</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                @forelse ($rows as $row)
                    @php $key = $row->grain.':'.$row->id; @endphp
                    <tr wire:click="toggle('{{ $key }}')" class="cursor-pointer hover:bg-gray-50 dark:hover:bg-gray-800/50">
                        <td class="px-4 py-2.5 font-medium">{{ $row->name }}</td>
                        <td class="px-3 py-2.5">{{ $row->kind }}</td>
                        <td class="px-3 py-2.5">{{ $row->venue }}</td>
                        <td class="px-3 py-2.5 text-right tabular-nums">{{ $row->rowsLabel() }}</td>
                    </tr>
                    @if ($expanded === $key && $detail)
                        <tr>
                            <td colspan="4" class="px-4 py-4">
                                @include('livewire.admin.partials.control-center-detail', ['detail' => $detail, 'row' => $row, 'tab' => $tab])
                            </td>
                        </tr>
                    @endif
                @empty
                    <tr><td colspan="4" class="px-4 py-8 text-center text-gray-400">Nothing matches.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
