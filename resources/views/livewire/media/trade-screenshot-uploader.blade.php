<div>
    <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
        <header class="flex items-center justify-between border-b border-slate-100 px-6 py-4">
            <div class="flex items-center gap-2">
                <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-primary-50 text-primary-600 ring-1 ring-primary-100">
                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M4 3a2 2 0 00-2 2v10a2 2 0 002 2h12a2 2 0 002-2V5a2 2 0 00-2-2H4zm12 12H4l4-8 3 6 2-4 3 6z" clip-rule="evenodd"/></svg>
                </span>
                <div>
                    <h3 class="text-base font-semibold text-slate-900">Chart screenshots</h3>
                    <p class="text-xs text-slate-500">Visual context for this trade</p>
                </div>
            </div>
            <span class="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-600 tabular-nums">{{ $screenshots->count() }} attached</span>
        </header>

        <div class="space-y-5 px-6 py-5">
            <form wire:submit="save" class="space-y-3">
                <label class="block text-sm font-medium text-slate-700">
                    Upload chart image
                    <span class="ml-1 text-xs font-normal text-slate-400">JPG, PNG, WebP — max 5 MB</span>
                </label>

                <label for="screenshot-upload"
                    class="group flex cursor-pointer flex-col items-center justify-center gap-2 rounded-xl border-2 border-dashed border-slate-300 bg-slate-50/40 px-4 py-6 text-center transition hover:border-primary-400 hover:bg-primary-50/30">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" class="h-8 w-8 text-slate-400 group-hover:text-primary-500">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M7.5 7.5l4.5-4.5m0 0l4.5 4.5M12 3v13.5m0 0l-4.5-4.5m4.5 4.5l4.5-4.5M3 17.25v.5A2.25 2.25 0 005.25 20h13.5A2.25 2.25 0 0021 17.75v-.5"/>
                    </svg>
                    <span class="text-sm font-semibold text-slate-700">
                        @if ($upload)
                            {{ $upload->getClientOriginalName() }}
                        @else
                            Choose an image, or drag &amp; drop
                        @endif
                    </span>
                    <span class="text-xs text-slate-500">PNG / JPG / WebP up to 5 MB</span>
                    <input id="screenshot-upload" type="file" wire:model="upload" accept="image/jpeg,image/png,image/webp" class="sr-only">
                </label>
                @error('upload') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror

                <input type="text" wire:model="caption" maxlength="255"
                    placeholder="Caption (optional) — entry zone, breakout level…"
                    class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-900 placeholder:text-slate-400 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('caption') border-rose-400 @enderror">
                @error('caption') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror

                <button type="submit" wire:loading.attr="disabled" wire:target="save,upload" @disabled(! $upload)
                    class="inline-flex items-center gap-2 rounded-xl bg-primary-600 px-4 py-2 text-sm font-semibold text-white shadow-sm shadow-primary-600/20 transition hover:bg-primary-700 disabled:cursor-not-allowed disabled:opacity-50">
                    <span wire:loading.remove wire:target="save,upload">Upload</span>
                    <span wire:loading wire:target="save,upload" class="inline-flex items-center gap-2">
                        <svg class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                            <path class="opacity-90" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"></path>
                        </svg>
                        Uploading…
                    </span>
                </button>
            </form>

            @if ($screenshots->isEmpty())
                <div class="rounded-xl border border-dashed border-slate-200 bg-slate-50/40 px-6 py-8 text-center">
                    <p class="text-sm text-slate-500">No screenshots yet — attach chart images to capture visual context.</p>
                </div>
            @else
                @php
                    $imagesJs = $screenshots->map(fn ($s) => [
                        'url'     => $s->url(),
                        'caption' => $s->caption,
                        'name'    => $s->original_name,
                        'date'    => $s->created_at->format('M j, Y · H:i'),
                    ])->values()->all();
                @endphp

                <div x-data='lightboxData(@json($imagesJs))'
                     x-on:keydown.window.escape="close()"
                     x-on:keydown.window.arrow-left="prev()"
                     x-on:keydown.window.arrow-right="next()"
                     wire:ignore.self>

                    <div class="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-4">
                        @foreach ($screenshots as $i => $screenshot)
                            <figure class="group overflow-hidden rounded-xl border border-slate-200 bg-slate-50">
                                <button type="button" x-on:click.prevent="open({{ $i }})" class="block aspect-video w-full overflow-hidden">
                                    <img src="{{ $screenshot->url() }}"
                                         alt="{{ $screenshot->original_name }}"
                                         loading="lazy"
                                         class="h-full w-full object-cover transition group-hover:scale-105">
                                </button>
                                <figcaption class="flex items-center gap-2 border-t border-slate-200 bg-white px-3 py-2">
                                    <span class="flex-1 truncate text-xs text-slate-600">{{ $screenshot->caption ?: $screenshot->original_name }}</span>
                                    <button type="button"
                                        wire:click="delete({{ $screenshot->id }})"
                                        wire:confirm="Delete this screenshot?"
                                        class="rounded-md p-1 text-slate-400 hover:bg-rose-50 hover:text-rose-600"
                                        title="Delete">
                                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-3.5 w-3.5"><path fill-rule="evenodd" d="M9 2a1 1 0 00-.894.553L7.382 4H4a1 1 0 000 2v10a2 2 0 002 2h8a2 2 0 002-2V6a1 1 0 100-2h-3.382l-.724-1.447A1 1 0 0011 2H9zM7 8a1 1 0 012 0v6a1 1 0 11-2 0V8zm5-1a1 1 0 00-1 1v6a1 1 0 102 0V8a1 1 0 00-1-1z" clip-rule="evenodd"/></svg>
                                    </button>
                                </figcaption>
                            </figure>
                        @endforeach
                    </div>

                    {{-- Lightbox --}}
                    <div x-show="isOpen" x-cloak
                         x-on:click.self="close()"
                         class="fixed inset-0 z-50 flex flex-col bg-slate-950/90 backdrop-blur">
                        <div class="flex items-center justify-between gap-3 border-b border-white/10 px-5 py-4 text-white">
                            <span class="text-sm font-medium tabular-nums" x-text="`${index + 1} / ${images.length}`"></span>
                            <button type="button" x-on:click="close()" class="rounded-lg p-2 text-white/70 hover:bg-white/10 hover:text-white" title="Close (Esc)">
                                <svg viewBox="0 0 20 20" fill="currentColor" class="h-5 w-5"><path fill-rule="evenodd" d="M4.293 4.293a1 1 0 011.414 0L10 8.586l4.293-4.293a1 1 0 111.414 1.414L11.414 10l4.293 4.293a1 1 0 01-1.414 1.414L10 11.414l-4.293 4.293a1 1 0 01-1.414-1.414L8.586 10 4.293 5.707a1 1 0 010-1.414z" clip-rule="evenodd"/></svg>
                            </button>
                        </div>
                        <div class="relative flex flex-1 items-center justify-center p-4" x-on:click.self="close()">
                            <button type="button" x-on:click.stop="prev()" :disabled="index === 0"
                                class="absolute left-3 z-10 rounded-full bg-white/10 p-2.5 text-white backdrop-blur transition hover:bg-white/20 disabled:opacity-30" title="Previous">
                                <svg viewBox="0 0 20 20" fill="currentColor" class="h-5 w-5"><path fill-rule="evenodd" d="M12.707 5.293a1 1 0 010 1.414L9.414 10l3.293 3.293a1 1 0 01-1.414 1.414l-4-4a1 1 0 010-1.414l4-4a1 1 0 011.414 0z" clip-rule="evenodd"/></svg>
                            </button>
                            <img :src="images[index]?.url" :alt="images[index]?.name" class="max-h-full max-w-full rounded-lg shadow-2xl">
                            <button type="button" x-on:click.stop="next()" :disabled="index === images.length - 1"
                                class="absolute right-3 z-10 rounded-full bg-white/10 p-2.5 text-white backdrop-blur transition hover:bg-white/20 disabled:opacity-30" title="Next">
                                <svg viewBox="0 0 20 20" fill="currentColor" class="h-5 w-5"><path fill-rule="evenodd" d="M7.293 14.707a1 1 0 010-1.414L10.586 10 7.293 6.707a1 1 0 011.414-1.414l4 4a1 1 0 010 1.414l-4 4a1 1 0 01-1.414 0z" clip-rule="evenodd"/></svg>
                            </button>
                        </div>
                        <div class="border-t border-white/10 px-5 py-3 text-sm text-white/80">
                            <span x-text="images[index]?.caption || images[index]?.name"></span>
                            <span class="ml-2 font-mono text-xs text-white/50 tabular-nums" x-text="images[index]?.date"></span>
                        </div>
                    </div>
                </div>

                <script>
                    if (typeof window.lightboxData === 'undefined') {
                        window.lightboxData = function (initial) {
                            return {
                                images: initial,
                                index: 0,
                                isOpen: false,
                                open(i) { this.index = i; this.isOpen = true; document.body.style.overflow = 'hidden'; },
                                close() { this.isOpen = false; document.body.style.overflow = ''; },
                                prev() { if (this.isOpen && this.index > 0) this.index--; },
                                next() { if (this.isOpen && this.index < this.images.length - 1) this.index++; },
                            };
                        };
                    }
                </script>
            @endif
        </div>
    </section>
</div>
