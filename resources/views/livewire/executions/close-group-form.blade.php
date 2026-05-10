<div>
    @if ($openExecutions->isNotEmpty())
        @if (!$isOpen)
            <button type="button" wire:click="$toggle('isOpen')" class="mt-4 inline-flex items-center justify-center gap-1.5 rounded-lg border border-rose-200 bg-rose-50 px-4 py-2 text-sm font-semibold text-rose-700 shadow-sm transition-all hover:bg-rose-100 hover:text-rose-900 focus:outline-none focus:ring-2 focus:ring-rose-500 focus:ring-offset-2">
                <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.28 7.22a.75.75 0 00-1.06 1.06L8.94 10l-1.72 1.72a.75.75 0 101.06 1.06L10 11.06l1.72 1.72a.75.75 0 101.06-1.06L11.06 10l1.72-1.72a.75.75 0 00-1.06-1.06L10 8.94 8.28 7.22z" clip-rule="evenodd"/></svg>
                Close Open Legs ({{ $openExecutions->count() }})
            </button>
        @else
            <div class="mt-4 rounded-2xl border border-slate-200 bg-white shadow-sm">
                <header class="flex items-center justify-between border-b border-slate-100 px-6 py-4 bg-rose-50/50 rounded-t-2xl">
                    <div class="flex items-center gap-2">
                        <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-rose-100 text-rose-600 ring-1 ring-rose-200">
                            <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.28 7.22a.75.75 0 00-1.06 1.06L8.94 10l-1.72 1.72a.75.75 0 101.06 1.06L10 11.06l1.72 1.72a.75.75 0 101.06-1.06L11.06 10l1.72-1.72a.75.75 0 00-1.06-1.06L10 8.94 8.28 7.22z" clip-rule="evenodd"/></svg>
                        </span>
                        <div>
                            <h2 class="text-base font-semibold text-slate-900">Close Open Positions</h2>
                            <p class="text-xs text-slate-500">Provide exit prices to close all remaining legs.</p>
                        </div>
                    </div>
                    <button type="button" wire:click="$toggle('isOpen')" class="text-slate-400 hover:text-slate-500">
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-5 w-5"><path d="M6.28 5.22a.75.75 0 00-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 101.06 1.06L10 11.06l3.72 3.72a.75.75 0 101.06-1.06L11.06 10l3.72-3.72a.75.75 0 00-1.06-1.06L10 8.94 6.28 5.22z"/></svg>
                    </button>
                </header>

                <form wire:submit="closeAll" class="px-6 py-6 pb-6">
                    <div class="mb-6 grid grid-cols-1 sm:grid-cols-2">
                        <div>
                            <x-input-label for="executed_at" value="Exit Date & Time" />
                            <x-text-input id="executed_at" type="datetime-local" class="mt-1 block w-full" wire:model="executed_at" required />
                            <x-input-error :messages="$errors->get('executed_at')" class="mt-2" />
                        </div>
                    </div>

                    <div class="space-y-4">
                        @foreach ($openExecutions as $execution)
                            <div class="grid grid-cols-1 gap-6 sm:grid-cols-3 rounded-lg border border-slate-100 bg-slate-50 p-5 transition-opacity duration-200 items-center" x-data="{ selected: @entangle('closes.'.$execution->id.'.selected') }" :class="{ 'opacity-50': ! selected }">
                                <div class="flex items-center gap-3">
                                    <div class="flex h-5 items-center">
                                        <input id="selected_{{ $execution->id }}" wire:model.live="closes.{{ $execution->id }}.selected" type="checkbox" class="h-5 w-5 rounded border-slate-300 text-primary-600 focus:ring-primary-600">
                                    </div>
                                    <div class="flex flex-col justify-center">
                                        <label for="selected_{{ $execution->id }}" class="font-semibold text-slate-900 cursor-pointer text-base">{{ $execution->symbol }}</label>
                                        <span class="text-xs text-slate-500 mt-0.5"><x-direction-badge :direction="$execution->direction" /></span>
                                    </div>
                                </div>
                                <div>
                                    <x-input-label for="price_{{ $execution->id }}" value="Exit Price" />
                                    <div class="relative mt-1">
                                        <div class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3">
                                            <span class="text-slate-500 sm:text-sm">$</span>
                                        </div>
                                        <x-text-input id="price_{{ $execution->id }}" type="text" inputmode="decimal" class="block w-full" style="padding-left: 1.75rem;" wire:model="closes.{{ $execution->id }}.price" placeholder="0.00" x-bind:disabled="! selected" />
                                    </div>
                                    <x-input-error :messages="$errors->get('closes.'.$execution->id.'.price')" class="mt-1" />
                                </div>
                                <div>
                                    <x-input-label for="fees_{{ $execution->id }}" value="Fees (Optional)" />
                                    <div class="relative mt-1">
                                        <div class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3">
                                            <span class="text-slate-500 sm:text-sm">$</span>
                                        </div>
                                        <x-text-input id="fees_{{ $execution->id }}" type="text" inputmode="decimal" class="block w-full" style="padding-left: 1.75rem;" wire:model="closes.{{ $execution->id }}.fees" placeholder="0.00" x-bind:disabled="! selected" />
                                    </div>
                                    <x-input-error :messages="$errors->get('closes.'.$execution->id.'.fees')" class="mt-1" />
                                </div>
                            </div>
                        @endforeach
                    </div>

                    <div class="mt-6 flex justify-end gap-3">
                        <button type="button" wire:click="$toggle('isOpen')" class="inline-flex items-center rounded-md border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 shadow-sm hover:bg-slate-50 focus:outline-none focus:ring-2 focus:ring-primary-500 focus:ring-offset-2">
                            Cancel
                        </button>
                        <button type="submit" class="inline-flex items-center rounded-md border border-transparent bg-primary-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-primary-700 focus:outline-none focus:ring-2 focus:ring-primary-500 focus:ring-offset-2 transition-colors">
                            <span wire:loading.remove wire:target="closeAll">Close Selected Legs</span>
                            <span wire:loading wire:target="closeAll">Closing...</span>
                        </button>
                    </div>
                </form>
            </div>
        @endif
    @endif
</div>
