{{-- "Learn this strategy" — the combined media hub. A big featured stage shows one item at a time
     (the generated setup diagram by default); a thumbnail strip below switches the featured item;
     clicking the featured view opens a full-screen popup with prev/next, zoom, keyboard nav and its
     own strip. Scales to any number of assets. Expects $learningBySection, $diagram, $diagramType,
     $strategy, $levelColor. --}}
@php
    use App\Domain\Validation\Library\Enums\MediaType;
    use Illuminate\Support\Str;

    $assets = collect($learningBySection)->flatten(1)->values();
    $items = collect();
    if (! empty($diagram)) {
        $items->push(['kind' => 'diagram']);
    }
    foreach ($assets as $a) {
        $items->push(['kind' => 'asset', 'asset' => $a]);
    }
    $count = $items->count();
@endphp

<section
    x-data="{
        i: 0, isOpen: false, zoom: false, count: {{ $count }},
        open(idx) { this.i = idx; this.isOpen = true; this.zoom = false; document.body.style.overflow = 'hidden'; },
        close() { this.isOpen = false; this.zoom = false; document.body.style.overflow = ''; },
        next() { this.i = (this.i + 1) % this.count; this.zoom = false; },
        prev() { this.i = (this.i - 1 + this.count) % this.count; this.zoom = false; },
        go(idx) { this.i = idx; this.zoom = false; },
    }"
    x-on:keydown.window.escape="close()"
    x-on:keydown.window.arrow-right="if (isOpen) next()"
    x-on:keydown.window.arrow-left="if (isOpen) prev()"
    class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm"
>
    <div class="flex items-center justify-between gap-2">
        <div class="flex items-center gap-2">
            <h2 class="text-sm font-semibold text-slate-900">Learn this strategy</h2>
            <span class="rounded bg-primary-50 px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-primary-600">{{ $count }} {{ Str::plural('item', $count) }}</span>
        </div>
        <span class="hidden text-[11px] text-slate-400 sm:block">Click the preview to expand</span>
    </div>

    {{-- ============ Featured stage (big) ============ --}}
    <div class="relative mt-4 rounded-xl border border-slate-200 bg-slate-50">
        <button type="button" @click="open(i)" class="absolute right-2 top-2 z-10 rounded-md bg-white/85 p-1.5 text-slate-500 shadow-sm hover:text-primary-600" aria-label="Expand to full screen">
            <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path d="M3 3h6v2H5v4H3V3zm14 0v6h-2V5h-4V3h6zM3 17v-6h2v4h4v2H3zm14 0h-6v-2h4v-4h2v6z"/></svg>
        </button>

        <div class="flex min-h-[240px] items-center justify-center p-4 sm:min-h-[340px]">
            @foreach ($items as $item)
                @php $idx = $loop->index; @endphp
                <div x-show="i === {{ $idx }}" class="w-full">
                    @if ($item['kind'] === 'diagram')
                        <div class="mx-auto max-w-2xl">@include('livewire.library.partials.setup-diagram-svg')</div>
                        <p class="mt-2 text-center text-[11px] text-slate-400">Illustrative — an idealized example to show the shape of the setup, not a real trade.</p>
                    @else
                        @php $asset = $item['asset']; @endphp
                        @switch($asset->type)
                            @case(MediaType::Image)
                                <img src="{{ $asset->src() }}" @click="open(i)" alt="{{ $asset->alt ?: ($asset->title ?: 'Chart') }}"
                                     class="mx-auto max-h-[440px] max-w-full cursor-zoom-in rounded-lg object-contain" />
                                @break
                            @case(MediaType::Youtube)
                                <div class="mx-auto w-full max-w-3xl">
                                    <div class="relative w-full" style="padding-top:56.25%">
                                        <iframe :src="i === {{ $idx }} ? '{{ $asset->youtubeEmbedUrl() }}' : ''" title="{{ $asset->title ?: 'Video' }}" allowfullscreen class="absolute inset-0 h-full w-full rounded-lg"></iframe>
                                    </div>
                                </div>
                                @break
                            @case(MediaType::Video)
                                <video controls preload="none" class="mx-auto max-h-[440px] max-w-full rounded-lg bg-black">
                                    <source src="{{ $asset->src() }}" type="{{ $asset->mime_type ?: 'video/mp4' }}">
                                </video>
                                @break
                            @default
                                <a href="{{ $asset->src() }}" target="_blank" rel="noopener" class="mx-auto flex max-w-md items-center gap-3 rounded-xl border border-slate-200 bg-white px-5 py-4 hover:border-primary-300">
                                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-7 w-7 text-primary-600"><path fill-rule="evenodd" d="M4 4a2 2 0 0 1 2-2h5.586A2 2 0 0 1 13 2.586L16.414 6A2 2 0 0 1 17 7.414V16a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V4zm7 0v3a1 1 0 0 0 1 1h3l-4-4z" clip-rule="evenodd"/></svg>
                                    <span>
                                        <span class="block text-sm font-semibold text-slate-700">{{ $asset->title ?: ($asset->original_name ?: 'Download') }}</span>
                                        <span class="block text-xs text-slate-500">Open / download{{ $asset->humanSize() ? ' · '.$asset->humanSize() : '' }}</span>
                                    </span>
                                </a>
                        @endswitch
                        @if ($asset->title || $asset->caption)
                            <div class="mt-2 text-center">
                                @if ($asset->title)<p class="text-sm font-semibold text-slate-800">{{ $asset->title }}</p>@endif
                                @if ($asset->caption)<p class="mt-0.5 text-xs text-slate-500">{{ $asset->caption }}</p>@endif
                            </div>
                        @endif
                    @endif
                </div>
            @endforeach
        </div>
    </div>

    {{-- ============ Thumbnail strip (bottom) ============ --}}
    @if ($count > 1)
        <div class="mt-3 flex gap-2 overflow-x-auto pb-1">
            @foreach ($items as $item)
                @php $idx = $loop->index; @endphp
                <button type="button" @click="go({{ $idx }})"
                        :class="i === {{ $idx }} ? 'ring-2 ring-primary-500' : 'border border-slate-200 opacity-80 hover:opacity-100'"
                        class="relative h-14 w-20 shrink-0 overflow-hidden rounded-md bg-slate-100 focus:outline-none">
                    @if ($item['kind'] === 'diagram')
                        <div class="flex h-full w-full items-center justify-center overflow-hidden bg-white p-0.5">
                            <div class="w-full [&_svg]:mt-0">@include('livewire.library.partials.setup-diagram-svg')</div>
                        </div>
                        <span class="absolute left-1 top-1 rounded bg-slate-900/70 px-1 py-px text-[8px] font-semibold uppercase text-white">Setup</span>
                    @else
                        @php $asset = $item['asset']; @endphp
                        @if ($asset->type === MediaType::Image)
                            <img src="{{ $asset->src() }}" alt="" loading="lazy" class="h-full w-full object-cover" />
                        @elseif ($asset->type === MediaType::Youtube && $asset->youtubeThumbnailUrl())
                            <img src="{{ $asset->youtubeThumbnailUrl() }}" alt="" loading="lazy" class="h-full w-full object-cover" />
                            <span class="absolute inset-0 flex items-center justify-center"><span class="flex h-5 w-5 items-center justify-center rounded-full bg-black/60 text-white"><svg viewBox="0 0 20 20" fill="currentColor" class="h-3 w-3"><path d="M6 4.5v11l9-5.5-9-5.5z"/></svg></span></span>
                        @elseif ($asset->type === MediaType::Video)
                            <div class="flex h-full w-full items-center justify-center bg-slate-800"><span class="flex h-5 w-5 items-center justify-center rounded-full bg-black/60 text-white"><svg viewBox="0 0 20 20" fill="currentColor" class="h-3 w-3"><path d="M6 4.5v11l9-5.5-9-5.5z"/></svg></span></div>
                        @else
                            <div class="flex h-full w-full items-center justify-center bg-primary-50 text-[8px] font-semibold uppercase text-primary-600">{{ pathinfo($asset->original_name ?? '', PATHINFO_EXTENSION) ?: 'File' }}</div>
                        @endif
                    @endif
                </button>
            @endforeach
        </div>
    @endif

    {{-- ============ Full-screen popup viewer ============ --}}
    <div x-cloak x-show="isOpen" x-transition.opacity class="fixed inset-0 z-50 flex flex-col bg-black/90">
        {{-- Top bar --}}
        <div class="flex items-center justify-between px-4 py-3 text-white/80">
            <span class="text-xs tabular-nums" x-text="(i + 1) + ' / ' + count"></span>
            <button type="button" @click="close()" class="rounded-full bg-white/10 p-2 hover:bg-white/20" aria-label="Close">
                <svg viewBox="0 0 20 20" fill="currentColor" class="h-5 w-5"><path d="M6.28 5.22a.75.75 0 0 0-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 1 0 1.06 1.06L10 11.06l3.72 3.72a.75.75 0 1 0 1.06-1.06L11.06 10l3.72-3.72a.75.75 0 0 0-1.06-1.06L10 8.94 6.28 5.22z"/></svg>
            </button>
        </div>

        {{-- Stage --}}
        <div class="relative flex flex-1 items-center justify-center overflow-hidden px-4" @click.self="close()">
            <button type="button" x-show="count > 1" @click="prev()" class="absolute left-3 z-10 rounded-full bg-white/10 p-2 text-white hover:bg-white/20" aria-label="Previous">
                <svg viewBox="0 0 20 20" fill="currentColor" class="h-6 w-6"><path fill-rule="evenodd" d="M12.79 5.23a.75.75 0 0 1 0 1.06L9.06 10l3.73 3.71a.75.75 0 1 1-1.06 1.06l-4.25-4.24a.75.75 0 0 1 0-1.06l4.25-4.24a.75.75 0 0 1 1.06 0z" clip-rule="evenodd"/></svg>
            </button>

            @foreach ($items as $item)
                @php $idx = $loop->index; @endphp
                <div x-show="i === {{ $idx }}" class="flex max-h-full w-full max-w-5xl flex-col items-center">
                    @if ($item['kind'] === 'diagram')
                        <div class="max-h-[72vh] w-full max-w-3xl overflow-auto rounded-xl bg-white p-5">
                            @include('livewire.library.partials.setup-diagram-svg')
                        </div>
                        <p class="mt-3 text-center text-sm text-white/70">Illustrative — an idealized example to show the shape of the setup, not a real trade.</p>
                    @else
                        @php $asset = $item['asset']; @endphp
                        @switch($asset->type)
                            @case(MediaType::Image)
                                <img src="{{ $asset->src() }}" alt="{{ $asset->alt ?: ($asset->title ?: 'Chart') }}"
                                     @click="zoom = !zoom" :class="zoom ? 'scale-150 cursor-zoom-out' : 'cursor-zoom-in'"
                                     class="max-h-[72vh] max-w-full rounded-lg object-contain transition-transform" />
                                @break
                            @case(MediaType::Youtube)
                                <div class="w-full max-w-4xl">
                                    <div class="relative w-full" style="padding-top:56.25%">
                                        <iframe :src="isOpen && i === {{ $idx }} ? '{{ $asset->youtubeEmbedUrl() }}' : ''" title="{{ $asset->title ?: 'Video' }}" allowfullscreen class="absolute inset-0 h-full w-full rounded-lg"></iframe>
                                    </div>
                                </div>
                                @break
                            @case(MediaType::Video)
                                <video controls preload="none" class="max-h-[72vh] max-w-full rounded-lg bg-black">
                                    <source src="{{ $asset->src() }}" type="{{ $asset->mime_type ?: 'video/mp4' }}">
                                </video>
                                @break
                            @default
                                <a href="{{ $asset->src() }}" target="_blank" rel="noopener" class="flex items-center gap-3 rounded-xl bg-white px-5 py-4 text-slate-700 hover:bg-slate-50">
                                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-7 w-7 text-primary-600"><path fill-rule="evenodd" d="M4 4a2 2 0 0 1 2-2h5.586A2 2 0 0 1 13 2.586L16.414 6A2 2 0 0 1 17 7.414V16a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V4zm7 0v3a1 1 0 0 0 1 1h3l-4-4z" clip-rule="evenodd"/></svg>
                                    <span>
                                        <span class="block text-sm font-semibold">{{ $asset->title ?: ($asset->original_name ?: 'Download') }}</span>
                                        <span class="block text-xs text-slate-500">Open / download{{ $asset->humanSize() ? ' · '.$asset->humanSize() : '' }}</span>
                                    </span>
                                </a>
                        @endswitch

                        @if ($asset->title || $asset->caption)
                            <div class="mt-3 max-w-2xl text-center">
                                @if ($asset->title)<p class="text-sm font-semibold text-white">{{ $asset->title }}</p>@endif
                                @if ($asset->caption)<p class="mt-0.5 text-sm text-white/70">{{ $asset->caption }}</p>@endif
                            </div>
                        @endif
                    @endif
                </div>
            @endforeach

            <button type="button" x-show="count > 1" @click="next()" class="absolute right-3 z-10 rounded-full bg-white/10 p-2 text-white hover:bg-white/20" aria-label="Next">
                <svg viewBox="0 0 20 20" fill="currentColor" class="h-6 w-6"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 0 1 0-1.06L10.94 10 7.21 6.29a.75.75 0 1 1 1.06-1.06l4.25 4.24a.75.75 0 0 1 0 1.06l-4.25 4.24a.75.75 0 0 1-1.06 0z" clip-rule="evenodd"/></svg>
            </button>
        </div>

        {{-- Thumbnail strip --}}
        <div x-show="count > 1" class="flex items-center gap-2 overflow-x-auto px-4 py-3">
            @foreach ($items as $item)
                @php $idx = $loop->index; @endphp
                <button type="button" @click="go({{ $idx }})" :class="i === {{ $idx }} ? 'ring-2 ring-white' : 'opacity-50 hover:opacity-90'"
                        class="relative h-12 w-16 shrink-0 overflow-hidden rounded-md bg-slate-700">
                    @if ($item['kind'] === 'diagram')
                        <div class="flex h-full w-full items-center justify-center bg-white text-[8px] font-semibold uppercase text-slate-500">Setup</div>
                    @else
                        @php $asset = $item['asset']; @endphp
                        @if ($asset->type === MediaType::Image)
                            <img src="{{ $asset->src() }}" alt="" loading="lazy" class="h-full w-full object-cover" />
                        @elseif ($asset->type === MediaType::Youtube && $asset->youtubeThumbnailUrl())
                            <img src="{{ $asset->youtubeThumbnailUrl() }}" alt="" loading="lazy" class="h-full w-full object-cover" />
                        @else
                            <div class="flex h-full w-full items-center justify-center text-[8px] font-semibold uppercase text-white/80">{{ $asset->type->value }}</div>
                        @endif
                    @endif
                </button>
            @endforeach
        </div>
    </div>
</section>
