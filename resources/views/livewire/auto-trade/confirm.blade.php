{{-- Password check before a save (doc 98 §6.2). $what = the form being saved. --}}
@if ($confirming === $what)
    <div class="mt-4 grid gap-3 rounded-xl border border-primary-200 bg-primary-50 p-4 sm:grid-cols-[1fr_auto_auto] sm:items-end">
        <div>
            <label for="pw-{{ $what }}" class="text-sm font-medium text-slate-900">Your password, to save</label>
            <p class="text-xs text-slate-600">Safer changes work at once. Riskier ones wait ({{ $waitText }}) and can be cancelled on Overview.</p>
            <input id="pw-{{ $what }}" type="password" wire:model="password" wire:keydown.enter="save" autocomplete="current-password"
                   class="mt-2 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-900 focus:border-primary-500 focus:ring-primary-500">
            @error('password') <p class="mt-1 text-sm text-rose-600" role="alert">{{ $message }}</p> @enderror
        </div>
        <button type="button" wire:click="save" class="rounded-xl bg-primary-600 px-4 py-2 text-sm font-medium text-white hover:bg-primary-700">Save</button>
        <button type="button" wire:click="cancelSave" class="rounded-xl border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Discard changes</button>
    </div>
@else
    <div class="mt-4">
        <button type="button" wire:click="askSave('{{ $what }}')" class="rounded-xl bg-primary-600 px-4 py-2 text-sm font-medium text-white hover:bg-primary-700">Save changes…</button>
    </div>
@endif
