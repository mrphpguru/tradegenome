{{-- "Learn this strategy" — admin-authored educational media, grouped by teaching section.
     Uploaded assets lead; the generated SVG diagram still renders below (see the detail blade).
     Images open a keyboard-navigable Alpine lightbox with zoom + prev/next. --}}
@php
    use App\Domain\Validation\Library\Enums\LearningSection;
    use App\Domain\Validation\Library\Enums\MediaType;
    use Illuminate\Support\Js;

    $lightboxImages = collect($learningBySection)
        ->flatten(1)
        ->filter(fn ($a) => $a->type === MediaType::Image)
        ->values();
@endphp

<section
    x-data="{
        images: {{ Js::from($lightboxImages->map(fn ($a) => ['src' => $a->src(), 'alt' => $a->alt ?: ($a->title ?: 'Chart'), 'caption' => $a->caption])) }},
        open: false, i: 0, zoom: false,
        get current() { return this.images[this.i] ?? {}; },
        show(idx) { this.i = idx; this.open = true; this.zoom = false; },
        close() { this.open = false; this.zoom = false; },
        next() { this.i = (this.i + 1) % this.images.length; this.zoom = false; },
        prev() { this.i = (this.i - 1 + this.images.length) % this.images.length; this.zoom = false; },
    }"
    x-on:keydown.window.escape="close()"
    x-on:keydown.window.arrow-right="if (open) next()"
    x-on:keydown.window.arrow-left="if (open) prev()"
    class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm"
>
    <div class="flex items-center gap-2">
        <h2 class="text-sm font-semibold text-slate-900">Learn this strategy</h2>
        <span class="rounded bg-primary-50 px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-primary-600">Examples</span>
    </div>

    @php $imgCursor = 0; @endphp
    <div class="mt-4 space-y-6">
        @foreach ($learningBySection as $sectionValue => $assets)
            @php $section = LearningSection::from($sectionValue); @endphp
            <div>
                <h3 class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">{{ $section->label() }}</h3>

                <div class="mt-2 grid grid-cols-1 gap-3 sm:grid-cols-2">
                    @foreach ($assets as $asset)
                        @switch($asset->type)
                            @case(MediaType::Image)
                                @php $idx = $imgCursor++; @endphp
                                <figure class="overflow-hidden rounded-xl border border-slate-200 bg-slate-50">
                                    <button type="button" @click="show({{ $idx }})" class="block w-full">
                                        <img src="{{ $asset->src() }}" alt="{{ $asset->alt ?: ($asset->title ?: 'Chart example') }}"
                                             loading="lazy"
                                             class="h-44 w-full cursor-zoom-in object-cover transition hover:opacity-90" />
                                    </button>
                                    @if ($asset->title || $asset->caption)
                                        <figcaption class="px-3 py-2">
                                            @if ($asset->title)<p class="text-xs font-semibold text-slate-700">{{ $asset->title }}</p>@endif
                                            @if ($asset->caption)<p class="mt-0.5 text-xs text-slate-500">{{ $asset->caption }}</p>@endif
                                        </figcaption>
                                    @endif
                                </figure>
                                @break

                            @case(MediaType::Youtube)
                                <figure class="overflow-hidden rounded-xl border border-slate-200 bg-slate-50 sm:col-span-2">
                                    <div class="relative w-full" style="padding-top:56.25%">
                                        <iframe src="{{ $asset->youtubeEmbedUrl() }}" title="{{ $asset->title ?: 'Video walkthrough' }}"
                                                loading="lazy" allowfullscreen
                                                class="absolute inset-0 h-full w-full"></iframe>
                                    </div>
                                    @if ($asset->title || $asset->caption)
                                        <figcaption class="px-3 py-2">
                                            @if ($asset->title)<p class="text-xs font-semibold text-slate-700">{{ $asset->title }}</p>@endif
                                            @if ($asset->caption)<p class="mt-0.5 text-xs text-slate-500">{{ $asset->caption }}</p>@endif
                                        </figcaption>
                                    @endif
                                </figure>
                                @break

                            @case(MediaType::Video)
                                <figure class="overflow-hidden rounded-xl border border-slate-200 bg-black sm:col-span-2">
                                    <video controls preload="metadata" class="h-full w-full">
                                        <source src="{{ $asset->src() }}" type="{{ $asset->mime_type ?: 'video/mp4' }}">
                                    </video>
                                    @if ($asset->title || $asset->caption)
                                        <figcaption class="bg-white px-3 py-2">
                                            @if ($asset->title)<p class="text-xs font-semibold text-slate-700">{{ $asset->title }}</p>@endif
                                            @if ($asset->caption)<p class="mt-0.5 text-xs text-slate-500">{{ $asset->caption }}</p>@endif
                                        </figcaption>
                                    @endif
                                </figure>
                                @break

                            @default
                                <a href="{{ $asset->src() }}" target="_blank" rel="noopener"
                                   class="flex items-center gap-3 rounded-xl border border-slate-200 bg-white p-3 hover:border-primary-300 hover:bg-primary-50/40">
                                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-600">
                                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-5 w-5"><path fill-rule="evenodd" d="M10 2a.75.75 0 0 1 .75.75v8.19l2.72-2.72a.75.75 0 1 1 1.06 1.06l-4 4a.75.75 0 0 1-1.06 0l-4-4a.75.75 0 1 1 1.06-1.06l2.72 2.72V2.75A.75.75 0 0 1 10 2zM4 15.25a.75.75 0 0 1 .75.75v.25a.75.75 0 0 0 .75.75h9a.75.75 0 0 0 .75-.75V16a.75.75 0 0 1 1.5 0v.25A2.25 2.25 0 0 1 14.5 18.5h-9A2.25 2.25 0 0 1 3.25 16.25V16a.75.75 0 0 1 .75-.75z" clip-rule="evenodd"/></svg>
                                    </span>
                                    <span class="min-w-0">
                                        <span class="block truncate text-xs font-semibold text-slate-700">{{ $asset->title ?: ($asset->original_name ?: 'Download') }}</span>
                                        <span class="block text-[11px] text-slate-500">{{ $asset->caption ?: trim(strtoupper(pathinfo($asset->original_name ?? '', PATHINFO_EXTENSION)).' · '.($asset->humanSize() ?? ''), ' ·') }}</span>
                                    </span>
                                </a>
                        @endswitch
                    @endforeach
                </div>
            </div>
        @endforeach
    </div>

    {{-- Lightbox overlay --}}
    <div x-cloak x-show="open" x-transition.opacity
         class="fixed inset-0 z-50 flex items-center justify-center bg-black/80 p-4"
         @click.self="close()">
        <button type="button" @click="close()" class="absolute right-4 top-4 rounded-full bg-white/10 p-2 text-white hover:bg-white/20" aria-label="Close">
            <svg viewBox="0 0 20 20" fill="currentColor" class="h-5 w-5"><path d="M6.28 5.22a.75.75 0 0 0-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 1 0 1.06 1.06L10 11.06l3.72 3.72a.75.75 0 1 0 1.06-1.06L11.06 10l3.72-3.72a.75.75 0 0 0-1.06-1.06L10 8.94 6.28 5.22z"/></svg>
        </button>
        <button type="button" x-show="images.length > 1" @click="prev()" class="absolute left-4 rounded-full bg-white/10 p-2 text-white hover:bg-white/20" aria-label="Previous">
            <svg viewBox="0 0 20 20" fill="currentColor" class="h-6 w-6"><path fill-rule="evenodd" d="M12.79 5.23a.75.75 0 0 1 0 1.06L9.06 10l3.73 3.71a.75.75 0 1 1-1.06 1.06l-4.25-4.24a.75.75 0 0 1 0-1.06l4.25-4.24a.75.75 0 0 1 1.06 0z" clip-rule="evenodd"/></svg>
        </button>
        <button type="button" x-show="images.length > 1" @click="next()" class="absolute right-4 rounded-full bg-white/10 p-2 text-white hover:bg-white/20" aria-label="Next">
            <svg viewBox="0 0 20 20" fill="currentColor" class="h-6 w-6"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 0 1 0-1.06L10.94 10 7.21 6.29a.75.75 0 1 1 1.06-1.06l4.25 4.24a.75.75 0 0 1 0 1.06l-4.25 4.24a.75.75 0 0 1-1.06 0z" clip-rule="evenodd"/></svg>
        </button>
        <figure class="flex max-h-full max-w-5xl flex-col items-center">
            <img :src="current?.src" :alt="current?.alt" @click="zoom = !zoom"
                 :class="zoom ? 'cursor-zoom-out scale-150' : 'cursor-zoom-in'"
                 class="max-h-[80vh] max-w-full rounded-lg object-contain transition-transform" x-ref="lbImg" />
            <figcaption x-show="current?.caption" x-text="current?.caption" class="mt-3 text-center text-sm text-white/80"></figcaption>
        </figure>
    </div>
</section>
