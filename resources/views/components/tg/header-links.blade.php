{{-- Back to Sentinel (config/app_map.json) and the theme switch shared with every page of the app (doc 83). --}}
@php($sentinel = config('app_map.services.sentinel'))
@if ($sentinel && ! ($noSentinel ?? false))
    <a id="tg-sentinel" href="{{ $sentinel['path'] }}" data-port="{{ $sentinel['port'] }}"
       aria-label="Sentinel" class="inline-flex items-center gap-1.5 rounded-lg px-2 py-1.5 text-sm font-medium text-slate-600 hover:bg-slate-100 hover:text-slate-900">
        <svg viewBox="0 0 92 92" class="h-4 w-4" aria-hidden="true"><path d="M4 46 Q46 2 88 46 Q46 90 4 46 Z" fill="none" stroke="currentColor" stroke-width="7"/><circle cx="46" cy="46" r="14" fill="currentColor"/></svg>
        <span class="{{ ($label ?? false) ? '' : 'hidden sm:inline' }}">{{ ($label ?? false) ? 'Back to Sentinel' : 'Sentinel' }}</span>
    </a>
@endif
<button type="button" class="tg-theme-btn" id="tg-theme" aria-label="Switch dark or light"></button>
<script>
(() => {
    const a = document.getElementById("tg-sentinel");
    if (a && location.protocol === "http:") a.href = `http://${location.hostname}:${a.dataset.port}/`;  // outside the app: Sentinel on its own port
    const b = document.getElementById("tg-theme");
    const icon = { dark: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M2 12h2M20 12h2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg>',
        light: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"><path d="M19 14.5A7.5 7.5 0 0 1 9.5 5a7.5 7.5 0 1 0 9.5 9.5z"/></svg>' };
    const show = () => { b.innerHTML = icon[document.documentElement.dataset.theme === "light" ? "light" : "dark"]; };
    b.onclick = () => {
        const t = document.documentElement.dataset.theme === "light" ? "dark" : "light";
        document.documentElement.dataset.theme = t;
        try { localStorage.setItem("tg.theme", t); } catch (e) { /* this device only */ }
        show();
    };
    show();
})();
</script>
