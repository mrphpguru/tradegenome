/* One dark / light choice for TradeGenome, Sentinel and the Truth Lab (owner 14 Dec 2026). The same rule as the
   Laravel pages (resources/views/components/tg/head.blade.php): the cookie tg_theme first (shared by every port of this
   host: Laravel, the 8760 home, the market viewers), then localStorage "tg.theme", dark by default; setting writes both.
   Sentinel's servers put this file inline at the top of <head> of every page (home/server.py with_app, viewer/server.py),
   so the page never flashes the other theme. window.tgTheme = {get, set, apply, toggle}; a change fires the window
   event "tg-theme" (charts recolour) and the document event "tg:theme" (as the Laravel pages do). */
(function () {
  var h = document.documentElement;
  function get() {
    var m = document.cookie.match(/(?:^|; )tg_theme=(light|dark)/), v = m ? m[1] : null;
    if (!v) { try { v = localStorage.getItem("tg.theme"); } catch (e) { /* private mode */ } }
    return v === "light" ? "light" : "dark";
  }
  function show(t) {
    if (h.dataset.theme === t) return;
    h.dataset.theme = t;
    window.dispatchEvent(new CustomEvent("tg-theme", { detail: t }));
    document.dispatchEvent(new CustomEvent("tg:theme", { detail: t }));
  }
  function apply() { show(get()); }
  function set(t) {
    t = t === "light" ? "light" : "dark";
    try { document.cookie = "tg_theme=" + t + "; path=/; max-age=31536000; SameSite=Lax"; } catch (e) { /* no cookies */ }
    try { localStorage.setItem("tg.theme", t); } catch (e) { /* private mode */ }
    show(t);
  }
  var q = new URLSearchParams(location.search).get("theme");  // a link may carry ?theme=light|dark (shot mode, shares)
  if (q === "light" || q === "dark") set(q); else h.dataset.theme = get();
  window.tgTheme = { get: get, set: set, apply: apply, toggle: function () { set(get() === "light" ? "dark" : "light"); } };
  window.addEventListener("pageshow", apply);  // back / forward from the browser cache: the choice made elsewhere since
})();
