// The app's frame (doc 83): an icon rail on desktop, the bottom bar on a phone, the page title and its tabs, and the
// dark / light switch remembered on this device. Pages call TG.shell({...}) once and fill #content. Addresses come
// from AppLinks (config/app_map.json); nothing here knows a host or a port.
const TG = (() => {
  const I = {
    today: '<path d="M12 3v2M12 19v2M3 12h2M19 12h2M5.6 5.6l1.4 1.4M17 17l1.4 1.4M5.6 18.4 7 17M17 7l1.4-1.4"/><circle cx="12" cy="12" r="4"/>',
    markets: '<path d="M4 19V11M9.3 19V5M14.6 19v-6M20 19V8"/>', journal: '<path d="M7 4h10a1 1 0 0 1 1 1v15H7a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2z"/><path d="M9 9h6M9 13h4"/>',
    alerts: '<path d="M6 16v-5a6 6 0 0 1 12 0v5l1.5 2h-15z"/><path d="M10 20.5a2 2 0 0 0 4 0"/>', rules: '<path d="M12 3l7 3v5c0 4.5-3 8-7 10-4-2-7-5.5-7-10V6z"/><path d="M9 12l2 2 4-4"/>',
    moon: '<path d="M19 14.5A7.5 7.5 0 0 1 9.5 5a7.5 7.5 0 1 0 9.5 9.5z"/>', sun: '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M2 12h2M20 12h2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>',
    pause: '<path d="M9 6v12M15 6v12"/>', play: '<path d="M8 5l11 7-11 7z"/>', trash: '<path d="M5 7h14M10 7V5h4v2M7 7l1 12h8l1-12"/>', plus: '<path d="M12 6v12M6 12h12"/>',
    chev: '<path d="M9 6l6 6-6 6"/>', arrow: '<path d="M5 12h14M13 6l6 6-6 6"/>', eye: '<path d="M2.5 12S6 5.5 12 5.5 21.5 12 21.5 12 18 18.5 12 18.5 2.5 12 2.5 12z"/><circle cx="12" cy="12" r="2.6"/>',
    bell: '<path d="M6 16v-5a6 6 0 0 1 12 0v5l1.5 2h-15z"/>', pin: '<path d="M12 20s6-5.6 6-10.5a6 6 0 0 0-12 0C6 14.4 12 20 12 20z"/><circle cx="12" cy="9.5" r="2"/>',
    search: '<circle cx="11" cy="11" r="6"/><path d="M20 20l-4.2-4.2"/>',
    lock: '<rect x="6" y="11" width="12" height="9" rx="1.5"/><path d="M9 11V8.5a3 3 0 0 1 6 0V11"/>', brief: '<rect x="4" y="8" width="16" height="11" rx="1.5"/><path d="M9 8V6h6v2"/>',
  };
  const ic = (k) => `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${I[k] || ""}</svg>`;
  const LOGO = '<svg class="logo" viewBox="0 0 92 92" aria-hidden="true"><path d="M4 46 Q46 2 88 46 Q46 90 4 46 Z" fill="none" stroke="var(--accent)" stroke-width="5"/><circle cx="46" cy="46" r="13" fill="var(--accent)"/></svg>';
  // The launch screen (owner 17 Dec 2026): the app icon's eye + candles with the name "tradeGenome" under it. Android
  // draws only the icon on its own splash, so the first app page of a launch carries on with the name for a moment.
  // Shown once per launch in the installed app (or with ?launch=1); a tap closes it at once.
  const MARK = '<svg class="tg-launch-mark" viewBox="100 130 310 200" aria-hidden="true"><defs><linearGradient id="tgLaunchG" gradientUnits="userSpaceOnUse" x1="110" y1="0" x2="400" y2="0">' +
    '<stop offset="0" style="stop-color:var(--go)"/><stop offset="1" style="stop-color:var(--accent)"/></linearGradient></defs><g fill="url(#tgLaunchG)">' +
    '<path d="M193 192Q140 215 110 256Q140 297 193 320Q150 256 193 192Z"/><path d="M318 192Q370 215 400 256Q370 297 318 320Q361 256 318 192Z"/><circle cx="380" cy="155" r="20"/></g>' +
    '<g fill="var(--go)">' + [[205, 262, 287, 249, 297], [229, 248, 280, 235, 290], [253, 252, 274, 242, 283], [277, 222, 256, 207, 269], [301, 205, 236, 193, 248]]
      .map(([x, b, e, w1, w2]) => `<rect x="${x - 6}" y="${b}" width="12" height="${e - b}"/><rect x="${x - 1.5}" y="${w1}" width="3" height="${w2 - w1}"/>`).join("") + "</g></svg>";
  const launch = () => {
    const forced = new URLSearchParams(location.search).get("launch") === "1";
    const app = window.matchMedia && (matchMedia("(display-mode: standalone)").matches || matchMedia("(display-mode: fullscreen)").matches);
    let seen = false;
    try { seen = sessionStorage.getItem("tg.launched") === "1"; sessionStorage.setItem("tg.launched", "1"); } catch (e) { /* private mode: show once per page */ }
    if (!forced && (!app || seen)) return;
    const el = document.createElement("div");
    el.className = "tg-launch"; el.setAttribute("role", "img"); el.setAttribute("aria-label", "tradeGenome");
    el.innerHTML = MARK + '<div class="tg-launch-name">trade<b>Genome</b></div>';
    document.body.appendChild(el);
    const go = () => { if (!el.isConnected || el.classList.contains("out")) return; el.classList.add("out"); setTimeout(() => el.remove(), 350); };
    el.addEventListener("click", go);
    if (!forced) setTimeout(go, 1200);
  };
  const esc = (v) => String(v == null ? "" : v).replace(/([+−])₹/g, "$1\u2060₹").replace(/[&<>"]/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;" }[c]));
  const theme = () => document.documentElement.dataset.theme || "dark";
  const icons = (t) => document.querySelectorAll("[data-tg-theme]").forEach((b) => (b.innerHTML = ic(t === "dark" ? "sun" : "moon") + (b.dataset.tip ? `<span class="tip">${t === "dark" ? "Light" : "Dark"} theme</span>` : "")));
  const setTheme = (t) => {
    if (window.tgTheme) window.tgTheme.set(t);  // tgtheme.js: cookie tg_theme (every app on this host) + localStorage; fires "tg-theme"
    else document.documentElement.dataset.theme = t;
    icons(t);
  };
  window.addEventListener("tg-theme", (e) => icons(e.detail));  // changed in another app of this host (back button)
  const links = () => {
    const L = typeof AppLinks !== "undefined" ? AppLinks : null;
    const j = L && L.service("journal");
    return {
      today: L ? L.home("/") : "/", markets: L ? L.home("/markets") : "/markets", alerts: L ? L.home("/alerts") : "/alerts", rules: L ? L.home("/rules") : "/rules",
      journal: j ? `${location.protocol}//${location.hostname}${j.path}${j.open || ""}` : "#",
    };
  };
  const NAV = [["today", "Today"], ["markets", "Markets"], ["journal", "Journal"], ["alerts", "Alerts"], ["rules", "Rules"]];
  let toastTimer = null;
  try { const t = localStorage.getItem("tg.text"); if (t) document.documentElement.dataset.text = t; } catch (e) { /* per viewer */ }
  // a tooltip by long-press on touch (docs/DESIGN_SYSTEM.md §9): hover shows [data-tip] on a pointer
  let tipTimer = null;
  document.addEventListener("touchstart", (e) => { const el = e.target.closest && e.target.closest("[data-tip]"); if (!el) return;
    tipTimer = setTimeout(() => { el.classList.add("tip-on"); setTimeout(() => el.classList.remove("tip-on"), 1800); }, 450); }, { passive: true });
  document.addEventListener("touchend", () => clearTimeout(tipTimer), { passive: true });
  return {
    ic, esc, theme, setTheme,
    // {active, title, sub, tabs: [[key, label]], tab, onTab(key), right (html)}
    shell(o) {
      const L = links(), dot = (k) => (o.dots && o.dots[k] ? '<span class="dot"></span>' : "");
      document.body.dataset.shell = "tg";
      launch();
      document.body.insertAdjacentHTML("afterbegin", `<div class="tg-app"><nav class="tg-rail" aria-label="TradeGenome">${LOGO}
        ${NAV.map(([k, n]) => `<a href="${esc(L[k])}" class="${k === o.active ? "on" : ""}"${k === o.active ? ' aria-current="page"' : ""}>${ic(k)}${dot(k)}<span class="tip">${n}</span></a>`).join("")}
        <button type="button" class="low" data-tg-theme data-tip="1" aria-label="Switch theme"></button></nav>
        <div class="tg-main"><header class="tg-top"><span class="title">${esc(o.title)}</span><span class="sub" id="tg-sub">${esc(o.sub || "")}</span>
          ${o.tabs ? `<div class="tg-tabs" role="tablist">${o.tabs.map(([k, n]) => `<button type="button" role="tab" data-tab="${k}" class="${k === o.tab ? "on" : ""}">${n}</button>`).join("")}</div>` : ""}
          <span class="sp"></span><span id="tg-right">${o.right || ""}</span><button type="button" class="tg-theme" data-tg-theme aria-label="Switch theme"></button></header>
          <div class="tg-scroll"><div class="tg-wrap" id="content"></div></div></div></div>
        <nav class="tg-bar" aria-label="TradeGenome">${NAV.map(([k, n]) => `<a href="${esc(L[k])}" class="${k === o.active ? "on" : ""}">${ic(k)}${dot(k)}${n}</a>`).join("")}</nav>`);
      setTheme(theme());
      document.body.addEventListener("click", (e) => {
        if (e.target.closest("[data-tg-theme]")) setTheme(theme() === "dark" ? "light" : "dark");
        const t = e.target.closest(".tg-tabs [data-tab]");
        if (t && o.onTab) { document.querySelectorAll(".tg-tabs [data-tab]").forEach((b) => b.classList.toggle("on", b === t)); o.onTab(t.dataset.tab); }
      });
      return document.getElementById("content");
    },
    // The rail alone, for pages with their own layout (the charts): fixed at the left on desktop; on a phone the bottom
    // bar from applinks.js stays. The page keeps everything else.
    rail(active) {
      const L = links();
      const css = document.createElement("style");
      css.textContent = `@media (min-width: 761px) {
        body.tg-has-rail { padding-left: 64px !important; } body.tg-has-rail #appbar { display: none !important; }
        body.tg-has-rail { padding-bottom: 0 !important; }
        .tg-rail.fixed { position: fixed; left: 0; top: 0; bottom: 0; width: 64px; z-index: 40; background: var(--bg); }
        .tg-rail.fixed { border-right: 1px solid var(--rule); display: flex; flex-direction: column; align-items: center; padding: 14px 0; gap: 6px; }
        .tg-rail.fixed .logo { width: 30px; height: 30px; margin-bottom: 14px; }
        .tg-rail.fixed a, .tg-rail.fixed button { width: 40px; height: 40px; display: grid; place-items: center; border-radius: 10px; color: var(--ink-3); position: relative; border: 0; background: none; cursor: pointer; }
        .tg-rail.fixed svg { width: 20px; height: 20px; } .tg-rail.fixed a:hover, .tg-rail.fixed button:hover, .tg-rail.fixed a.on { color: var(--ink); background: var(--s2); }
        .tg-rail.fixed a.on::before { content: ""; position: absolute; left: -12px; top: 10px; bottom: 10px; width: 2px; border-radius: 2px; background: var(--accent); }
        .tg-rail.fixed .low { margin-top: auto; }
        .tg-rail.fixed .tip { position: absolute; left: 50px; background: var(--s3); color: var(--ink); padding: 3px 8px; border-radius: 6px; font-size: 12px; white-space: nowrap; opacity: 0; pointer-events: none; }
        .tg-rail.fixed a:hover .tip, .tg-rail.fixed button:hover .tip { opacity: 1; } }
        @media (max-width: 760px) { .tg-rail.fixed { display: none; } }`;
      document.head.appendChild(css);
      const nav = document.createElement("nav");
      nav.className = "tg-rail fixed"; nav.setAttribute("aria-label", "TradeGenome");
      nav.innerHTML = LOGO + NAV.map(([k, n]) => `<a href="${esc(L[k])}" class="${k === active ? "on" : ""}">${ic(k)}<span class="tip">${n}</span></a>`).join("") +
        '<button type="button" class="low" data-tg-theme data-tip="1" aria-label="Switch theme"></button>';
      document.body.prepend(nav);
      document.body.classList.add("tg-has-rail");
      setTheme(theme());
      nav.addEventListener("click", (e) => { if (e.target.closest("[data-tg-theme]")) setTheme(theme() === "dark" ? "light" : "dark"); });
    },
    sub(text) { const s = document.getElementById("tg-sub"); if (s) s.textContent = text; },
    right(html) { const s = document.getElementById("tg-right"); if (s) s.innerHTML = html; },
    tab(k) { document.querySelectorAll(".tg-tabs [data-tab]").forEach((b) => b.classList.toggle("on", b.dataset.tab === k)); },
    toast(text) {
      let t = document.querySelector(".toast");
      if (!t) { t = document.createElement("div"); t.className = "toast"; t.setAttribute("role", "status"); document.body.appendChild(t); }
      t.textContent = text; t.hidden = false; clearTimeout(toastTimer); toastTimer = setTimeout(() => (t.hidden = true), 2400);
    },
    hm(ms) { return new Date(ms + 19800000).toISOString().slice(11, 16); },  // IST, as every Sentinel time
  };
})();
if (typeof module !== "undefined") module.exports = TG;
