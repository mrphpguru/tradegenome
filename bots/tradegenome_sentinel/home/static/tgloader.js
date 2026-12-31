// The one loader of TradeGenome and Sentinel (owner 31 Dec 2026: "Use Ticks become the logo. Every where on click loader must be same",
// mockup 139 look 3, docs/DESIGN_SYSTEM.md §4): market ticks fly together into the logo, open into a strand of DNA and come back, over the
// whole screen on its own ground, shown by itself on every tap that has to wait. Laravel pages get it from resources/js/app.js and lab.js,
// Sentinel pages from applinks.js. No page calls it and no page draws its own.
// It looks the same for another page, a button, a filter and a day or a story on a chart. A quick answer shows nothing, and so does a
// timer's own refresh: only what follows a tap counts. Long jobs with real progress keep <x-tg.wait>. data-no-loader on an element keeps
// its taps out. TGLoader.show() / hide() for tests.
(() => {
  if (typeof window === "undefined" || window.TGLoader || window !== window.top) return;
  const WAIT = { page: 200, act: 300 }, SLOW = 8000, TAP = 250; // ms: before it shows, before it says so, from a tap to its request
  // The logo, the shapes of tgshell.js MARK (centre 255,256; 310 wide); test_sentinel_home.py keeps the copies equal
  const LIDS = ["M193 192Q140 215 110 256Q140 297 193 320Q150 256 193 192Z", "M318 192Q370 215 400 256Q370 297 318 320Q361 256 318 192Z"];
  const CANDLES = [[205, 262, 287, 249, 297], [229, 248, 280, 235, 290], [253, 252, 274, 242, 283], [277, 222, 256, 207, 269], [301, 205, 236, 193, 248]];
  const CSS = `:host { all: initial; --s1_: var(--tg-s1, var(--s1, Canvas)); --ink_: var(--tg-ink, var(--ink, CanvasText)); --ink3_: var(--tg-ink-3, var(--ink-3, GrayText));
      --go_: var(--tg-go, var(--go, LinkText)); --accent_: var(--tg-accent, var(--accent, LinkText));
      position: fixed; inset: 0; z-index: 99999; display: block; overflow: hidden; visibility: hidden; opacity: 0; cursor: progress;
      background: radial-gradient(75% 48% at 50% 42%, color-mix(in srgb, var(--accent_) 17%, transparent), transparent), var(--s1_);
      transition: opacity .16s ease, visibility 0s .16s; font-family: var(--tg-ui, var(--ui, system-ui, sans-serif)); }
    :host([data-on]) { visibility: visible; opacity: 1; transition: opacity .2s ease; }
    canvas { position: absolute; inset: 0; width: 100%; height: 100%; }
    .foot { position: absolute; left: 0; right: 0; top: 68%; text-align: center; }
    .name { font-size: clamp(1.75rem, min(8vw, 11vh), 2.75rem); font-weight: 600; letter-spacing: -.025em; line-height: 1.15; color: var(--ink_); white-space: nowrap; }
    .name b { font-weight: 600; color: transparent; background: linear-gradient(90deg, var(--go_), var(--accent_)); -webkit-background-clip: text; background-clip: text; }
    .slow { padding: .5rem 1rem 0; font-size: .875rem; line-height: 1.4; color: var(--ink3_); }
    .sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
    @media (prefers-reduced-motion: reduce) { :host, :host([data-on]) { transition: none; } }`;

  // ── the drawing: from the time alone ──
  const TAU = Math.PI * 2, ease = (x) => (x <= 0 ? 0 : x >= 1 ? 1 : x * x * (3 - 2 * x)), mix = (a, b, m) => a + (b - a) * m;
  const hash = (i) => { const x = Math.sin(i * 127.1 + 11.7) * 43758.5453; return x - Math.floor(x); };
  const paint = (c, a = 1) => `rgba(${c[0] | 0},${c[1] | 0},${c[2] | 0},${a})`;
  let lids = null, spots = null, hue = null;
  const colours = () => { // the page's own tokens, read each time it shows (the theme may have changed)
    const g = document.createElement("canvas").getContext("2d", { willReadFrequently: true }), css = getComputedStyle(host);
    return ["--go_", "--accent_"].map((k) => { g.fillStyle = css.getPropertyValue(k).trim(); g.fillRect(0, 0, 1, 1); return [...g.getImageData(0, 0, 1, 1).data].slice(0, 3); });
  };
  const logo = (g, cx, cy, w, a, beat) => {
    lids = lids || LIDS.map((d) => new Path2D(d));
    const s = w / 310, both = g.createLinearGradient(110, 0, 400, 0);
    both.addColorStop(0, paint(hue[0], a)); both.addColorStop(1, paint(hue[1], a));
    g.save(); g.translate(cx, cy); g.scale(s, s); g.translate(-255, -256);
    g.fillStyle = both; lids.forEach((p) => g.fill(p));
    g.fillStyle = paint(hue[0], a);
    CANDLES.forEach(([x, b, e, w1, w2], i) => { const k = beat(i), m = (b + e) / 2; g.fillRect(x - 6, m + (b - m) * k, 12, (e - b) * k); g.fillRect(x - 1.5, m + (w1 - m) * k, 3, (w2 - w1) * k); });
    g.restore();
  };
  const sample = () => { // where the ticks stand in the logo
    const c = document.createElement("canvas"), on = []; c.width = 340; c.height = 180;
    const g = c.getContext("2d", { willReadFrequently: true });
    logo(g, 170, 90, 310, 1, () => 1);
    const d = g.getImageData(0, 0, 340, 180).data;
    for (let y = 0; y < 180; y += 3) for (let x = 0; x < 340; x += 3) if (d[(y * 340 + x) * 4 + 3] > 120) on.push([(x - 170) / 310, (y - 90) / 310]);
    return on;
  };
  const RR = 0.17, LONG = 0.72, TURNS = 5.2, T = 4.9; // the strand: half height, half length, turns; one round in s
  const draw = (g, W, H, t) => {
    spots = spots || sample();
    const cx = W / 2, cy = H * 0.42, w = Math.min(W * 0.72, H * 0.62, 460), q = t % T, spin = t * 2.1;
    // to .55 the ticks gather · to 1.6 the logo · to 2.4 it opens · to 4 the strand · to 4.9 it gathers again
    const dna = q < 1.6 ? 0 : q < 2.4 ? ease((q - 1.6) / 0.8) : q < 4 ? 1 : 1 - ease((q - 4) / 0.9), loose = t < T ? 1 - ease(q / 0.55) : 0;
    const whole = Math.pow(1 - Math.min(1, dna * 6), 2) * Math.pow(1 - Math.min(1, loose * 8), 2), size = w / 100;
    if (whole > 0) logo(g, cx, cy, w, whole, (i) => 1 + 0.12 * whole * Math.sin(t * 5 + i));
    if (whole >= 1) return;
    spots.forEach(([lx, ly], i) => {
      const h = hash(i), h2 = hash(i + 999), h3 = hash(i + 4242), m = ease(Math.max(0, Math.min(1, dna * 1.5 - h * 0.5))), kind = i % 5; // four in five make the two strands, one the rungs
      const rung = kind === 4, side = kind < 2 ? 1 : -1, u = rung ? Math.round((h * 2 - 1) * 9) / 9 : h * 2 - 1, th = spin + u * TURNS, z = Math.cos(th) * (rung ? h2 * 2 - 1 : side);
      const sy = Math.sin(th) * RR * (rung ? h2 * 2 - 1 : side) + (rung ? 0 : (h2 - 0.5) * 0.018);
      let x = mix(lx, u * LONG, m), y = mix(ly, sy, m) + Math.sin(Math.PI * m) * (h3 - 0.5) * 0.3, a = mix(1, 0.55 + 0.45 * z, m);
      if (loose) { const f = ease(Math.min(1, loose * 1.4 - h * 0.4)), way = h2 * TAU, far = f * (0.35 + h3 * 0.6); x += Math.cos(way) * far; y += Math.sin(way) * far; a *= 1 - f * 0.75; }
      const d = size * mix(1, 1 + 0.45 * z, m) * (0.92 + 0.12 * Math.sin(t * 5 + h3 * 30)), k = Math.max(0, Math.min(1, (x + 0.47) / 0.94));
      g.fillStyle = paint(hue[0].map((v, n) => mix(v, hue[1][n], k)), Math.max(0.08, a) * (1 - whole));
      g.fillRect(cx + x * w - d / 2, cy + y * w - d / 2, d, d);
    });
  };

  let host = null, canvas = null, said = null, slow = null, slowT = 0, leaving = 0, waiting = 0, actT = 0, frame = 0, since = 0;
  const still = () => matchMedia("(prefers-reduced-motion: reduce)").matches;
  const play = () => {
    frame = 0;
    if (!host.dataset.on && getComputedStyle(host).visibility === "hidden") return;
    const q = Math.min(2, window.devicePixelRatio || 1), W = host.clientWidth, H = host.clientHeight, g = canvas.getContext("2d");
    if (canvas.width !== Math.round(W * q) || canvas.height !== Math.round(H * q)) { canvas.width = Math.round(W * q); canvas.height = Math.round(H * q); }
    g.setTransform(q, 0, 0, q, 0, 0); g.clearRect(0, 0, W, H);
    draw(g, W, H, still() ? 1 : (Date.now() - since) / 1000);
    frame = requestAnimationFrame(play);
  };
  const MEMO = "tg.loader"; // the page that opens carries on where this one was, instead of starting again
  const begun = () => { let at = 0; try { at = Number(sessionStorage.getItem(MEMO)); sessionStorage.removeItem(MEMO); } catch (e) { /* private mode */ } return Date.now() - at < 15000 ? at : Date.now(); };
  const show = (kind = "page") => {
    if (!host) {
      host = document.createElement("tg-loader");
      host.setAttribute("role", "status");
      const root = host.attachShadow({ mode: "open" });
      root.innerHTML = `<style>${CSS}</style><canvas aria-hidden="true"></canvas><div class="foot"><div class="name" aria-hidden="true">trade<b>Genome</b></div><div class="slow" aria-hidden="true"></div><span class="sr"></span></div>`;
      canvas = root.querySelector("canvas"); slow = root.querySelector(".slow"); said = root.querySelector(".sr");
      host.addEventListener("click", () => { if (slow.textContent) hide(); }); // a second tap in a hurry changes nothing
    }
    if (!host.isConnected) { document.documentElement.append(host); host.getBoundingClientRect(); } // beside <body>: wire:navigate swaps the body
    if (host.dataset.on) { if (kind === "page") host.dataset.on = kind; return; }
    hue = colours(); since = begun();
    host.dataset.on = kind; said.textContent = "Loading"; slow.textContent = "";
    if (!frame) play();
    clearTimeout(slowT);
    slowT = setTimeout(() => { slow.textContent = said.textContent = "Still loading. Tap to go back to the page."; }, SLOW);
  };
  const off = () => { clearTimeout(slowT); if (host) { delete host.dataset.on; said.textContent = ""; } };
  const hide = () => { clearTimeout(leaving); clearTimeout(actT); leaving = 0; waiting = 0; off(); };
  window.addEventListener("pagehide", () => { try { if (host && host.dataset.on) sessionStorage.setItem(MEMO, String(since)); } catch (e) { /* private mode */ } });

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
  const TYPED = "textarea, [contenteditable], input:not([type=checkbox], [type=radio], [type=submit], [type=button], [type=image], [type=file])";
  const tap = (e) => { // going from one field to the next saves what was typed: that is no tap to wait for
    const typed = e.type !== "submit" && e.target.matches && e.target.matches(TYPED);
    tapAt = typed ? -1e9 : performance.now(); tapOn = e.target; owed = !typed && !!window.Livewire && open > 0;
  };
  ["click", "submit", "change"].forEach((k) => document.addEventListener(k, tap, true));
  const ON_CHART = /\/api\/((live\/)?day|story|stories|strategies)\b/;
  const refresh = (o) => { // a wire:poll that happens to run just after a tap
    if (!window.Livewire || !o || typeof o.body !== "string" || (tapOn && tapOn.closest && tapOn.closest("[wire\\:click]"))) return false;
    try {
      const own = new Set(["$refresh"]), polls = document.evaluate('//@*[starts-with(name(), "wire:poll")]', document, null, XPathResult.ORDERED_NODE_SNAPSHOT_TYPE, null);
      for (let i = 0; i < polls.snapshotLength; i++) own.add(polls.snapshotItem(i).value.replace(/\(.*$/, ""));
      return JSON.parse(o.body).components.every((c) => !Object.keys(c.updates || {}).length && c.calls.every((k) => own.has(k.method)));
    } catch (e) { return false; }
  };
  const counts = (u, o) => {
    if (!tapOn && window.Livewire) return false; // a Laravel page arrives whole; a Sentinel page still asks for its numbers
    const now = performance.now(), chart = typeof window.openMarkets === "function";
    if (chart && !ON_CHART.test(String((u && u.url) || u))) return false;
    if (!(now - tapAt < TAP || (owed && now - freeAt < 150)) || refresh(o)) return false;
    if (owed && now - freeAt < 150) { owed = false; return true; } // Livewire held the tap back until its refresh was done
    return now - tapAt < TAP && !quietTap();
  };
  const begin = () => {
    if (!waiting++) actT = setTimeout(() => show("act"), WAIT.act);
    const mine = actT;
    let over = false;
    return () => {
      if (over) return;
      over = true;
      if (mine !== actT || !waiting || --waiting) return;
      clearTimeout(actT);
      if (host && host.dataset.on && host.dataset.on !== "page") off();
    };
  };
  const ask = window.fetch;
  window.fetch = function (u, o) {
    const end = counts(u, o) ? begin() : null, p = ask.apply(this, arguments), done = () => { open--; freeAt = performance.now(); if (end) end(); };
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
