<div>
    @if ($authorized)
        @php
            $band = $readiness >= 80 ? 'text-emerald-600' : ($readiness >= 40 ? 'text-amber-600' : 'text-rose-600');
            $bar = $readiness >= 80 ? 'bg-emerald-500' : ($readiness >= 40 ? 'bg-amber-500' : 'bg-rose-500');
        @endphp
        <div class="mt-2 rounded border border-gray-100 bg-gray-50/60 p-2">
            <div class="flex items-center justify-between mb-1.5">
                <span class="text-[10px] uppercase tracking-wide text-gray-400">Pre-trade checklist</span>
                <span class="text-[11px] font-semibold {{ $band }}">{{ $readiness }}% ready</span>
            </div>
            <div class="h-1 rounded bg-gray-200 overflow-hidden mb-2">
                <div class="h-full {{ $bar }}" style="width: {{ $readiness }}%"></div>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-x-3 gap-y-1">
                @foreach ($items as $key => $label)
                    <label class="flex items-center gap-2 text-[11px] text-gray-600 cursor-pointer">
                        <input type="checkbox" wire:model.live="{{ $key }}" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500 h-3.5 w-3.5">
                        <span>{{ $label }}</span>
                    </label>
                @endforeach
            </div>
        </div>
    @endif
</div>
