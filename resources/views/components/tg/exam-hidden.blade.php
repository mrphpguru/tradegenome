{{-- split-guard-1 (owner 1 Jan 2027): today's exam days are hidden from every page until the search's exam or paper scores them. --}}
@props(['hidden' => null])
@if ($hidden)
    <div {{ $attributes->merge(['class' => 'rounded-xl border border-dashed border-slate-300 bg-slate-100 px-4 py-3 text-sm text-slate-600']) }} role="note">
        <b class="font-semibold text-slate-700">Exam days hidden: {{ \Carbon\CarbonImmutable::parse($hidden['from'])->format('j M') }} – {{ \Carbon\CarbonImmutable::parse($hidden['to'])->format('j M Y') }}</b>.
        {{ $hidden['trades'] }} {{ \Illuminate\Support\Str::plural('trade', $hidden['trades']) }} on those days {{ $hidden['trades'] === 1 ? 'is' : 'are' }} kept back, so the numbers and charts here cover the learning days only.
        They show once Find a better version has scored its exam on them, or the strategy goes on paper.
    </div>
@endif
