@php
    $card = 'overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm';
    $btn = 'inline-flex min-h-9 items-center rounded-xl border border-slate-200 bg-white px-3 py-1.5 text-sm font-medium text-slate-700 transition hover:bg-slate-50';
    $btnMain = 'inline-flex min-h-9 items-center rounded-xl bg-primary-600 px-3 py-1.5 text-sm font-medium text-white shadow-sm transition hover:bg-primary-700';
    $day = static fn ($ms, $f) => \Illuminate\Support\Carbon::createFromTimestampMs($ms)->timezone('Asia/Kolkata')->format($f);
@endphp

<div class="space-y-6">
    <div>
        <p class="text-xs font-semibold uppercase tracking-[0.18em] text-primary-600">Strategy Lab</p>
        <h1 class="mt-1 text-2xl font-semibold tracking-tight text-slate-900 sm:text-3xl">Weekly post</h1>
        <p class="mt-1 max-w-xl text-sm text-slate-500">This week's Truth Lab summary, ready to copy into a post. Nothing is sent from here.</p>
    </div>

    @forelse ($posts as $p)
        @php($link = static fn (string $src) => isset($p['link_path']) ? url($p['link_path']).'?utm_source='.$src.'&utm_campaign=weekly-'.$p['week'] : '')
        @php($words = trim($p['words'] ?? ''))
        @php($text = trim($words."\n".$link('telegram')))
        @php($variants = ['Telegram' => $text, 'WhatsApp' => trim($words."\n".$link('whatsapp')), 'X' => trim(\Illuminate\Support\Str::limit(strtok($words, "\n") ?: '', 240)."\n".$link('x'))])
        @php($pic = route('publiclab.weekly', ['week' => $p['week']]))
        <section class="{{ $card }}" wire:key="wk{{ $p['week'] }}">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 bg-slate-50/50 px-5 py-4">
                <div>
                    <h2 class="text-sm font-semibold text-slate-900">Week {{ $p['week'] }}</h2>
                    @isset($p['from_ms'], $p['to_ms'])
                        <p class="text-xs text-slate-500">{{ $day($p['from_ms'], 'j M') }} to {{ $day($p['to_ms'], 'j M Y') }}</p>
                    @endisset
                </div>
                <div class="flex flex-wrap gap-2">
                    @foreach ($variants as $name => $v)
                        <button type="button" class="{{ $loop->first ? $btnMain : $btn }}" x-data x-on:click="navigator.clipboard.writeText(@js($v)); $el.textContent = 'Copied for {{ $name }}'">Copy for {{ $name }}</button>
                    @endforeach
                    @if ($p['image'])<a class="{{ $btn }}" href="{{ $pic }}" download="lab-{{ $p['week'] }}.jpg">Download picture</a>@endif
                </div>
            </div>
            <div class="grid gap-5 p-5 lg:grid-cols-2">
                @if ($p['image'])
                    <a href="{{ $pic }}" target="_blank" rel="noopener" class="block"><img class="w-full rounded-xl border border-slate-200" src="{{ $pic }}" alt="Weekly picture {{ $p['week'] }}" loading="lazy"></a>
                @endif
                <div class="space-y-4">
                    <pre class="whitespace-pre-wrap rounded-xl border border-slate-200 bg-slate-50 p-4 font-sans text-sm text-slate-700">{{ $text }}</pre>
                    @if (! empty($p['tested']))
                        <div>
                            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Tested this week</p>
                            <ul class="mt-2 divide-y divide-slate-100 rounded-xl border border-slate-200">
                                @foreach ($p['tested'] as $t)
                                    <li class="flex flex-wrap items-center justify-between gap-2 px-4 py-2.5 text-sm">
                                        <span class="font-medium text-slate-900">{{ $t['name'] ?? $t['id'] }} <span class="font-normal text-slate-500">· {{ $t['market_name'] ?? $t['market'] }}</span></span>
                                        @if (! empty($t['badge']))<span class="inline-flex items-center rounded-md bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700">{{ $t['badge'] }}</span>@endif
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                </div>
            </div>
        </section>
    @empty
        <section class="{{ $card }}">
            <x-empty-state title="No weekly post yet" description="The T40 publisher writes one each week with publiclab weekly." />
        </section>
    @endforelse
</div>
