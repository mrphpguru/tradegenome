// One app (owner 19 Nov 2026): every Sentinel page works both inside the app (one address, each service under its
// path, e.g. /s/gold/) and on its own local port. APP_MAP is served with this file from config/app_map.json
// (bots/tradegenome_sentinel/appmap.py); nothing here knows a host or a port.
//   AppLinks.at(port, rest)  the address of another page: its app path inside the app, its port outside it
//   AppLinks.rehost(url)     a server-made link to a local port (http://127.0.0.1:<port>/…) for this browser
//   AppLinks.inApp / base    on an app path / the page's own folder ("/s/gold"), "" on a port
// Inside the app, fetch("/api/…") and <a href="/…"> go to the page's own folder, not to the site root.
const AppLinks = (() => {
  const svc = APP_MAP.services, here = location.pathname;
  const own = svc.filter((s) => s.path !== "/").sort((a, b) => b.path.length - a.path.length)
    .find((s) => here === s.path.replace(/\/$/, "") || here.startsWith(s.path));
  const inApp = !!own;
  if (inApp && here === own.path.replace(/\/$/, "")) location.replace(own.path + location.search + location.hash);  // /s/gold → /s/gold/
  const base = inApp ? own.path.replace(/\/$/, "") : "";
  const origin = `${location.protocol}//${location.hostname}`;
  const byPort = (port) => svc.find((s) => String(s.port) === String(port));
  const at = (port, rest = "/") => {
    const s = byPort(port), r = String(rest || "/");
    if (inApp && s) return origin + s.path + r.replace(/^\//, "");
    return `${origin}:${port}${r.startsWith("/") ? r : "/" + r}`;
  };
  const rehost = (url) => {
    try {
      const u = new URL(url, location.href);
      const port = u.port || (u.hostname === APP_MAP.local_host ? "80" : "");  // URL drops ":80", the journal's port
      return port ? at(port, u.pathname + u.search + u.hash) : u.href;
    } catch { return null; }
  };
  if (base) {
    const f = window.fetch.bind(window);
    window.fetch = (u, o) => f(typeof u === "string" && u[0] === "/" && u[1] !== "/" ? base + u : u, o);
    document.addEventListener("click", (e) => {  // <a href="/…"> made by any page script: into this page's folder
      const a = e.target.closest && e.target.closest("a[href^='/']:not([href^='//'])");
      if (!a || a.dataset.appfixed) return;
      a.setAttribute("href", base + a.getAttribute("href")); a.dataset.appfixed = "1";
    }, true);
  }
  const start = svc.find((s) => s.id === APP_MAP.start);
  if (inApp && start && !document.querySelector("link[rel=manifest]")) {  // installable from every page of the app
    const l = document.createElement("link"); l.rel = "manifest"; l.href = start.path + "manifest.webmanifest";
    document.head.appendChild(l);
  }
  const home = (rest = "/") => at(start.port, rest);
  const loader = document.createElement("script");  // the one waiting screen (tgloader.js), from the home page's folder on every page
  loader.src = home("/tgloader.js"); loader.async = true;
  document.head.appendChild(loader);
  const journal = svc.find((s) => s.id === "journal");
  // The bottom bar (owner 19 Nov): inside the app only, on every Sentinel page. Markets / Alerts act on the market in
  // view (its sheet, its alerts drawer); elsewhere they go to those parts of the home page.
  const ICON = {
    today: '<path d="M12 3v2M12 19v2M3 12h2M19 12h2M5.6 5.6l1.4 1.4M17 17l1.4 1.4M5.6 18.4 7 17M17 7l1.4-1.4"/><circle cx="12" cy="12" r="4"/>',
    markets: '<path d="M4 19V11M9.3 19V5M14.6 19v-6M20 19V8"/>', journal: '<path d="M7 4h10a1 1 0 0 1 1 1v15H7a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2z"/><path d="M9 9h6M9 13h4"/>',
    alerts: '<path d="M6 16v-5a6 6 0 0 1 12 0v5l1.5 2h-15z"/><path d="M10 20.5a2 2 0 0 0 4 0"/>', rules: '<path d="M12 3l7 3v5c0 4.5-3 8-7 10-4-2-7-5.5-7-10V6z"/><path d="M9 12l2 2 4-4"/>',
  };
  // The bottom bar on the pages not yet in the new design (charts, rules, docs): the same five places and look as the
  // new pages' own frame (tgshell.js), which these pages do not load. A page with that frame gets no second bar.
  const bar = () => {
    if ((document.body.dataset || {}).shell === "tg" || document.documentElement.classList.contains("pane")) return;  // a chart pane has no bar
    const onMarket = !!(own && own.market) || /\/markets$/.test(here), onRules = /\/rules$/.test(here), onAlerts = /\/alerts$/.test(here);
    const onHome = own && own.id === APP_MAP.start && (here === own.path || here === own.path.replace(/\/$/, ""));
    const act = { home: onHome, markets: onMarket, rules: onRules, journal: false, alerts: onAlerts };
    const href = {
      home: home("/"), markets: home("/markets"), rules: home("/rules"),
      journal: journal ? `${origin}${journal.path}${journal.open || ""}` : home("/"),
      alerts: home("/alerts" + (own && own.market ? `?market=${encodeURIComponent(own.id)}` : "")),  // every market's alerts, this one first
    };
    const nav = document.createElement("nav");
    nav.id = "appbar";
    nav.setAttribute("aria-label", "TradeGenome");
    nav.innerHTML = (APP_MAP.bar || []).map((b) => `<a href="${href[b.id] || "#"}" data-bar="${b.id}"${act[b.id] ? ' class="on" aria-current="page"' : ""}>` +
      `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${ICON[b.icon] || ""}</svg><small>${b.label}</small></a>`).join("");
    const css = document.createElement("style");
    // the design tokens of the page (docs/DESIGN_SYSTEM.md S1, F26): every page that shows the bar carries them
    css.textContent = "#appbar{position:fixed;left:0;right:0;bottom:0;z-index:35;display:flex;background:var(--bg, Canvas);border-top:1px solid var(--rule, GrayText);" +
      "padding:6px 0 calc(8px + env(safe-area-inset-bottom))}#appbar a{flex:1;display:flex;flex-direction:column;align-items:center;gap:2px;" +
      "color:var(--ink-3, GrayText);text-decoration:none;font:500 10.5px var(--ui, Geist, system-ui, sans-serif)}#appbar svg{width:20px;height:20px}" +
      "#appbar a.on{color:var(--ink, CanvasText)}#appbar a.on svg{color:var(--accent, LinkText)}body{padding-bottom:calc(60px + env(safe-area-inset-bottom))!important}#tghome{display:none!important}" +
      "body.appbar-on .savebar{bottom:calc(60px + env(safe-area-inset-bottom))!important}";
    document.head.appendChild(css);
    document.body.appendChild(nav);
    document.body.classList.add("appbar-on");  // pages with their own fixed bottom bar (rules: Save) sit above it
    nav.addEventListener("click", (e) => {  // on a market chart: its own market sheet, not a page load
      const a = e.target.closest("a[data-bar]");
      if (!a || !(own && own.market)) return;
      if (a.dataset.bar === "markets" && typeof window.openMarkets === "function") { e.preventDefault(); window.openMarkets(); }
    });
  };
  const fixStatic = () => {  // icons and images written as "/…" (rendered doc pages, research pages): into this folder
    if (!base) return;
    document.querySelectorAll("img[src^='/']:not([src^='//']), link[rel~='icon'][href^='/']:not([href^='//'])").forEach((el) => {
      const k = el.tagName === "IMG" ? "src" : "href";
      el.setAttribute(k, base + el.getAttribute(k));
    });
  };
  // the app's helper (no cached market data; pop-ups on this device), from every page of the app
  if (inApp && start && "serviceWorker" in navigator) navigator.serviceWorker.register(start.path + "sw.js", { scope: start.path }).catch(() => {});
  if (inApp) {
    const ready = () => { bar(); fixStatic(); };
    if (document.body) ready(); else document.addEventListener("DOMContentLoaded", ready);
  }
  return { inApp, base, at, rehost, service: (id) => svc.find((s) => s.id === id), home };
})();
if (typeof module !== "undefined") module.exports = AppLinks;
