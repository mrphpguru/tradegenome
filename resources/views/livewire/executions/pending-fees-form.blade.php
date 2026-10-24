<div>
    @if ($pending->isNotEmpty())
        <section class="rounded-2xl border border-amber-200 bg-amber-50/60 shadow-sm">
            <header class="border-b border-amber-100 px-6 py-4">
                <h2 class="text-base font-semibold text-slate-900">Fees pending · {{ $pending->count() }} fill{{ $pending->count() === 1 ? '' : 's' }}</h2>
                <p class="text-xs text-slate-600">Captured from the Sentinel chart before the broker showed the fee. P&amp;L and R are before fees until you enter the actual fee of each fill.</p>
            </header>
            <div class="space-y-3 px-6 py-4">
                @foreach ($pending as $leg)
                    <form wire:submit="save({{ $leg->id }})" wire:key="fee-{{ $leg->id }}" class="flex flex-wrap items-end gap-3">
                        <div class="min-w-[220px] text-sm text-slate-700">
                            <span class="font-mono tabular-nums">{{ optional($execution->localTime($leg->executed_at))->format('M j · H:i') }}</span>
                            · {{ str_replace('_', ' ', $leg->kind->value) }} {{ $leg->side->value }}
                            <span class="font-mono tabular-nums">{{ rtrim(rtrim((string) $leg->quantity, '0'), '.') }} @ {{ rtrim(rtrim((string) $leg->price, '0'), '.') }}</span>
                        </div>
                        <div class="space-y-1">
                            <label class="text-xs font-medium text-slate-600">Actual fee ({{ $execution->currencyLabel() }})</label>
                            <input wire:model="fees.{{ $leg->id }}" inputmode="decimal" class="block w-36 rounded-xl border-slate-200 bg-white px-3 py-2 font-mono text-sm tabular-nums shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30">
                        </div>
                        <button type="submit" class="rounded-xl bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-700">Save fee</button>
                        @error('fees.'.$leg->id) <p class="w-full text-xs text-rose-600">{{ $message }}</p> @enderror
                    </form>
                @endforeach
            </div>
        </section>
    @endif
</div>
