// The one loader of TradeGenome and Sentinel (owner 31 Dec 2026, mockup 138, docs/DESIGN_SYSTEM.md §4): the logo's eye with
// "tradeGenome" under it, shown by itself on every tap that has to wait. Laravel pages get it from resources/js/app.js and
// lab.js, Sentinel pages from applinks.js. No page calls it and no page draws its own.
//   another page opens         a veil over the whole screen; a second tap cannot cancel the first
//   an action inside the page  a small card, the page stays usable under it
//   on a chart                 the same as a small strip at the top, only for a day, a story or the strategies (never the polls)
// A quick answer shows nothing. A timer's own refresh shows nothing: only what follows a tap counts. Long jobs with real
// progress keep <x-tg.wait>. data-no-loader on an element keeps its taps out. TGLoader.show("page" | "card") / hide() for tests.
(() => {
  if (typeof window === "undefined" || window.TGLoader || window !== window.top) return;
  const WAIT = { page: 200, card: 300 }, SLOW = 8000, TAP = 250; // ms: before it shows, before it says so, from a tap to its request
  // The logo, the shapes of tgshell.js MARK (centre 255,256); test_sentinel_home.py keeps the copies equal
  const LIDS = ["M193 192Q140 215 110 256Q140 297 193 320Q150 256 193 192Z", "M318 192Q370 215 400 256Q370 297 318 320Q361 256 318 192Z"];
  const CANDLES = [[205, 262, 287, 249, 297], [229, 248, 280, 235, 290], [253, 252, 274, 242, 283], [277, 222, 256, 207, 269], [301, 205, 236, 193, 248]];
  // In the place of the logo's dot: the Sentinel eye (tgshell.js LOGO, owner 31 Dec). It goes round the big eye, looking at it, and comes home to (380,155)
  const SENTINEL = ["M4 46 Q46 2 88 46 Q46 90 4 46 Z", 13], RX = 200, RY = 129.3, HOME = Math.atan2(-101 / RY, 125 / RX);
  const path = (name, x, y) => `@keyframes ${name} { ${Array.from({ length: 49 }, (_, i) => {
    const p = Math.min(1, Math.max(0, (i / 48 - 0.06) / 0.74)), a = HOME + 2 * Math.PI * (p < 0.5 ? 4 * p ** 3 : 1 - (2 - 2 * p) ** 3 / 2);
    return `${(i / 0.48).toFixed(2)}% { transform: translate(${x(a, p).toFixed(1)}px, ${y(a, p).toFixed(1)}px); }`;
  }).join(" ")} }`;
  const ROUND = path("orbit", (a) => 255 + RX * Math.cos(a), (a) => 256 + RY * Math.sin(a)) + path("look", (a, p) => -11 * Math.cos(a) * Math.sin(Math.PI * p), (a, p) => -6 * Math.sin(a) * Math.sin(Math.PI * p));
  const wave = (s) => { let d = ""; for (let x = 60; x <= 650; x += 6) d += `${d ? "L" : "M"}${x} ${(256 + s * 46 * Math.sin((x - 205) * Math.PI / 96)).toFixed(1)}`; return d; };
  const MARK = `<svg viewBox="6 96 498 312" aria-hidden="true"><defs>
    <linearGradient id="g" gradientUnits="userSpaceOnUse" x1="110" y1="0" x2="400" y2="0"><stop offset="0" class="s1"/><stop offset="1" class="s2"/></linearGradient>
    <clipPath id="c"><path d="M193 192Q255 160 318 192Q361 256 318 320Q255 352 193 320Q150 256 193 192Z"/></clipPath></defs>
    <ellipse class="track" cx="255" cy="256" rx="${RX}" ry="${RY}"/>
    <g class="eye"><g clip-path="url(#c)"><g class="dna"><path d="${wave(1)}"/><path d="${wave(-1)}"/></g></g>
    <g fill="url(#g)">${LIDS.map((d) => `<path d="${d}"/>`).join("")}</g>
    ${CANDLES.map(([x, b, e, w1, w2], i) => `<g class="k" style="--i:${i}"><rect x="${x - 6}" y="${b}" width="12" height="${e - b}"/><rect x="${x - 1.5}" y="${w1}" width="3" height="${w2 - w1}"/></g>`).join("")}</g>
    ${[3, 2, 1, 0].map((i) => `<g class="dot" style="--i:${i}"><g transform="scale(${0.94 - i * 0.16}) translate(-46 -46)"><path d="${SENTINEL[0]}"/><circle class="look" cx="46" cy="46" r="${SENTINEL[1]}"/></g></g>`).join("")}</svg>`;
  const CSS = `:host { all: initial; --bg_: var(--tg-bg, var(--bg, Canvas)); --s1_: var(--tg-s1, var(--s1, Canvas)); --ink_: var(--tg-ink, var(--ink, CanvasText));
      --ink3_: var(--tg-ink-3, var(--ink-3, GrayText)); --rule_: var(--tg-rule-2, var(--rule-2, GrayText)); --go_: var(--tg-go, var(--go, LinkText)); --accent_: var(--tg-accent, var(--accent, LinkText));
      --under_: var(--bg_); --t: 2.6s; position: fixed; inset: 0; z-index: 99999; display: grid; place-items: center; visibility: hidden; opacity: 0; pointer-events: none;
      transition: opacity .2s ease, visibility 0s .2s; font-family: var(--tg-ui, var(--ui, system-ui, sans-serif)); }
    :host([data-on]) { visibility: visible; opacity: 1; transition: opacity .24s ease; }
    :host([data-on=page]) { pointer-events: auto; cursor: progress; background: color-mix(in srgb, var(--bg_) 80%, transparent); -webkit-backdrop-filter: blur(9px); backdrop-filter: blur(9px); }
    .box { display: flex; flex-direction: column; align-items: center; box-sizing: border-box; }
    svg { display: block; width: min(66vw, 46vh, 19rem); height: auto; overflow: visible; }
    .name { font-size: clamp(1.5rem, min(7vw, 7vh), 2.5rem); font-weight: 600; letter-spacing: -.02em; line-height: 1.1; color: var(--ink_); margin-top: .25rem; white-space: nowrap; }
    .name b { font-weight: 600; color: transparent; background: linear-gradient(90deg, var(--go_), var(--accent_), var(--go_)) 0 0 / 200% 100%; -webkit-background-clip: text; background-clip: text; animation: sheen var(--t) linear infinite; }
    .slow { min-height: 1.5rem; margin-top: .75rem; font-size: .875rem; color: var(--ink3_); }
    .sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
    :host([data-on=card]) .box, :host([data-on=strip]) .box { --under_: var(--s1_); background: var(--s1_); border: 1px solid var(--rule_); border-radius: 1.25rem; padding: 1rem 1.5rem 1.125rem; box-shadow: var(--tg-shadow-2, var(--shadow-2, none)); }
    :host([data-on=card]) svg { width: 9rem; } :host([data-on=card]) .name { font-size: 1.25rem; }
    :host([data-on=card]) .slow, :host([data-on=strip]) .slow { display: none; }
    :host([data-on=strip]) { place-items: start center; } :host([data-on=strip]) .box { flex-direction: row; gap: .5rem; margin-top: 7rem; padding: .25rem .875rem .25rem .5rem; border-radius: 999px; }
    :host([data-on=strip]) svg { width: 4rem; } :host([data-on=strip]) .name { font-size: 1rem; margin: 0; }
    .s1 { stop-color: var(--go_); } .s2 { stop-color: var(--accent_); }
    .track { fill: none; stroke: var(--ink_); stroke-width: 1.5; opacity: .1; }
    .eye { transform-origin: 255px 256px; animation: blink var(--t) ease-in-out infinite; }
    .dna { fill: none; stroke: var(--accent_); stroke-width: 4; stroke-linecap: round; animation: strand var(--t) linear infinite; }
    .k { fill: var(--go_); transform-origin: 255px 256px; animation: twist var(--t) cubic-bezier(.45, 0, .55, 1) infinite; animation-delay: calc(var(--i) * .09s); }
    .dot { opacity: calc(1 - var(--i) * .28); transform: translate(380px, 155px); animation: orbit var(--t) linear infinite; animation-delay: calc(var(--i) * .045s); }
    .dot path { fill: var(--under_); stroke: var(--accent_); stroke-width: 6; stroke-linejoin: round; } .look { fill: var(--accent_); animation: look var(--t) linear infinite; animation-delay: inherit; }
    :host(:not([data-on])) * { animation-play-state: paused !important; }
    @keyframes twist { 0%, 12% { transform: scaleY(1); fill: var(--go_); } 30% { transform: scaleY(-1); fill: var(--accent_); } 48% { transform: scaleY(1); fill: var(--go_); } 62% { transform: scaleY(-.55); fill: var(--accent_); } 76%, 100% { transform: scaleY(1); fill: var(--go_); } }
    @keyframes strand { 0%, 8% { transform: translateX(0); opacity: 0; } 24%, 60% { opacity: .55; } 78% { opacity: 0; } 100% { transform: translateX(-192px); opacity: 0; } }
    ${ROUND}
    @keyframes blink { 0%, 84% { transform: scaleY(1); } 89% { transform: scaleY(.07); } 95%, 100% { transform: scaleY(1); } }
    @keyframes sheen { to { background-position: -200% 0; } }
    @media (prefers-reduced-motion: reduce) { :host, :host([data-on]) { transition: none; } .eye, .dna, .k, .dot, .look, .name b { animation: none; } .dna { opacity: 0; } }`;

  let host = null, said = null, slow = null, slowT = 0, leaving = 0, waiting = 0, cardT = 0;
  const show = (kind) => {
    if (!host) {
      host = document.createElement("tg-loader");
      host.setAttribute("role", "status");
      const root = host.attachShadow({ mode: "open" });
      root.innerHTML = `<style>${CSS}</style><div class="box">${MARK}<div class="name" aria-hidden="true">trade<b>Genome</b></div><div class="slow" aria-hidden="true"></div><span class="sr"></span></div>`;
      slow = root.querySelector(".slow"); said = root.querySelector(".sr");
      host.addEventListener("click", hide);
    }
    if (!host.isConnected) { document.documentElement.append(host); host.getBoundingClientRect(); } // beside <body>: wire:navigate swaps the body
    if (host.dataset.on === "page" && kind !== "page") return;
    host.dataset.on = kind; said.textContent = "Loading"; slow.textContent = "";
    clearTimeout(slowT);
    slowT = setTimeout(() => { slow.textContent = said.textContent = "Still loading. Tap to go back to the page."; }, SLOW);
  };
  const hide = () => {
    clearTimeout(leaving); clearTimeout(cardT); clearTimeout(slowT); leaving = 0; waiting = 0;
    if (host) { delete host.dataset.on; said.textContent = ""; }
  };

  // ── another page opens ──
  const leave = (e) => { clearTimeout(leaving); leaving = setTimeout(() => { if (!(e && e.defaultPrevented)) show("page"); }, WAIT.page); };
  const web = (url) => /^https?:/.test(url);
  if (window.navigation && window.navigation.addEventListener) { // links, forms, scripts and redirects alike
    navigation.addEventListener("navigate", (e) => {
      if (e.destination.sameDocument || e.hashChange || e.downloadRequest != null || !web(e.destination.url) || quietTap()) return;
      leave(e);
    });
    navigation.addEventListener("navigateerror", () => { if (leaving) hide(); }); // stopped, or the answer was a file
  } else {
    document.addEventListener("click", (e) => {
      const a = e.target.closest && e.target.closest("a[href]");
      if (!a || e.defaultPrevented || e.button || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || a.hasAttribute("download") || quietTap()) return;
      if ((a.target && a.target !== "_self") || !web(a.href) || a.href.split("#")[0] === location.href.split("#")[0]) return;
      leave(e);
    });
    document.addEventListener("submit", (e) => { if (!e.defaultPrevented && !(e.target.target && e.target.target !== "_self")) leave(e); });
  }
  document.addEventListener("livewire:navigate", leave);
  document.addEventListener("livewire:navigated", hide);
  window.addEventListener("pageshow", (e) => { if (e.persisted) hide(); }); // back button: the page as it was left, loader and all
  document.addEventListener("keydown", (e) => { if (e.key === "Escape" && host && host.dataset.on) hide(); });

  // ── an action inside the page: the requests that follow a tap (or the opening of the page) ──
  let tapAt = performance.now(), tapOn = null, open = 0, owed = false, freeAt = -1e9;
  const quietTap = () => !!(tapOn && performance.now() - tapAt < TAP && tapOn.closest && tapOn.closest("[data-no-loader]"));
  const tap = (e) => { tapAt = performance.now(); tapOn = e.target; owed = !!window.Livewire && open > 0; };
  ["click", "submit", "change"].forEach((k) => document.addEventListener(k, tap, true));
  const ON_CHART = /\/api\/((live\/)?day|story|stories|strategies)\b/;
  const counts = (u) => {
    const now = performance.now(), chart = typeof window.openMarkets === "function";
    if (chart && !ON_CHART.test(String((u && u.url) || u))) return false;
    if (owed && now - freeAt < 150) { owed = false; return true; } // Livewire held the tap back until its refresh was done
    return now - tapAt < TAP && !quietTap();
  };
  const begin = () => {
    if (!waiting++) cardT = setTimeout(() => show(typeof window.openMarkets === "function" ? "strip" : "card"), WAIT.card);
    const mine = cardT;
    let over = false;
    return () => {
      if (over) return;
      over = true;
      if (mine !== cardT || !waiting || --waiting) return;
      clearTimeout(cardT);
      if (host && host.dataset.on && host.dataset.on !== "page") { clearTimeout(slowT); delete host.dataset.on; said.textContent = ""; }
    };
  };
  const ask = window.fetch;
  window.fetch = function (u, o) {
    const end = counts(u) ? begin() : null, p = ask.apply(this, arguments), done = () => { open--; freeAt = performance.now(); if (end) end(); };
    open++;
    p.then((r) => {
      if (!end) return done();
      let read = false; // a long answer is still travelling when its first line is here: wait for the reading too
      for (const k of ["json", "text", "blob", "arrayBuffer"]) {
        const f = r[k].bind(r);
        r[k] = () => { read = true; const q = f(); q.then(done, done); return q; };
      }
      setTimeout(() => { if (!read) done(); }, 60);
    }, done);
    return p;
  };
  window.TGLoader = { show, hide };
})();
