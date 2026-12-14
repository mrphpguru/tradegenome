{{-- The app design (doc 83) in the journal: the same fonts and per-device dark / light choice as Sentinel (dark by default). --}}
{{-- One dark / light choice for TradeGenome, Sentinel and the Truth Lab (owner 14 Dec 2026): the cookie tg_theme is shared
     by every port of a host (Laravel, Sentinel :8760, the viewers); localStorage "tg.theme" is the older per-origin copy.
     Livewire's wire:navigate swaps the page without this script, so the choice is applied again on every swap. --}}
<script>
(function () {
    var h = document.documentElement;
    function get() {
        var m = document.cookie.match(/(?:^|; )tg_theme=(light|dark)/), v = m ? m[1] : null;
        if (!v) { try { v = localStorage.getItem("tg.theme"); } catch (e) { /* private mode */ } }
        return v === "light" ? "light" : "dark";
    }
    function apply() { h.dataset.theme = get(); }
    function set(t) {
        t = t === "light" ? "light" : "dark";
        document.cookie = "tg_theme=" + t + "; path=/; max-age=31536000; SameSite=Lax";
        try { localStorage.setItem("tg.theme", t); } catch (e) { /* private mode */ }
        h.dataset.theme = t;
        document.dispatchEvent(new CustomEvent("tg:theme", { detail: t }));
    }
    window.tgTheme = { get: get, set: set, apply: apply, toggle: function () { set(get() === "light" ? "dark" : "light"); } };
    apply();
    document.addEventListener("livewire:navigating", function (e) { if (e.detail && e.detail.onSwap) e.detail.onSwap(apply); });
    document.addEventListener("livewire:navigated", apply);
    window.addEventListener("pageshow", apply);
})();
</script>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Geist:wght@400;500;600;700&family=Geist+Mono:wght@400;500;600&display=swap">
<link rel="stylesheet" href="{{ asset('css/tg-journal.css') }}">
