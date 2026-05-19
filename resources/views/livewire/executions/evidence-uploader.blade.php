@php
    use App\Domain\Evidence\Enums\EvidenceCategory;

    $categoryTone = static fn (EvidenceCategory $c): string => match ($c) {
        EvidenceCategory::Setup      => 'bg-sky-50 text-sky-700 ring-sky-200',
        EvidenceCategory::Entry      => 'bg-primary-50 text-primary-700 ring-primary-200',
        EvidenceCategory::Adjustment => 'bg-emerald-50 text-emerald-700 ring-emerald-200',
        EvidenceCategory::Hedge      => 'bg-violet-50 text-violet-700 ring-violet-200',
        EvidenceCategory::Exit       => 'bg-slate-100 text-slate-700 ring-slate-200',
        EvidenceCategory::Mistake    => 'bg-rose-50 text-rose-700 ring-rose-200',
        EvidenceCategory::Review     => 'bg-amber-50 text-amber-700 ring-amber-200',
    };

    $fmtBytes = static function (int $bytes): string {
        if ($bytes < 1024)        return $bytes.' B';
        if ($bytes < 1048576)     return number_format($bytes / 1024, 1).' KB';
        return number_format($bytes / 1048576, 1).' MB';
    };
@endphp

<section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
    <header class="flex items-center justify-between border-b border-slate-100 px-6 py-4">
        <div class="flex items-center gap-2">
            <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-slate-100 text-slate-600 ring-1 ring-slate-200">
                <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M4 5a2 2 0 012-2h8a2 2 0 012 2v10a2 2 0 01-2 2H6a2 2 0 01-2-2V5zm10 8H6l2-3 2 2 3-4 1 5z" clip-rule="evenodd"/></svg>
            </span>
            <div>
                <h2 class="text-base font-semibold text-slate-900">Evidence</h2>
                <p class="text-xs text-slate-500">Chart snapshots that anchor the trade in visual memory.</p>
            </div>
        </div>
        @if ($evidence->isNotEmpty())
            <span class="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-600 tabular-nums">{{ $evidence->count() }}</span>
        @endif
    </header>

    {{-- ===========================
         Existing evidence grid
         =========================== --}}
    @if ($evidence->isNotEmpty())
        <ul class="grid grid-cols-1 gap-3 px-6 py-4 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($evidence as $item)
                <li class="group relative overflow-hidden rounded-xl border border-slate-200 bg-slate-50">
                    @if ($item->isImage())
                        <a href="{{ route('evidence.file', $item) }}" target="_blank" rel="noopener" class="block aspect-video w-full overflow-hidden bg-slate-200">
                            <img src="{{ route('evidence.file', $item) }}" alt="{{ $item->caption ?? $item->original_name }}"
                                class="h-full w-full object-cover transition group-hover:scale-[1.02]" loading="lazy">
                        </a>
                    @else
                        <div class="flex aspect-video items-center justify-center text-xs text-slate-500">
                            {{ $item->mime_type }}
                        </div>
                    @endif

                    <div class="space-y-1 px-3 py-2">
                        <div class="flex items-center justify-between gap-2">
                            <span class="inline-flex items-center rounded-full px-2 py-0.5 text-[10px] font-semibold uppercase ring-1 {{ $categoryTone($item->category) }}">
                                {{ $item->category->label() }}
                            </span>
                            <span class="font-mono text-[10px] tabular-nums text-slate-500">{{ $item->captured_at->format('M j · H:i') }}</span>
                        </div>
                        @if ($item->caption)
                            <p class="line-clamp-2 text-xs text-slate-700">{{ $item->caption }}</p>
                        @endif
                        <div class="flex items-center justify-between pt-1 text-[10px] text-slate-400">
                            <span class="truncate" title="{{ $item->original_name }}">{{ $item->original_name }}</span>
                            <span class="tabular-nums">{{ $fmtBytes($item->size_bytes) }}</span>
                        </div>
                    </div>

                    <button type="button"
                        wire:click="delete({{ $item->id }})"
                        wire:confirm="Delete this evidence? This cannot be undone."
                        class="absolute right-2 top-2 inline-flex h-7 w-7 items-center justify-center rounded-full bg-white/90 text-slate-500 opacity-0 ring-1 ring-slate-200 shadow-sm transition hover:bg-rose-50 hover:text-rose-600 group-hover:opacity-100">
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-3.5 w-3.5"><path fill-rule="evenodd" d="M9 2a1 1 0 00-.894.553L7.382 4H4a1 1 0 000 2v10a2 2 0 002 2h8a2 2 0 002-2V6a1 1 0 100-2h-3.382l-.724-1.447A1 1 0 0011 2H9zM7 8a1 1 0 012 0v6a1 1 0 11-2 0V8zm5-1a1 1 0 00-1 1v6a1 1 0 102 0V8a1 1 0 00-1-1z" clip-rule="evenodd"/></svg>
                    </button>
                </li>
            @endforeach
        </ul>
    @endif

    {{-- ===========================
         Upload form
         =========================== --}}
    <div class="border-t border-slate-100 bg-slate-50/40 px-6 py-5">
        <form wire:submit.prevent="save" class="space-y-4">

            {{-- Moment presets — UI sugar, fills category + caption template --}}
            <div>
                <p class="mb-2 text-[10px] font-semibold uppercase tracking-wider text-slate-400">Quick moment</p>
                <div class="flex flex-wrap gap-1.5">
                    @foreach ($moments as $key => $label)
                        <button type="button" wire:click="applyMoment('{{ $key }}')"
                            class="inline-flex items-center rounded-full bg-white px-3 py-1 text-xs font-medium text-slate-600 ring-1 ring-slate-200 transition hover:bg-slate-100">
                            {{ $label }}
                        </button>
                    @endforeach
                </div>
            </div>

            {{-- File picker + drag-drop --}}
            <div x-data="{ dragging: false }"
                @dragover.prevent="dragging = true"
                @dragleave.prevent="dragging = false"
                @drop.prevent="dragging = false; if ($event.dataTransfer.files.length) { $wire.upload('upload', $event.dataTransfer.files[0]) }"
                :class="dragging ? 'border-primary-400 bg-primary-50/40' : 'border-slate-300 bg-white'"
                class="flex flex-col items-center justify-center gap-2 rounded-xl border-2 border-dashed px-4 py-6 text-center transition">
                @if ($upload)
                    <div class="flex w-full items-center justify-between gap-3 text-sm">
                        <span class="truncate text-slate-700">{{ $upload->getClientOriginalName() }}</span>
                        <button type="button" wire:click="$set('upload', null)" class="text-xs font-medium text-rose-600 hover:text-rose-700">Remove</button>
                    </div>
                    @if (str_starts_with((string) $upload->getMimeType(), 'image/'))
                        <img src="{{ $upload->temporaryUrl() }}" alt="preview" class="max-h-40 rounded-lg ring-1 ring-slate-200">
                    @endif
                @else
                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-6 w-6 text-slate-400"><path fill-rule="evenodd" d="M4 5a2 2 0 012-2h8a2 2 0 012 2v10a2 2 0 01-2 2H6a2 2 0 01-2-2V5zm6 9.5l-3-3 1.4-1.4L9 11.7V7h2v4.7l.6-.6L13 12.5l-3 3z" clip-rule="evenodd"/></svg>
                    <p class="text-sm font-medium text-slate-700">Drop a screenshot here</p>
                    <label class="cursor-pointer text-xs font-semibold text-primary-700 hover:text-primary-800">
                        or browse
                        <input type="file" wire:model="upload" accept="image/jpeg,image/png,image/webp" class="sr-only">
                    </label>
                    <p class="text-[10px] text-slate-400">JPG · PNG · WebP · up to 5 MB</p>
                @endif
            </div>
            @error('upload') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror

            {{-- Category + captured_at --}}
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <div>
                    <label class="block text-xs font-semibold text-slate-600">Category</label>
                    <select wire:model="category" class="mt-1 block w-full rounded-lg border-slate-200 text-sm shadow-sm focus:border-primary-400 focus:ring-primary-200">
                        @foreach ($categories as $option)
                            <option value="{{ $option->value }}">{{ $option->label() }}</option>
                        @endforeach
                    </select>
                    @error('category') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="block text-xs font-semibold text-slate-600">Captured at</label>
                    <input type="datetime-local" wire:model.blur="captured_at"
                        class="mt-1 block w-full rounded-lg border-slate-200 text-sm shadow-sm focus:border-primary-400 focus:ring-primary-200">
                    @error('captured_at') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
                </div>
            </div>

            {{-- Caption --}}
            <div>
                <label class="block text-xs font-semibold text-slate-600">Caption <span class="font-normal text-slate-400">optional</span></label>
                <textarea wire:model.blur="caption" rows="2" maxlength="500"
                    placeholder="What does this screenshot show?"
                    class="mt-1 block w-full rounded-lg border-slate-200 text-sm shadow-sm focus:border-primary-400 focus:ring-primary-200"></textarea>
                @error('caption') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
            </div>

            <div class="flex items-center justify-end gap-3">
                <button type="submit"
                    class="inline-flex items-center justify-center gap-2 rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-primary-500 disabled:cursor-not-allowed disabled:opacity-50"
                    wire:loading.attr="disabled" wire:target="save,upload">
                    <span wire:loading.remove wire:target="save">Save evidence</span>
                    <span wire:loading wire:target="save">Saving…</span>
                </button>
            </div>
        </form>
    </div>
</section>
