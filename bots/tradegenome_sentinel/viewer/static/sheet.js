// The phone chart page's sheet (mockup 91, docs/DESIGN_SYSTEM.md F8; owner 20 Nov: "phone is not an exception"):
// the page never scrolls. Below the chart one sheet holds the deck (your trade, levels, actions) and the side panel;
// three heights — Peek (one line), Half, Full — by dragging the handle or tapping the line. The sheet pushes the chart
// (it is a row of the page, never over it) and remembers its height on this device. It never moves by itself: a ready
// setup or a closed trade lights the peek line instead (owner 20 Nov, the recommendation).
const Sheet = (() => {
  const KEY = "tg.sheet", STATES = ["peek", "half", "full"], MIN_CHART = 110;
  const mq = window.matchMedia("(max-width: 760px)");
  let el, peek, peekText, peekCtl, body, state = "peek", homes = [];
  try { state = STATES.includes(localStorage.getItem(KEY)) ? localStorage.getItem(KEY) : "peek"; } catch { /* per viewer */ }

  function build() {
    el = document.createElement("div");
    el.id = "sheet";
    el.innerHTML = '<div class="sgrab" role="button" tabindex="0" aria-label="The sheet: drag, or tap to change its height"><i></i></div>' +
      '<div class="speek"><span class="sptext"></span><span class="spctl"></span><span class="spchev" aria-hidden="true">▲</span></div><div class="sbody"></div>';
    document.querySelector("main").after(el);
    peek = el.querySelector(".speek"); peekText = el.querySelector(".sptext"); peekCtl = el.querySelector(".spctl"); body = el.querySelector(".sbody");
    let start = null;
    const down = (e) => { start = { y: e.clientY, h: el.offsetHeight, moved: false }; el.classList.add("dragging"); e.target.setPointerCapture?.(e.pointerId); };
    const move = (e) => { if (!start) return; const dy = start.y - e.clientY; if (Math.abs(dy) > 6) start.moved = true; if (start.moved) el.style.height = `${clamp(start.h + dy)}px`; };
    const up = () => {
      if (!start) return;
      el.classList.remove("dragging");
      if (!start.moved) set(STATES[(STATES.indexOf(state) + 1) % STATES.length]);
      else { const h = el.offsetHeight, hs = STATES.map(height); set(STATES[hs.indexOf(hs.reduce((a, b) => (Math.abs(b - h) < Math.abs(a - h) ? b : a)))]); }
      start = null;
    };
    for (const t of [el.querySelector(".sgrab"), peekText, el.querySelector(".spchev")]) {
      t.addEventListener("pointerdown", down); t.addEventListener("pointermove", move); t.addEventListener("pointerup", up); t.addEventListener("pointercancel", up);
    }
    el.querySelector(".sgrab").addEventListener("keydown", (e) => { if (e.key === "Enter" || e.key === " ") { e.preventDefault(); set(STATES[(STATES.indexOf(state) + 1) % STATES.length]); } });
  }
  // the space the chart and the sheet share; the chart always keeps MIN_CHART
  const room = () => document.querySelector("main").offsetHeight + (el ? el.offsetHeight : 0);
  // the bars above the chart (timeframes, bias) stay; the chart itself keeps MIN_CHART
  const bars = () => document.querySelector("main").offsetHeight - (document.getElementById("chartwrap")?.offsetHeight || 0);
  const peekH = () => el.querySelector(".sgrab").offsetHeight + peek.offsetHeight;
  const most = () => room() - bars() - MIN_CHART;
  function height(s) { return s === "peek" ? peekH() : s === "half" ? Math.min(most(), Math.round(room() * 0.5)) : most(); }
  function clamp(h) { return Math.max(peekH(), Math.min(most(), h)); }
  function set(s) {
    state = s; el.dataset.state = s; el.style.height = `${height(s)}px`;
    el.querySelector(".spchev").textContent = s === "full" ? "▼" : "▲";
    peek.classList.remove("ring", "hold", "go", "stop");
    try { localStorage.setItem(KEY, s); } catch { /* per viewer */ }
  }
  // the deck, the actions and the side panel move into the sheet on a phone, back to their places on wider screens
  function place() {
    const phone = mq.matches, parts = [document.querySelector(".chartfoot"), document.querySelector("main > section.side")].filter(Boolean);
    const ctl = document.querySelector(".chartfoot .ctl, .spctl .ctl");
    if (phone) {
      if (!el) build();
      if (!homes.length) homes = parts.map((p) => { const m = document.createComment("sheet home"); p.before(m); return [p, m]; });
      parts.forEach((p) => body.appendChild(p));
      if (ctl) peekCtl.appendChild(ctl);  // the replay player sits in the peek line
      document.body.classList.add("has-sheet");
      requestAnimationFrame(() => set(state));
    } else if (el) {
      if (ctl) document.querySelector(".chartfoot")?.insertBefore(ctl, document.querySelector(".chartfoot .pickbar"));
      homes.forEach(([p, m]) => m.replaceWith(p));
      homes = [];
      document.body.classList.remove("has-sheet");
      el.remove(); el = null;
    }
  }
  mq.addEventListener("change", place);
  window.addEventListener("resize", () => { if (el) el.style.height = `${height(state)}px`; });
  return {
    init: place,
    // the one line at Peek: your trade, or the nearest levels (app.js renderDeck)
    peek(html) { if (peekText) peekText.innerHTML = html || ""; },
    // a ready setup (hold) or a closed trade (go / stop): the peek line lights until the sheet is touched
    ring(kind) { if (peek && !peek.classList.contains(kind)) peek.classList.add("ring", kind); },
    // open to a height when the page points into the sheet (a tap on the bias strip); the user's own choice otherwise
    open(s) { if (el && STATES.includes(s) && STATES.indexOf(s) > STATES.indexOf(state)) set(s); },
    low() { if (el && state !== "peek") set("peek"); },  // a trade of several legs opened: its rows stand under the candles
    get state() { return state; },
  };
})();
if (!document.documentElement.classList.contains("pane")) Sheet.init();  // (a pane has no sheet) the parts of the page exist: this script runs after them, before app.js
