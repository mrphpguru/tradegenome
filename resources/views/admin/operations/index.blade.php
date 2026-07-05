<x-app-layout>
    @php
        // Full static class strings per risk (dynamic `bg-{{$c}}-50` would be purged by Tailwind).
        $riskClasses = [
            'destructive' => 'bg-red-50 text-red-700 ring-red-600/20 dark:bg-red-500/10 dark:text-red-300',
            'session'     => 'bg-purple-50 text-purple-700 ring-purple-600/20 dark:bg-purple-500/10 dark:text-purple-300',
            'heavy'       => 'bg-amber-50 text-amber-700 ring-amber-600/20 dark:bg-amber-500/10 dark:text-amber-300',
            'write'       => 'bg-blue-50 text-blue-700 ring-blue-600/20 dark:bg-blue-500/10 dark:text-blue-300',
            'read'        => 'bg-green-50 text-green-700 ring-green-600/20 dark:bg-green-500/10 dark:text-green-300',
        ];
        $badge = fn ($risk) => 'inline-flex items-center rounded-md px-2 py-0.5 text-xs font-medium ring-1 ring-inset '.($riskClasses[$risk] ?? $riskClasses['write']);
    @endphp

    <div class="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8">
        <div class="mb-6">
            <h1 class="text-xl font-semibold text-gray-900 dark:text-gray-100">Operations</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                Every project command — what it does, whether it's scheduled, and what running it costs.
                {{ $commandCount }} commands · {{ $schedule->count() }} scheduled.
            </p>
            {{-- Risk legend --}}
            <div class="mt-3 flex flex-wrap gap-2">
                @foreach ($risks as $id => [$label, $color])
                    <span class="{{ $badge($id) }}">{{ $label }}</span>
                @endforeach
            </div>
        </div>

        {{-- Scheduler --}}
        <section class="mb-8">
            <h2 class="mb-2 text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Scheduler ({{ $schedule->count() }})</h2>
            <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">
                <table class="min-w-full divide-y divide-gray-200 text-sm dark:divide-gray-700">
                    <thead class="bg-gray-50 dark:bg-gray-800/50">
                        <tr class="text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">
                            <th class="px-3 py-2">Command</th>
                            <th class="px-3 py-2">Cron</th>
                            <th class="px-3 py-2">Next run</th>
                            <th class="px-3 py-2">Timezone</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                        @forelse ($schedule as $s)
                            <tr>
                                <td class="whitespace-nowrap px-3 py-2 font-mono text-xs text-gray-900 dark:text-gray-100">{{ $s['command'] ?? $s['summary'] }}</td>
                                <td class="whitespace-nowrap px-3 py-2 font-mono text-xs text-gray-500 dark:text-gray-400">{{ $s['cron'] }}</td>
                                <td class="whitespace-nowrap px-3 py-2 text-gray-700 dark:text-gray-300">{{ $s['next'] ?? '—' }}</td>
                                <td class="whitespace-nowrap px-3 py-2 text-gray-500 dark:text-gray-400">{{ $s['timezone'] }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-3 py-3 text-gray-500 dark:text-gray-400">No scheduled commands detected in this context.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        {{-- Commands by group --}}
        @foreach ($groups as $group => $commands)
            <section class="mb-8">
                <h2 class="mb-2 text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ $group }} ({{ $commands->count() }})</h2>
                <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">
                    <table class="min-w-full divide-y divide-gray-200 text-sm dark:divide-gray-700">
                        <thead class="bg-gray-50 dark:bg-gray-800/50">
                            <tr class="text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-400">
                                <th class="px-3 py-2">Command</th>
                                <th class="px-3 py-2">Risk</th>
                                <th class="px-3 py-2">Purpose &amp; what running it does</th>
                                <th class="px-3 py-2">Scheduled</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            @foreach ($commands as $cmd)
                                <tr class="align-top">
                                    <td class="whitespace-nowrap px-3 py-2 font-mono text-xs font-medium text-gray-900 dark:text-gray-100">{{ $cmd['name'] }}</td>
                                    <td class="whitespace-nowrap px-3 py-2"><span class="{{ $badge($cmd['risk']) }}">{{ $risks[$cmd['risk']][0] ?? $cmd['risk'] }}</span></td>
                                    <td class="px-3 py-2">
                                        <div class="text-gray-700 dark:text-gray-300">{{ $cmd['description'] }}</div>
                                        <div class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ $cmd['harm'] }}</div>
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2 text-xs">
                                        @if ($cmd['schedule'])
                                            <span class="font-mono text-gray-700 dark:text-gray-300">{{ $cmd['schedule']['cron'] }}</span>
                                            <div class="text-gray-500 dark:text-gray-400">next: {{ $cmd['schedule']['next'] ?? '—' }}</div>
                                        @else
                                            <span class="text-gray-400 dark:text-gray-500">manual</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endforeach
    </div>
</x-app-layout>
