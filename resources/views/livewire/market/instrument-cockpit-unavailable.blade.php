{{-- Degraded state for the cockpit: the assembler failed, but the page still renders. The details
     are in laravel.log under 'cockpit-diagnostic' — never shown to the trader. --}}
<div class="mx-auto max-w-3xl px-4 py-10 sm:px-6 lg:px-8">
    <div class="rounded-xl border border-dashed border-gray-300 bg-white px-6 py-10 text-center dark:border-gray-700 dark:bg-gray-900">
        <svg viewBox="0 0 24 24" class="mx-auto h-8 w-8 text-gray-300 dark:text-gray-600" fill="none" aria-hidden="true">
            <path d="M12 9v4m0 4h.01M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"
                  stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>
        <h1 class="mt-3 text-[15px] font-semibold text-gray-900 dark:text-gray-100">
            Cockpit unavailable for {{ $instrument }}
        </h1>
        <p class="mt-1 text-[13px] text-gray-500 dark:text-gray-400">
            This surface could not be assembled. The failure has been recorded for diagnosis.
        </p>
        <p class="mt-4 font-mono text-[11px] text-gray-400 dark:text-gray-600">{{ $reason }}</p>
    </div>
</div>
