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
      return u.port ? at(u.port, u.pathname + u.search + u.hash) : u.href;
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
  const journal = svc.find((s) => s.id === "journal");
  // The bottom bar (owner 19 Nov): inside the app only, on every Sentinel page. Markets / Alerts act on the market in
  // view (its sheet, its alerts drawer); elsewhere they go to those parts of the home page.
  const bar = () => {
    const onMarket = !!(own && own.market), onRules = /\/rules$/.test(here), onHome = own && own.id === APP_MAP.start && !onRules && !/\/(doc|x|decisions)\//.test(here);
    const onAlerts = /\/alerts$/.test(here);
    const act = { home: onHome && !onAlerts, markets: onMarket, rules: onRules, journal: false, alerts: onAlerts };
    const href = {
      home: home("/"), markets: home("/#markets"), rules: home("/rules"),
      journal: journal ? `${origin}${journal.path}${journal.open || ""}` : home("/"),
      alerts: home("/alerts" + (onMarket ? `?market=${encodeURIComponent(own.id)}` : "")),  // every market's alerts, this one first
    };
    const nav = document.createElement("nav");
    nav.id = "appbar";
    nav.setAttribute("aria-label", "TradeGenome");
    nav.innerHTML = (APP_MAP.bar || []).map((b) => `<a href="${href[b.id] || "#"}" data-bar="${b.id}"${act[b.id] ? ' class="on" aria-current="page"' : ""}>` +
      `<span>${b.icon}</span><small>${b.label}</small></a>`).join("");
    const css = document.createElement("style");
    css.textContent = "#appbar{position:fixed;left:0;right:0;bottom:0;z-index:35;display:flex;background:#0f1727;border-top:1px solid #1e2a40;" +
      "padding-bottom:env(safe-area-inset-bottom)}#appbar a{flex:1;display:flex;flex-direction:column;align-items:center;gap:1px;padding:7px 0 6px;" +
      "color:#8ea0b8;text-decoration:none;font:600 11px system-ui,sans-serif}#appbar a span{font-size:18px;line-height:1.1}#appbar a.on{color:#e6edf7}" +
      "#appbar a.on small{color:#6d7cf0}body{padding-bottom:calc(58px + env(safe-area-inset-bottom))!important}#tghome{display:none!important}" +
      "body.appbar-on .savebar{bottom:calc(58px + env(safe-area-inset-bottom))!important}";
    document.head.appendChild(css);
    document.body.appendChild(nav);
    document.body.classList.add("appbar-on");  // pages with their own fixed bottom bar (rules: Save) sit above it
    nav.addEventListener("click", (e) => {  // on a market page: its own market sheet, not a page load
      const a = e.target.closest("a[data-bar]");
      if (!a || !onMarket) return;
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
