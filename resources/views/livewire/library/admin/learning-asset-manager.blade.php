<div class="space-y-4">
    @php use App\Domain\Validation\Library\Enums\LearningSection; use App\Domain\Validation\Library\Enums\MediaType; @endphp

    {{-- Header --}}
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <a href="{{ route('library.strategy', $strategy->id) }}" wire:navigate class="inline-flex items-center gap-1 text-xs font-medium text-slate-500 hover:text-slate-700">
                <svg viewBox="0 0 20 20" fill="currentColor" class="h-3.5 w-3.5"><path fill-rule="evenodd" d="M12.79 5.23a.75.75 0 0 1 0 1.06L9.06 10l3.73 3.71a.75.75 0 1 1-1.06 1.06l-4.25-4.24a.75.75 0 0 1 0-1.06l4.25-4.24a.75.75 0 0 1 1.06 0z" clip-rule="evenodd"/></svg>
                Back to {{ $strategy->name }}
            </a>
            <h1 class="mt-1 text-xl font-semibold text-slate-900">Learning assets</h1>
            <p class="text-xs text-slate-500">Admin-authored teaching media. Published assets appear on the strategy's "Learn this strategy" section.</p>
        </div>
    </div>

    {{-- Add asset --}}
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="text-sm font-semibold text-slate-900">Add an asset</h2>

        @if ($error)
            <p class="mt-2 rounded-md bg-rose-50 px-3 py-2 text-xs font-medium text-rose-700">{{ $error }}</p>
        @endif

        <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
            <label class="block">
                <span class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Section</span>
                <select wire:model="section" class="mt-1 w-full rounded-md border-slate-300 text-sm">
                    @foreach ($sectionOptions as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>

            <label class="block">
                <span class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Title <span class="text-slate-300">(optional)</span></span>
                <input type="text" wire:model="title" class="mt-1 w-full rounded-md border-slate-300 text-sm" placeholder="e.g. Clean breakout on NIFTY" />
            </label>

            <label class="block">
                <span class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Upload file <span class="text-slate-300">(image · MP4 · PDF)</span></span>
                <input type="file" wire:model="file" class="mt-1 w-full text-sm text-slate-600 file:mr-3 file:rounded-md file:border-0 file:bg-primary-50 file:px-3 file:py-1.5 file:text-xs file:font-semibold file:text-primary-700" />
                <span wire:loading wire:target="file" class="mt-1 block text-[11px] text-slate-400">Uploading…</span>
                @error('file') <span class="mt-1 block text-[11px] text-rose-600">{{ $message }}</span> @enderror
            </label>

            <label class="block">
                <span class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">…or YouTube URL</span>
                <input type="url" wire:model="url" class="mt-1 w-full rounded-md border-slate-300 text-sm" placeholder="https://youtu.be/…" />
                @error('url') <span class="mt-1 block text-[11px] text-rose-600">{{ $message }}</span> @enderror
            </label>

            <label class="block sm:col-span-2">
                <span class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Caption <span class="text-slate-300">(optional)</span></span>
                <input type="text" wire:model="caption" class="mt-1 w-full rounded-md border-slate-300 text-sm" placeholder="One line describing what to notice" />
            </label>

            <label class="block sm:col-span-2">
                <span class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Alt text <span class="text-slate-300">(accessibility, images)</span></span>
                <input type="text" wire:model="alt" class="mt-1 w-full rounded-md border-slate-300 text-sm" />
            </label>
        </div>

        <div class="mt-3 flex items-center justify-between">
            <label class="inline-flex items-center gap-2 text-sm text-slate-600">
                <input type="checkbox" wire:model="published" class="rounded border-slate-300 text-primary-600" />
                Publish immediately
            </label>
            <button type="button" wire:click="addAsset" wire:loading.attr="disabled" wire:target="addAsset,file"
                    class="inline-flex items-center gap-1.5 rounded-md bg-primary-600 px-3 py-2 text-xs font-semibold text-white hover:bg-primary-700 disabled:opacity-60">
                <span wire:loading.remove wire:target="addAsset">Add asset</span>
                <span wire:loading wire:target="addAsset">Saving…</span>
            </button>
        </div>
    </section>

    {{-- Existing assets --}}
    @forelse ($grouped as $sectionValue => $assets)
        @php $section = LearningSection::from($sectionValue); @endphp
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <h2 class="text-sm font-semibold text-slate-900">{{ $section->label() }} <span class="text-slate-400">· {{ $assets->count() }}</span></h2>
            <ul class="mt-3 divide-y divide-slate-100">
                @foreach ($assets as $asset)
                    <li class="flex items-center gap-3 py-2.5" wire:key="asset-{{ $asset->id }}">
                        {{-- Thumb / type --}}
                        <div class="h-12 w-12 shrink-0 overflow-hidden rounded-lg bg-slate-100">
                            @if ($asset->type === MediaType::Image)
                                <img src="{{ $asset->src() }}" alt="" loading="lazy" class="h-full w-full object-cover" />
                            @else
                                <div class="flex h-full w-full items-center justify-center text-[10px] font-semibold uppercase text-slate-500">{{ $asset->type->value }}</div>
                            @endif
                        </div>

                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-medium text-slate-700">{{ $asset->title ?: ($asset->original_name ?: $asset->url) }}</p>
                            <p class="truncate text-[11px] text-slate-400">
                                {{ $asset->type->label() }}@if ($asset->humanSize()) · {{ $asset->humanSize() }}@endif
                                @if (! $asset->published) · <span class="text-amber-600">unpublished</span>@endif
                            </p>
                        </div>

                        {{-- Reorder --}}
                        <div class="flex flex-col">
                            <button type="button" wire:click="move({{ $asset->id }}, 'up')" class="text-slate-400 hover:text-slate-700" aria-label="Move up">
                                <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M10 5a.75.75 0 0 1 .55.24l4 4.25a.75.75 0 1 1-1.1 1.02L10 6.85l-3.45 3.66a.75.75 0 0 1-1.1-1.02l4-4.25A.75.75 0 0 1 10 5z" clip-rule="evenodd"/></svg>
                            </button>
                            <button type="button" wire:click="move({{ $asset->id }}, 'down')" class="text-slate-400 hover:text-slate-700" aria-label="Move down">
                                <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M10 15a.75.75 0 0 1-.55-.24l-4-4.25a.75.75 0 1 1 1.1-1.02L10 13.15l3.45-3.66a.75.75 0 0 1 1.1 1.02l-4 4.25A.75.75 0 0 1 10 15z" clip-rule="evenodd"/></svg>
                            </button>
                        </div>

                        {{-- Publish toggle --}}
                        <button type="button" wire:click="togglePublished({{ $asset->id }})"
                                class="rounded-md px-2 py-1 text-[11px] font-semibold {{ $asset->published ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-500' }}">
                            {{ $asset->published ? 'Published' : 'Draft' }}
                        </button>

                        {{-- Delete --}}
                        <button type="button" wire:click="deleteAsset({{ $asset->id }})"
                                wire:confirm="Delete this asset? This removes the file permanently."
                                class="rounded-md p-1.5 text-slate-400 hover:bg-rose-50 hover:text-rose-600" aria-label="Delete">
                            <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M8.75 1a1 1 0 0 0-.95.68L7.4 3H4a1 1 0 0 0 0 2h12a1 1 0 1 0 0-2h-3.4l-.4-1.32A1 1 0 0 0 11.25 1h-2.5zM5 6l.7 10.1A2 2 0 0 0 7.7 18h4.6a2 2 0 0 0 2-1.9L15 6H5z" clip-rule="evenodd"/></svg>
                        </button>
                    </li>
                @endforeach
            </ul>
        </section>
    @empty
        <p class="rounded-2xl border border-dashed border-slate-200 bg-slate-50 p-6 text-center text-sm text-slate-400">No learning assets yet. Add one above.</p>
    @endforelse
</div>
