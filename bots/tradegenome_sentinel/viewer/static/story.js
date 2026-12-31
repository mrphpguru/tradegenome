// The Story view (89_TRADE_STORY.md): one strategy trade told by the chart. The trade's engine describes it
// (/api/story: lines through the candles that made them, touches, the break candle, EMA200, the SL from the candle it
// comes from and every move, R levels, steps, the rule's checks, facts); this file only draws and explains it, and in
// Replay only what had happened by the replay time. Display only: it never works anything out about the market.
const Story = (() => {
  // read at use (PAL.live), so a dark / light switch recolours the story without a reload (owner 16 Dec 2026)
  const C = PAL.live({ line: "@chart-yellow", touch: "@chart-yellow", brk: "@chart-pink", ema: "@chart-violet", entry: "@ink", sl: "@dn", r: "@up",
    now: "@chart-sky", exit: "@chart-sky", sel: "@accent" });
  // a rule's own levels outside the candles' prices: the nearest above and below (two each on a wide chart) get an edge chip
  // that also counts the ones not shown (the price axis is never widened for a far level: the candles stay big)
  const farLevels = (lines, Y, h, n) => {
    const at = lines.map((l) => ({ kind: "level", price: l.points[0][1], label: l.label, color: l.color, y: Y(l.points[0][1]) })).filter((l) => l.y !== null);
    const side = (all) => all.slice(0, n).map((l, i) => (i === n - 1 && all.length > n ? { ...l, more: all.length - n } : l));
    return [...side(at.filter((l) => l.y < 0).sort((a, b) => b.y - a.y)), ...side(at.filter((l) => l.y > h).sort((a, b) => a.y - b.y))];
  };
  const shortName = (name) => name.replace(/^Previous trading day's/, "Prev day").replace(/^Previous (.*)'s (high|low)/, "Prev $1 $2").replace(/^Today's (?!open)/, "");
  // "↑ Prev day high 3752.46 · 1 more" on a phone, "Previous trading day's high 3752.46 ↑ above the chart · 1 more" on a wide chart
  const farText = (l, above, narrow) => {
    const name = l.label.split(" · ")[0], more = l.more ? ` · ${l.more} more` : "";
    return narrow ? `${above ? "↑" : "↓"} ${shortName(name)}${more}`
      : `${name} ${above ? "↑ above" : "↓ below"} the chart${more}`;
  };
  const isTarget = (l) => l.kind === "target" || l.kind === "tp";  // the builder's stories call it "tp"
  const LAYERS = [["setup", "Setup"], ["ema", "EMA"], ["trade", "Entry & SL"], ["r", "Targets"], ["steps", "Steps"]];
  const layerName = (k) => {  // the layer's name in the story's own terms (a trendline's line and break, EMA5's gaps…)
    const s = st && st.story;
    if (!s) return k;
    if (k === "setup") return s.strategy === "trend200" ? "Line & break" : s.strategy === "ngfvg" ? "CHoCH & FVG" : s.strategy === "rsi5232" ? "Strikes & signals" : "Gaps, return, confirm";
    if (k === "ema") return s.series.length > 1 ? "Indicator lines" : (s.series[0] && s.series[0].name) || "EMA";
    if (k === "r") return s.levels.some(isTarget) ? "Target" : "1R 2R 3R";
    return LAYERS.find(([x]) => x === k)[1];
  };
  let st = null;  // { id, story, back, layers, sel, timer }
  let notes = [];  // what the trader wrote on this trade (Telegram replies and story notes), oldest first
  // doc 111 (owner 11 Dec 2026, "replay must be like sentinel"): the public Truth Lab page loads this same file; it hands
  // the published story in (load) and asks for the public panel (no notes, no way back to the owner's views, no bells)
  // quiet: the page around the chart says where the clock is (the builder's Story page, mockup 131), so no line on the chart
  const opt = { load: null, public: false, quiet: false };
  const esc = (v) => String(v == null ? "" : v).replace(/[&<>"]/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;" }[c]));
  const hm = (ms) => new Date(ms + 19800000).toISOString().slice(11, 16);
  const seen = (ms) => ms != null && ms / 1000 <= S.asOf + 60;  // in Replay: only what had happened by the replay time

  // doc 102: the steps seen so far, and the phase of the last one (the "now" of the story, live or in Replay)
  const PH = { forming: "FORMING", setup: "SETUP", pending: "PENDING", entered: "ENTERED", ended: "ENDED" };
  const seenSteps = () => (st ? st.story.steps.filter((x) => x.n && seen(x.at || x.ms)) : []);
  const curStep = () => { const v = seenSteps(); return v.length ? v[v.length - 1] : null; };

  // the phone's step line under the candles (legs.js): every step that has happened, one for one moment, with its place in the list
  const told = () => { const a = seenSteps(); return a.filter((x) => !Legs.twin(st.story.steps, x)).map((x) => ({ ...x, ms: x.at || x.ms, i: st.story.steps.indexOf(x) })); };

  // in Replay: the next step the clock has not reached yet
  const ahead = () => { const i = S.mode === "live" ? -1 : st.story.steps.findIndex((x) => x.n && !seen(x.at || x.ms) && !Legs.twin(st.story.steps, x)); return i < 0 ? null : i; };

  // owner 1 Dec: a story link must not show another chart first. The story is asked for at once (in parallel with the
  // live data), the chart is covered with "Opening the story…" until it is drawn, and its timeframe is set early.
  const pre = {};
  function prefetch(id) {
    cover("Opening the story…");
    pre[id] = fetch(`/api/story?id=${encodeURIComponent(id)}`).then(async (r) => ({ ok: r.ok, status: r.status, d: await r.json() }));
    pre[id].then(({ d }) => {
      if (!d || !d.story) return;
      cover(`Opening the story · ${d.story.name} · ${d.story.head}`);
      if (S.tf !== d.story.tf && typeof selectTfFromPanel === "function") selectTfFromPanel(d.story.tf);
    }).catch(() => {});
  }
  function cover(text) {
    let el = document.getElementById("storycover");
    if (text == null) { document.documentElement.classList.remove("storyopening"); if (el) el.hidden = true; return; }
    if (!el) { el = document.createElement("div"); el.id = "storycover"; el.className = "storycover"; (document.getElementById("chartwrap") || document.body).appendChild(el); }
    el.hidden = false; el.textContent = text;
  }

  async function fetchStory(id) {
    if (opt.load) { notes = []; return opt.load(id); }
    if (pre[id]) {
      const p = pre[id]; delete pre[id];
      const { ok, status, d } = await p;
      if (status === 202) return legsWait(id, d.error);
      if (!ok || !d.story) throw new Error(d.error || `HTTP ${status}`);
      notes = d.notes || [];
      return d.story;
    }
    const r = await fetch(`/api/story?id=${encodeURIComponent(id)}`);
    const d = await r.json();
    if (r.status === 202) return legsWait(id, d.error);
    if (!r.ok || !d.story) throw new Error(d.error || `HTTP ${r.status}`);
    notes = d.notes || [];
    return d.story;
  }
  // 202: sentinel@stories is making this trade's story (viewer/legs_rows.py); ask again every 2 s, for 90 s at most
  async function legsWait(id, why) {
    for (let i = 0; i < 45; i++) {
      if (!st || st.id !== id) cover(why);
      await new Promise((r) => setTimeout(r, 2000));
      const r = await fetch(`/api/story?id=${encodeURIComponent(id)}`), d = await r.json();
      if (r.status === 202) continue;
      if (!r.ok || !d.story) throw new Error(d.error || `HTTP ${r.status}`);
      notes = d.notes || [];
      return d.story;
    }
    throw new Error("its prices are still being read, try again in a minute");
  }
  const multi = (s) => s.position && typeof Legs !== "undefined";  // the chart page tells every trade of several legs in money (legs.js)

  // stepN (owner 1 Dec): a tapped candle's story opens on that step
  async function open(id, stepN) {
    let story;
    try { story = await fetchStory(id); } catch (e) {
      // owner 1 Dec: never leave the trader on an unrelated chart — say so, then show this alert's own candle and levels
      cover(`No story for this alert (${e.message}). Showing its candle instead…`);
      setTimeout(() => { cover(null); if (typeof alertShowCard === "function") alertShowCard(id); }, 2200);
      return false;
    }
    st = { id, story, back: S.view === "story" ? (st && st.back) || "trading" : S.view, layers: new Set(LAYERS.map(([k]) => k)), sel: null, timer: null, simple: true,
      full: story.steps, view: story.key_days ? "key" : "all", hsel: null };
    applyView();
    S.view = "story"; S.lastStory = id;  // the header's 📖 opens it again after the trader looked elsewhere
    document.body.classList.add("story");
    if (typeof fitMark === "function") fitMark();  // the price axis keeps the story's entry on screen
    if (S.tf !== story.tf && typeof selectTfFromPanel === "function") selectTfFromPanel(story.tf);
    // a story link with a date (a backtest trade, owner 21 Dec 2026): the replay clock stands just after the trade, not at
    // the day's end, so the chart, its price and clock tell the trade
    const ended = story.steps.some((x) => x.phase === "ended");
    if (ended && S.mode === "replay" && S.day && typeof setAsOfSec === "function" && story.frame.to_ms / 1000 + 1800 < S.asOf) setAsOfSec(story.frame.to_ms / 1000 + 1800);
    render(); frame(); panel();
    holdOnTrade(id);
    sheetUp();
    cover(null);
    // a Telegram step's link (?step_at=<ms>, owner 1 Dec): land on the step that message was about
    const at = +new URLSearchParams(location.search).get("step_at");
    const byN = stepN && story.numbered ? story.steps.findIndex((x) => x.n === +stepN) : -1;
    if (byN >= 0) focus(byN);
    else if (at && story.numbered) {
      let i = -1;
      story.steps.forEach((x, k) => { if (x.n && (x.at || x.ms) <= at + 60_000) i = k; });
      if (i >= 0) { try { const u = new URL(location.href); u.searchParams.delete("step_at"); history.replaceState(null, "", u); } catch { /* fine */ } focus(i); }
    }
    clearInterval(st.timer);
    // owner 7 Dec 2026 (Telegram said "ready, enter" while the chart still said "ready if ≤ …"): a story opened before it
    // ended follows the live engine — a forming / pending setup refreshes until it ends, an open trade keeps its SL and R
    if (!story.steps.some((x) => x.phase === "ended")) st.timer = setInterval(refresh, story.now ? 30000 : 10000);
    return true;
  }

  // owner 21 Dec 2026 (a story link opened on the day's last candles): other parts of the page move the chart for a few
  // seconds after a story opens (a timeframe switch's late re-zoom, the replay clock, data arriving); until the trader
  // touches the chart, bring the story back as the "‹ Story" signpost does whenever it is off screen
  let free = () => {};  // ends the hold below: a picked piece of the trade is the trader's own choice
  function holdOnTrade(id) {
    const wrap = document.getElementById("chartwrap");
    let stop = false;
    const quit = () => { stop = true; };
    free = quit;
    ["pointerdown", "wheel", "keydown"].forEach((e) => wrap && wrap.addEventListener(e, quit, { once: true, passive: true }));
    document.addEventListener("pointerdown", quit, { once: true, passive: true });  // a tap in the list (a day, an hour) moves the chart too
    let n = 0, ours = null;  // the step start() selects; another selection (a step link, a tap) ends the hold
    const tick = () => {
      if (stop || !st || st.id !== id || (st.sel !== null && st.sel !== ours) || ++n > 48) return;  // about 12 s
      if (typeof Legs !== "undefined" && Legs.telling()) { if (ours !== null) st.sel = null; return; }  // a phone: legs.js opens the trade on its newest step
      const steps = st.story.steps.filter((x) => x.n && seen(x.at || x.ms));
      let vr = null;
      try { vr = chart.timeScale().getVisibleRange(); } catch { /* none */ }
      if (steps.length && vr) {
        const t0 = (steps[0].at || steps[0].ms) / 1000 + IST, t1 = (steps[steps.length - 1].at || steps[steps.length - 1].ms) / 1000 + IST;
        if (t0 < vr.from || t1 > vr.to) { start(); ours = st.sel; }
      }
      setTimeout(tick, 250);
    };
    requestAnimationFrame(() => setTimeout(tick, 60));
  }

  // a phone (owner 21 Dec 2026): the story and its money panel live in the sheet below the chart; opening a story raises
  // it to half height, scrolled to the story, so it is never hidden in the closed sheet
  function sheetUp() {
    if (typeof Sheet === "undefined" || !document.body.classList.contains("has-sheet")) return;
    if (multi(st.story)) return Sheet.low();  // the legs stand under the candles: the sheet covers neither
    Sheet.open("half");
    // to "Your money" when the story has it (option legs), else the story's top; again once the sheet has its height
    const go = () => { const sp = document.getElementById("stmoney") || document.getElementById("storypanel"), sb = document.querySelector("#sheet .sbody");
      if (sp && sb) sb.scrollTop = sp.getBoundingClientRect().top - sb.getBoundingClientRect().top + sb.scrollTop; };
    requestAnimationFrame(go); setTimeout(go, 400);
  }

  async function refresh() {
    if (!st || S.mode !== "live") return;
    try {
      st.story = await fetchStory(st.id); st.full = st.story.steps; applyView(); render(); panel();
      if (st.story.steps.some((x) => x.phase === "ended")) { clearInterval(st.timer); st.timer = null; }  // it ended: nothing more to follow
      else if (st.story.now && st.timer) { clearInterval(st.timer); st.timer = setInterval(refresh, 30000); }  // entered: every 30 s
    } catch { /* keep the last story */ }
  }

  function close() {
    replayRun++;
    if (!st) return;
    clearInterval(st.timer);
    S.view = TV.view(st.back);
    st = null;
    document.body.classList.remove("story");
    const sg = document.getElementById("storysign"); if (sg) sg.hidden = true;
    try { const u = new URL(location.href); u.searchParams.delete("story"); history.replaceState(null, "", u); } catch { /* fine */ }
    render(); panel();
    if (typeof loadCoach === "function") loadCoach();
  }

  function on() { return !!st && S.view === "story"; }

  // owner 6 Dec 2026: a long trade reads by its key days (the engine marks them and says why); "Every day" and "Hour by
  // hour" when wanted. Key days are numbered 1, 2, 3 … in their own view so the marks on the chart match the list.
  function applyView() {
    if (!st || !st.full) return;
    st.story.steps = st.view === "all" || !st.story.key_days ? st.full : st.full.filter((x) => x.key).map((x, i) => ({ ...x, n: i + 1 }));
  }

  // one hour of the hour-by-hour list: its 1H candle, zoomed and marked
  async function focusMs(ms) {
    if (!st) return;
    st.sel = null; st.hsel = ms;
    await ensureDay(ms);
    if (!st) return;
    if (S.tf !== "1H") selectTfFromPanel("1H");
    render();
    const at = ms / 1000, idx = (S.drawn || []).findIndex((d) => d.t <= at && at < d.t + 3600);
    if (idx >= 0) { try { chart.timeScale().setVisibleLogicalRange({ from: idx - 30, to: idx + 20 }); } catch { /* none */ } }
    panel();
  }

  // the whole trade on screen: from a little before the line's first point to now / the exit
  function frame(whole = false) {
    if (!st) return;
    // the price axis follows the candles again (a finger on it on a phone fixes its range: owner 16 Dec 2026)
    if (typeof candles !== "undefined" && candles) candles.priceScale().applyOptions({ autoScale: true });
    const f = st.story.frame, sec = TFS.find(([n]) => n === S.tf)[1];
    // by candle count from the frame's start, the whole trade's width: in Replay the candles then appear left to right
    // at their normal size instead of a few giant ones
    // big candles start just before the line's first point; "Whole trade" from the frame's start
    // where the setup starts: its first drawn point (a trendline's point 1, EMA5's first gap candle)
    // or where its engine says to look first (focus_ms: FVG's CHoCH candle, with the FVG and the limit just after it)
    const starts = st.story.focus_ms ? [st.story.focus_ms] : [...st.story.touches.map((t) => t.ms), ...st.story.lines.map((l) => l.points[0][0])];
    const anchor = whole || !starts.length ? f.from_ms : Math.min(...starts) - 3 * st.story.tf_ms;
    const drawn = S.drawn || [], found = drawn.findIndex((d) => d.t >= Math.max(anchor, f.from_ms) / 1000);
    const i0 = found >= 0 ? found : drawn.length;  // Replay at the start: the frame's first candle is the next one to come
    // hours the chart leaves out (a weekend, the daily break) take no width: once the end is drawn, count its candles
    const n = drawn.length && (drawn[drawn.length - 1].t + sec) * 1000 >= f.to_ms ? drawn.filter((d) => d.t * 1000 <= f.to_ms).length - i0 : Math.ceil((f.to_ms - f.from_ms) / 1000 / sec);
    // the chart's default candle size (owner 19 Nov: big candles, never squeezed): as many candles as fit at ~18 px;
    // "Whole trade" fits the whole trade instead
    const big = Math.max(ChartNav.MIN_BARS, Math.round(chart.timeScale().width() / ChartNav.PX_PER_BAR));
    const span = whole ? Math.max(n, 30) + 16 : big;
    if (drawn.length) { try { chart.timeScale().setVisibleLogicalRange({ from: i0 - (whole ? 10 : 1), to: i0 - (whole ? 10 : 1) + span }); return; } catch { /* below */ } }
    try { chart.timeScale().setVisibleRange({ from: f.from_ms / 1000 + IST, to: Math.min(f.to_ms / 1000, S.asOf) + 6 * sec + IST }); } catch { /* outside the loaded data */ }
  }

  // the finest timeframe whose loaded candles reach back to `ms` (Live holds 4 h of 1M, 8 h of 3M, 2 days of 15M)
  function tfFor(ms, want) {
    const order = ["1M", "3M", "5M", "15M", "1H"], i = Math.max(0, order.indexOf(want));
    for (const tf of order.slice(i)) {
      const b = (S.day && S.day.bars[tf]) || [];
      if (b.length && b[0].t <= ms / 1000) return tf;
    }
    return "15M";
  }

  // owner 6 Dec 2026 ("I clicked on step 1 but the chart is not moving"): a step on another day than the loaded one (a
  // weeks-long trade) opens that day in Replay first, to its end, so its candle is there and drawn; the story stays open
  async function ensureDay(ms) {
    const t = ms / 1000, bars = (S.day && S.day.bars["1H"]) || [];
    if (S.day && seen(ms) && bars.some((b) => b.t <= t && t < b.ct)) return true;
    // a phone's step line: the hour still forming has no 1H candle yet, the smaller ones reach back to the step; Live stays Live
    if (S.day && seen(ms) && typeof Legs !== "undefined" && Legs.telling() && (S.day.bars[S.tf] || []).some((b) => b.t <= t) && t >= (S.day.bars[S.tf][0] || {}).t) return true;
    const settle = () => new Promise((r) => requestAnimationFrame(() => setTimeout(r, 150)));  // after loadDay's own fit (as replay())
    const keep = st, d = new Date(ms).toISOString().slice(0, 10);
    cover(`Opening ${new Date(ms + 19800000).toUTCString().slice(0, 11)} for this step…`);
    let ok = false;
    try { ok = await loadDay(d); } finally { cover(null); }
    st = keep;
    if (!st) return false;
    S.view = "story"; document.body.classList.add("story");
    if (!ok) { note("That day could not be opened: the step is told in the list."); setTimeout(panel, 2500); }
    else {
      await settle();
      if (!((S.day.bars || {})["1H"] || []).length) cover(`No NIFTY candles on ${new Date(ms + 19800000).toUTCString().slice(0, 16)} in the database: the step is told in the list.`);
    }
    return ok;
  }

  // one step from the list: its candle, on the right timeframe, zoomed and marked
  async function focus(i) {
    if (!st) return;
    const s = st.story.steps[i];
    st.sel = i; st.hsel = null;
    await ensureDay(s.at || s.ms);
    if (!st) return;
    const ph = typeof Legs !== "undefined" && Legs.telling(), tf = tfFor(s.at || s.ms, ph ? S.tf : s.tf);  // a phone's step line keeps the candle size it stands on
    if (tf !== S.tf) selectTfFromPanel(tf);
    render();
    const at = (s.at || s.ms) / 1000, idx = (S.drawn || []).findIndex((d) => d.t <= at && at < d.t + TFS.find(([n]) => n === S.tf)[1]);
    const n = ph ? Math.round(chart.timeScale().width() / ChartNav.PX_PER_BAR) : 0;
    if (idx >= 0) { try { chart.timeScale().setVisibleLogicalRange(ph ? { from: idx - n * 0.65, to: idx + n * 0.35 } : { from: idx - 40, to: idx + 25 }); } catch { /* none */ } }
    panel();
  }

  // Replay from the setup (owner 1 Dec: "I click replay, nothing happens"): the day opens a few candles before the story's
  // first step, those candles sit at the left at the normal size with room for the story on the right, and it plays.
  // play = false (a story link, owner 10 Dec 2026: "a story opens in Replay"): the same start, Play one tap away
  let replayRun = 0;  // a newer action (● Live, another story, closing) ends a replay still waiting for its day
  // a story link or the header's 📖 (owner 10 Dec 2026, mockup 108): open the story, then its first step in Replay with
  // Play one tap away — unless the trader acted first (● Live while the story was still loading)
  async function openReplay(id) {
    const run = ++replayRun;
    const ok = await open(id);
    if (ok && run === replayRun) await replay(false);
    return ok;
  }
  async function replay(play = true) {
    if (!st) return;
    const run = ++replayRun;
    const first = st.story.steps.find((x) => x.n) || st.story.steps[0];
    const t0 = first.at || first.ms, d = new Date(t0).toISOString().slice(0, 10);  // the first step's UTC day
    const start = Math.max(t0 - 8 * st.story.tf_ms, Date.parse(d + "T00:00:00Z"));
    const keep = { ...st };
    // right after a viewer restart the day's facts take a few minutes to build (503): say so, retry, then play
    let ok = false;
    for (let i = 0; i < 40 && st && st.id === keep.id && run === replayRun; i++) {
      // ● Live, or Play (a story link: Play pressed before its day arrived plays the story itself), while the day loads: the
      // trader's tap wins and the late day is dropped
      ok = await loadDay(d, start / 1000 + 60, false, () => run === replayRun && (play || !S.timer));
      if (ok || run !== replayRun || (!play && S.timer)) break;
      cover(`Replay is getting ready (the day is being prepared on the server). Trying again… ${i ? `(${i * 10} s)` : ""}`);
      const pn = document.querySelector("#storypanel .stbtns");
      if (pn && !pn.querySelector(".stwait")) pn.insertAdjacentHTML("beforeend", '<span class="stwait">Replay is getting ready… it starts by itself.</span>');
      await new Promise((r) => setTimeout(r, 10000));
    }
    cover(null);
    if (run !== replayRun || (!play && S.timer)) return;
    if (ok) {
      // a step soon after the open (NIFTY 09:40, 5M): eight candles before it reach back before 09:15, where the day has no
      // candle and the chart would stand empty; the clock starts on the day's own candles instead
      const own = ((S.day.bars || {})[st.story.tf] || []).filter((b) => b.t < t0 / 1000);
      if (own.length && own[Math.max(0, own.length - 8)].t > start / 1000) setAsOfSec(own[Math.max(0, own.length - 8)].ct);
      st = keep; st.sel = null; S.view = "story"; document.body.classList.add("story");
      if (S.tf !== st.story.tf) selectTfFromPanel(st.story.tf);
      render(); panel();
      requestAnimationFrame(() => setTimeout(() => {  // after loadDay's own fit, which the chart applies a moment later
        const n = (S.drawn || []).length, big = Math.max(ChartNav.MIN_BARS, Math.round(chart.timeScale().width() / ChartNav.PX_PER_BAR));
        try { chart.timeScale().setVisibleLogicalRange({ from: n - 10, to: n - 10 + big }); } catch { frame(); }
        if (play && !S.timer && $("play")) $("play").click();  // play: the story unfolds candle by candle
      }, 120));
    }
  }

  // ---- what the chart draws ----
  function marks(barAt) {
    if (!on() || st.story.numbered) return [];  // doc 102: numbered marks are drawn on the canvas (draw)
    const s = st.story, out = [], short = s.side === "short";
    const add = (ms, position, color, shape, text, tip) => { const b = barAt(ms / 1000 + 1); if (b && seen(ms)) out.push({ time: b.t + IST, position, color, shape, text, tip }); };
    if (st.layers.has("steps")) {
      s.steps.forEach((x, i) => {  // the steps the drawing does not already name: the R steps, trail moves and the result
        if (["Now", "Setup ready", "In the trade", "Return candle", "Would be ready (near miss)", "Would be in the trade", "CHoCH", "Setup · place the limit"].includes(x.step)) return;
        const pos = x.step === "Setup ready" ? (short ? "aboveBar" : "belowBar") : (short ? "belowBar" : "aboveBar");
        add(x.at || x.ms, pos, i === st.sel ? C.sel : x.step === "Result" ? C.exit : /R reached|Trail/.test(x.step) ? C.r : x.step === "In the trade" ? C.entry : C.brk,
          x.step === "Setup ready" ? "arrowDown" : "circle", x.step === "Setup ready" ? "Setup" : x.step === "In the trade" ? "Entry" : x.step.replace(" reached", ""),
          `${hm(x.at || x.ms)} IST · ${x.step}: ${x.text}`);
      });
    }
    return out;
  }

  function lines() {
    if (!on() || (typeof Legs !== "undefined" && Legs.telling())) return;
    // doc 102: a numbered story keeps only the axis labels; its levels are drawn from their source candle to their end candle
    const s = st.story, add = (price, color, title, style = 0) => S.lines.push(candles.createPriceLine({ price: +price, color, lineWidth: 1, lineStyle: style, axisLabelVisible: true,
      lineVisible: !s.numbered, title: s.numbered ? "" : title }));
    if (st.layers.has("trade")) {
      const e = s.levels.find((l) => l.kind === "entry");
      if (e && seen(e.from_ms)) add(e.price, C.entry, "Entry");
      const now = s.now && seen(s.now.ms) ? s.now : null;
      const last = [...s.path].reverse().find((p) => seen(p.from_ms));
      if (last) add(last.price, C.sl, now ? "SL now" : "SL", 2);
    }
    if (st.layers.has("setup") && s.strategy === "trend200") { const ln = s.lines.find((l) => l.kind === "trend"); if (ln && seen(ln.points[0][0])) add(ln.points[0][1], C.line, "Line", 2); }
  }

  function draw(ctx, X, paneW, paneH) {
    if (!on()) return;
    if (typeof Legs !== "undefined" && Legs.telling()) { sign(ctx); updatePos(); follow(); return; }  // a phone: legs.js draws the strikes and the numbered steps, the money stands under the candles
    const s = st.story, Y = (p) => candles.priceToCoordinate(+p), tip = (x, y, w, h, t) => t && S.hoverBoxes.push({ x, y, w, h, tip: t });
    const xs = (ms) => X(ms / 1000), clip = (ms) => (seen(ms) ? ms : S.asOf * 1000);
    // doc 102 (owner 1 Dec): a mark lives on its candle, a level on its own time span — off screen, nothing is drawn
    // (labels used to be pushed inside the chart and piled up when scrolled away from the story)
    // the trade's own page on a narrow chart: its card tells the rest in words, so only the names that say something new stand
    // between the candles (owner 30 Dec 2026: the chart is the main thing)
    const lean = opt.quiet && paneW < 500;
    const onX = (x) => x !== null && x >= -12 && x <= paneW + 12;
    const span = (a, b) => a !== null && (b === null ? paneW : b) >= 0 && a <= paneW;
    ctx.save();
    ctx.font = "600 11px Geist, Inter, Segoe UI, sans-serif"; ctx.textBaseline = "middle";
    // a label in a chip; `left` = it ends at x (sits left of the point), so it never covers the candles after it
    const placed = [];  // labels already drawn: a new one moves up / down until it overlaps none
    const label = (text, x, y, color, above = true, left = false) => {
      if (y < -4 || y > (paneH || 9999) + 4) return;  // its point is off the chart: the edge chip speaks for it
      const w = ctx.measureText(text).width + 10, at = (l) => Math.max(4, Math.min(l ? x - w - 4 : x, paneW - w - 4));  // always inside the chart
      let xx = at(left);
      let yy = Math.max(10, Math.min(above ? y - 13 : y + 13, (paneH || 9999) - 10));  // never cut at the top or bottom
      const near = [0, 18, -18, 36, -36, 54, -54, 72], on = (a, t) => placed.filter((r) => a < r.x + r.w && a + w > r.x && t - 8 < r.y + r.h && t + 8 > r.y).length;
      let best = null;  // the first free spot on its side of the point, then on the other side, then further off; on a full chart the least covered
      for (const [a, dy] of [...near.map((d) => [xx, d]), ...near.map((d) => [at(!left), d]), ...[-72, 90, -90, 108, -108].map((d) => [xx, d])]) {
        const t = yy + dy;
        if (t < 8 || t > (paneH || 9999) - 8) continue;  // never pushed off the chart
        const n = on(a, t);
        if (!best || n < best[2]) best = [a, t, n];
        if (!n) break;
      }
      if (best) [xx, yy] = best;
      placed.push({ x: xx, y: yy - 8, w, h: 16 });
      // the chip is the chart's own panel colour in both themes, so the token text reads on it (owner 16 Dec: in light
      // mode the chips were near-black with dark text, unreadable)
      ctx.fillStyle = PAL.a("s1", 0.94); ctx.fillRect(xx, yy - 8, w, 16);
      ctx.strokeStyle = color; ctx.lineWidth = 1; ctx.strokeRect(xx + 0.5, yy - 7.5, w - 1, 15);
      ctx.fillStyle = color; ctx.fillText(text, xx + 5, yy);
    };
    // a step's numbered dot (drawn last): where it sits, so the labels are placed clear of it (owner 16 Dec 2026: labels
    // were covered by the dots and by each other on a phone)
    const stepSec = (TFS.find(([n]) => n === S.tf) || [0, 60])[1] * 1000;
    const dotAt = (x) => {
      if (x.price == null) return null;
      const t = x.at || x.ms, x0 = xs(t), py = Y(x.price);
      if (x0 === null || py === null) return null;
      const cx = x0 + Math.max(4, (xs(t + stepSec) || x0 + 8) - x0) / 2;
      return onX(cx) ? [cx, x.pos === "above" ? py - 16 : py + 16] : null;
    };
    if (s.numbered) for (const x of seenSteps()) { const d = dotAt(x); if (d) placed.push({ x: d[0] - 11, y: d[1] - 11, w: 22, h: 22 }); }
    if (st.layers.has("ema")) s.series.forEach((ln, i) => {  // the rule's own lines (EMA200, the builder's EMA / SMA / Supertrend / bands)
      const col = ln.tone ? PAL.k(ln.tone) : C.ema;
      const shown = ln.points.filter(([ms]) => seen(ms));
      const pts = shown.map(([ms, v]) => [xs(ms - s.tf_ms), Y(v)]).filter(([x, y]) => x !== null && y !== null);
      if (pts.length > 1) {
        ctx.strokeStyle = col; ctx.lineWidth = 1.5; ctx.setLineDash([]); ctx.beginPath();
        pts.forEach(([x, y], k) => (k ? ctx.lineTo(x, y) : ctx.moveTo(x, y))); ctx.stroke();
        const [lx, ly] = pts[pts.length - 1];
        const v = shown.slice(-1)[0][1], nm = ln.name;
        if (ly < 8) label(`${nm} ${v.toFixed(2)} ↑ above the chart`, paneW - 8, 14 + i * 16, col, false, true);  // far from price: say where it is
        else if (ly > paneH - 8) label(`${nm} ${v.toFixed(2)} ↓ below the chart`, paneW - 8, paneH - 30 - i * 16, col, false, true);
        else label(nm, Math.min(lx + 4, paneW - 70), ly, col, false);
      }
    });
    if (st.layers.has("setup")) {
      for (const t of s.touches) {  // the line's dots are taken space: labels go around them
        const x = seen(t.ms) ? xs(t.ms + s.tf_ms / 2) : null, y = Y(t.price);
        if (onX(x) && y !== null) placed.push({ x: x - 9, y: y - 9, w: 18, h: 18 });
      }
      for (const ln of s.lines) {  // the trendline: a segment from its first point to the break, through the candles that made it
        const [a, pa] = ln.points[0], many = !!ln.path;
        if (!seen(ln.show_ms || a)) continue;  // a line drawn from confirmed swings shows once it is known
        const got = many ? ln.path.filter(([ms]) => seen(ms)) : ln.points, [b, pb] = got[got.length - 1];  // path: a sloping line, one point a candle (points = its two ends)
        const x1 = xs(a), x2 = xs(clip(b)), y1 = Y(pa), y2 = Y(pb);
        if (x1 === null || x2 === null || y1 === null || y2 === null || !span(Math.min(x1, x2), Math.max(x1, x2))) continue;
        const lvl = ln.kind === "level", lc = ln.color ? PAL.k(ln.color) : lvl ? (/^Cancel/.test(ln.label) ? PAL.k("chart-orange") : PAL.k("chart-violet")) : C.line;
        ctx.strokeStyle = lc; ctx.lineWidth = lvl ? 1.5 : 2.5; ctx.setLineDash(ln.dash ? [5, 4] : []);
        ctx.beginPath(); ctx.moveTo(x1, y1);
        if (many) for (const [ms, v] of got) { const x = xs(ms), y = Y(v); if (x !== null && y !== null) ctx.lineTo(x, y); }
        ctx.lineTo(x2, y2); ctx.stroke(); ctx.setLineDash([]);
        if (lvl) { label(ln.color && paneW < 500 ? shortName(ln.label) : ln.label, x2 + 4, y1 + 13, lc, true); tip(Math.min(x1, x2), y1 - 5, Math.abs(x2 - x1) + 4, 10, ln.tip); continue; }
        // its name on the open side (under a sell's support line, over a buy's resistance), where no candle is yet
        const lx = s.strategy === "trend200" ? x1 : (x1 + x2) / 2 - 40;  // a trendline names itself at point 1; a structure level in its middle
        label(ln.label, lx, s.side === "short" ? Math.max(y1, y2) + 6 : Math.min(y1, y2) - 6, ln.color ? lc : C.line, s.side !== "short");
        tip(Math.min(x1, x2), Math.min(y1, y2) - 4, Math.abs(x2 - x1), Math.abs(y2 - y1) + 8, ln.tip);
      }
      for (const t of s.numbered ? [] : s.touches) {  // ●1 ●2: the swings that made the line; "wick": through it without a close beyond
        if (!seen(t.ms)) continue;
        const x = xs(t.ms + s.tf_ms / 2), y = Y(t.price);
        if (!onX(x) || y === null) continue;
        const wick = t.label === "wick", num = t.label.startsWith("●"), under = /^g /.test(t.label), n = t.label.replace("●", "");
        const dc = wick || under ? PAL.a("ink-2", 0.95) : num ? C.touch : PAL.k("hold");
        ctx.beginPath(); ctx.arc(x, y, num ? 8 : 5, 0, 2 * Math.PI);
        ctx.fillStyle = dc; ctx.fill();
        ctx.strokeStyle = PAL.k("s1"); ctx.lineWidth = 1.5; ctx.stroke();
        if (num) { ctx.fillStyle = PAL.k("s1"); ctx.fillText(n, x - ctx.measureText(n).width / 2, y + 0.5); }  // the point's number inside its dot
        else label(wick ? "wick, no close" : t.label, x - 12, y, wick || under ? PAL.k("ink-2") : PAL.k("hold"), t.pos !== "below");
        tip(x - 9, y - 9, 18, 18, t.tip);
      }
      for (const b of s.boxes || []) {  // a zone the setup trades from (FVG after CHoCH: the 3M fair value gap; a marked session)
        if (!seen(b.show_ms || b.from_ms)) continue;  // a session's range shows once it has ended (never before it is known)
        const x1 = xs(b.from_ms), x2 = xs(clip(b.to_ms)), yt = Y(b.high), yb = Y(b.low);
        if (x1 === null || yt === null || yb === null || !span(x1, x2)) continue;
        const w = Math.max((x2 === null ? paneW : x2) - x1, 8), y = Math.min(yt, yb), h = Math.max(Math.abs(yb - yt), 3);
        ctx.fillStyle = PAL.a("chart-purple", 0.20); ctx.fillRect(x1, y, w, h);
        ctx.strokeStyle = PAL.k("chart-purple"); ctx.lineWidth = 1.5; ctx.setLineDash([]); ctx.strokeRect(x1 + 0.5, y + 0.5, w, h);
        label(b.label, x1, s.side === "short" ? y + h : y, PAL.k("chart-purple"), s.side !== "short");
        tip(x1, y, w, h, b.tip);
      }
      for (const c of s.candles) {  // the candle that broke the line, outlined
        if (!seen(c.ms)) continue;
        const bar = c.high != null ? { h: c.high, l: c.low } : (S.day.bars["15M"] || []).find((b) => b.t * 1000 === c.ms);
        const x1 = xs(c.ms), x2 = xs(Math.min(c.ms + c.tf_ms, S.asOf * 1000));
        if (!bar || x1 === null || x2 === null || !span(x1, x2)) continue;
        const yh = Y(bar.h), yl = Y(bar.l), cc = c.kind === "return" ? PAL.k("chart-violet") : c.kind === "confirm" ? PAL.k("chart-sky") : C.brk;
        if (yh === null || yl === null) continue;
        const w = Math.max(x2 - x1, 8), xx = x2 - x1 < 8 ? x1 - 4 : x1;
        const wide = c.tf_ms > TFS.find(([n]) => n === S.tf)[1] * 1000;  // e.g. a 15M candle on the 3M chart: it spans several candles
        if (!wide) { ctx.globalAlpha = 0.14; ctx.fillStyle = cc; ctx.fillRect(xx - 2, yh - 4, w + 4, yl - yh + 8); ctx.globalAlpha = 1; }
        ctx.strokeStyle = cc; ctx.lineWidth = wide ? 1.5 : 2; ctx.setLineDash(wide ? [5, 3] : []); ctx.strokeRect(xx - 2, yh - 4, w + 4, yl - yh + 8); ctx.setLineDash([]);
        if (lean) { /* the outline says which candle */ }
        else if (c.kind === "break") label(c.label, xx - 4, (yh + yl) / 2 + 13, cc, true, true);  // left of the candle: the line's open side is clear there
        else label(c.label, xx - 2, s.side === "short" ? yl + 4 : yh - 4, cc, s.side !== "short");
        tip(xx - 2, yh - 4, w + 4, yl - yh + 8, c.tip);
      }
    }
    if (st.layers.has("trade")) {
      const sl = s.levels.find((l) => l.kind === "sl"), en = s.levels.find((l) => l.kind === "entry");
      if (sl && sl.origin && seen(sl.origin.ms)) {  // the first SL from the candle it comes from: a dot on that candle's high / low, then the level
        const ox = xs(sl.origin.ms), oy = Y(sl.origin.price), y = Y(sl.price), xe = xs(clip(sl.to_ms));
        if (ox !== null && oy !== null && y !== null && span(ox, xe)) {
          ctx.fillStyle = C.sl; ctx.beginPath(); ctx.arc(ox, oy, 4, 0, 2 * Math.PI); ctx.fill();
          ctx.strokeStyle = C.sl; ctx.lineWidth = 1; ctx.setLineDash([2, 2]); ctx.beginPath(); ctx.moveTo(ox, oy); ctx.lineTo(ox, y); ctx.stroke();
          ctx.lineWidth = 2; ctx.setLineDash([]); ctx.beginPath(); ctx.moveTo(ox, y); ctx.lineTo(xe === null ? paneW : xe, y); ctx.stroke();
          label(sl.label, ox, y, C.sl, s.side === "short");
          tip(ox - 6, Math.min(oy, y) - 6, Math.max((xe || paneW) - ox, 12), Math.abs(y - oy) + 12, sl.tip);
        }
      } else if (sl && seen(sl.from_ms)) {  // an SL from a rule, not a candle (the Asia box: 1.5 ATR): its name where it starts; the path draws it
        const x = xs(sl.from_ms), y = Y(sl.price), xe = xs(clip(sl.to_ms));
        if (x !== null && y !== null && !s.path.length && span(x, xe)) {  // no path (a builder rule): the level itself, or the trade shows no SL at all
          ctx.strokeStyle = C.sl; ctx.lineWidth = 2; ctx.setLineDash([]); ctx.beginPath(); ctx.moveTo(x, y); ctx.lineTo(xe === null ? paneW : xe, y); ctx.stroke();
        }
        if (x !== null && y !== null && onX(x)) label(sl.label, x, y, C.sl, s.side === "short");
      }
      if (en && seen(en.from_ms)) {
        const x1 = xs(en.from_ms), x2 = xs(clip(en.to_ms)), y = Y(en.price);
        if (x1 !== null && y !== null && span(x1, x2)) {
          ctx.strokeStyle = en.pending ? PAL.k("hold") : C.entry; ctx.lineWidth = 2; ctx.setLineDash(en.pending ? [8, 5] : []);  // doc 102: a limit not filled is dashed
          ctx.beginPath(); ctx.moveTo(x1, y); ctx.lineTo(x2 === null ? paneW : x2, y); ctx.stroke(); ctx.setLineDash([]);
          label(en.label, x1, y + 13, C.entry, true, true);
          tip(x1, y - 5, Math.max((x2 || paneW) - x1, 12), 10, en.tip);
        }
      }
      let prev = null;
      for (const p of s.path) {  // the SL as it moved: a step line, each step with its reason
        if (!seen(p.from_ms)) break;
        const x1 = xs(p.from_ms), x2 = xs(clip(p.to_ms)), y = Y(p.price);
        if (x1 === null || y === null || !span(x1, x2)) { prev = y; continue; }
        ctx.strokeStyle = C.sl; ctx.lineWidth = 2; ctx.setLineDash([6, 3]);
        if (prev) { ctx.beginPath(); ctx.moveTo(x1, prev); ctx.lineTo(x1, y); ctx.stroke(); }
        ctx.beginPath(); ctx.moveTo(x1, y); ctx.lineTo(x2 === null ? paneW : x2, y); ctx.stroke();
        if (prev) label(p.label, x1 + 3, y, C.sl, s.side === "short");
        tip(x1, y - 5, Math.max((x2 || paneW) - x1, 12), 10, p.tip);
        prev = y;
      }
      ctx.setLineDash([]);
      const ex = s.levels.find((l) => l.kind === "exit");
      if (ex && seen(ex.from_ms)) { const x = xs(ex.from_ms), y = Y(ex.price); if (onX(x) && y !== null) { ctx.fillStyle = C.exit; ctx.beginPath(); ctx.arc(x, y, 5, 0, 2 * Math.PI); ctx.fill(); if (!opt.quiet || !s.levels.some((l) => l !== ex && l.kind !== "entry" && +l.price === +ex.price)) label(ex.label, x + 6, y, C.exit); tip(x - 6, y - 6, 12, 12, ex.tip); } }
      if (s.now && S.mode === "live") {
        const x = xs(s.now.ms), y = Y(s.now.price);
        if (x !== null && y !== null) { label(`now ${s.now.r >= 0 ? "+" : ""}${s.now.r.toFixed(2)}R`, Math.min(x + 8, paneW - 90), y, C.now, false); }
      }
    }
    if (st.layers.has("r")) {
      for (const l of s.levels.filter((x) => /^r\d$/.test(x.kind) || isTarget(x))) {  // 1R 2R 3R (where the plan moves the SL) or a fixed target
        if (!seen(l.from_ms)) continue;
        const x1 = xs(l.from_ms), x2 = xs(clip(l.to_ms)), y = Y(l.price);
        if (x1 === null || y === null || !span(x1, x2)) continue;
        ctx.strokeStyle = isTarget(l) ? C.r : PAL.a("up", 0.55); ctx.lineWidth = isTarget(l) ? 2 : 1; ctx.setLineDash(isTarget(l) ? [] : [3, 4]);
        ctx.beginPath(); ctx.moveTo(x1, y); ctx.lineTo(x2 === null ? paneW : x2, y); ctx.stroke(); ctx.setLineDash([]);
        label(l.label, Math.max(x1, (x2 || paneW) - 80), y, C.r, false);
        tip(x1, y - 4, Math.max((x2 || paneW) - x1, 12), 8, l.tip);
      }
    }
    if (st.layers.has("trade") || st.layers.has("r")) {  // a level beyond the candles: a chip at the edge says where it is
      const narrow = paneW < 500, now = [...s.path].reverse().find((p) => seen(p.from_ms));
      // only what matters off-screen: the SL in force and a fixed target (not every R step), never over the volume bars
      const live = (l) => span(xs(l.from_ms), xs(clip(l.to_ms)));  // a level only speaks while its own time is on screen
      const far = [...s.levels.filter((l) => seen(l.from_ms) && live(l) && ((st.layers.has("r") && isTarget(l)) || (st.layers.has("trade") && l.kind === "sl" && !s.path.length))),
        ...(now && st.layers.has("trade") ? [{ kind: "sl", price: now.price, label: now.label }] : []),
        ...(st.layers.has("setup") ? farLevels(s.lines.filter((l) => l.kind === "level" && l.color && !(lean && l.dash) && seen(l.show_ms || l.points[0][0])), Y, paneH, narrow ? 1 : 2) : [])];
      const off = far.filter((l) => { const y = Y(l.price); return y !== null && (y < 0 || y > paneH); });
      const bars = off.length && candles.data ? candles.data().map((b) => ({ x: X(b.time - IST), y: Y(b.high), b: Y(b.low) }))
        .filter((r) => r.x !== null && r.x > -12 && r.x < paneW + 12) : [];
      const kept = [...placed, { x: 0, y: 0, w: 230, h: (s.position ? 56 : 36) + floatH() }];  // the "Now · step" line is drawn last, top left
      const hits = (x, y, w) => 100 * kept.filter((r) => x < r.x + r.w && x + w > r.x && y - 8 < r.y + r.h && y + 8 > r.y).length
        + bars.filter((r) => x < r.x + 8 && x + w > r.x && y - 10 < r.b && y + 10 > r.y).length;
      for (const l of off) {  // the first spot near that edge, right then left, clear of the candles and the other labels; else the clearest
        const above = Y(l.price) < 0, text = farText(l, above, narrow), w = ctx.measureText(text).width + 10;
        const rows = above ? [14, 32, 50, 68, 86, 104] : [0, 18, 36, 54, 72].map((d) => paneH * 0.72 + d).filter((y) => y < paneH - 10);
        const [x, y] = rows.flatMap((r) => [[paneW - w - 8, r], [8, r]]).map(([a, r]) => [Math.max(4, a), r, hits(Math.max(4, a), r, w)]).reduce((a, b) => (b[2] < a[2] ? b : a));
        label(text, x, above ? y + 13 : y - 13, l.color ? PAL.k(l.color) : l.kind === "sl" ? C.sl : C.r, above);
      }
    }
    if (s.numbered) {  // doc 102: every step a numbered mark on its candle; Simple labels only the current phase's
      const cur = curStep();
      for (const x of seenSteps()) {
        const d = dotAt(x);
        if (!d) continue;
        const t = x.at || x.ms, [cx, yy] = d;
        // owner 6 Dec 2026 ("where is point 1 2 3?"): every step keeps its number on its candle; Simple only dims the
        // other phases' marks (they were 4 px dots without a number, so a finished story showed its last phase only)
        const dim = st.simple && cur && x.phase !== cur.phase && st.sel !== s.steps.indexOf(x);
        const c = x.ring ? PAL.k("hold") : x.phase === "forming" ? PAL.k("chart-violet") : x.phase === "setup" ? PAL.k("chart-pink") : PAL.k("ink-2");
        ctx.globalAlpha = dim ? 0.7 : 1;
        ctx.beginPath(); ctx.arc(cx, yy, 9, 0, 2 * Math.PI); ctx.fillStyle = c; ctx.fill();
        ctx.strokeStyle = PAL.k("s1"); ctx.lineWidth = 2; ctx.stroke();
        const n = String(x.n); ctx.fillStyle = PAL.k("s1"); ctx.fillText(n, cx - ctx.measureText(n).width / 2, yy + 0.5);
        ctx.globalAlpha = 1;
        tip(cx - 10, yy - 10, 20, 20, `${x.n} · ${x.step} · ${hm(t)} IST · ${x.price}\nWhy: ${x.text}${x.next ? `\nNext: ${x.next}` : ""}`);
      }
    }
    sign(ctx);
    if (s.position) {  // the P&L at the replay time on the chart itself (the phone keeps the panel in a sheet)
      const P = s.position, t = Math.min(S.asOf * 1000 + 60000, Date.now()), lp = livePaper();
      if (multi(s)) {
        const L = Legs.norm(P), at = Legs.now(), ended = L.end_ms != null && at >= L.end_ms, net = ended ? L.net_inr : Legs.liveNet(st.id), v = net != null ? net : Legs.sum(L, at).t;
        if (at >= L.start_ms) label(`${ended ? "Result" : "P&L now"} ${Legs.inr(v)} ${net != null ? "after" : "before"} charges`, 8, 14 + floatH(), v < 0 ? PAL.k("stop") : PAL.k("go"), false);
      } else if (lp && lp.net_inr != null) label(`P&L now ${inr(lp.net_inr)} after charges`, 8, 14 + floatH(), lp.net_inr < 0 ? PAL.k("stop") : PAL.k("go"), false);
      else if (t >= P.start_ms) {
        const ended = P.end_ms != null && t >= P.end_ms, v = ended && P.net != null ? P.net : pnlAt(P, t);
        if (v != null) label(`${ended ? "Result" : "P&L now"} ${inr(v * P.lot)}${ended ? " after charges" : ""}`, 8, 14 + floatH(), v < 0 ? PAL.k("stop") : PAL.k("go"), false);
      }
      updatePos();
    }
    // owner 7 Dec 2026 ("where is it playing what?"): in Replay the chart says which step of the story the clock is at
    if (S.mode !== "live" && !opt.quiet) {
      const cur = curStep(), tot = s.steps.filter((x) => x.n).length;
      const txt = cur ? `${S.timer ? "▶ Playing" : "Now"} · step ${cur.n} of ${tot} · ${cur.step} · ${cur.when || hm(cur.at || cur.ms) + " IST"}`
        : `${S.timer ? "▶ Playing" : "Now"} · before step 1 · ${new Date(S.asOf * 1000 + 19800000).toISOString().slice(5, 16).replace("T", " ")} IST`;
      label(txt, 8, (s.position ? 34 : 14) + floatH(), PAL.k("accent"), false);
    }
    follow();
    const sel = st.sel != null ? s.steps[st.sel] : st.hsel != null ? { at: st.hsel } : null;  // the step / hour picked in the list: a band on its candle
    if (sel) {
      const x = xs(sel.at || sel.ms);
      if (x !== null) { ctx.fillStyle = PAL.a("accent", 0.16); ctx.fillRect(x - 6, 0, 12, ctx.canvas.height); }
    }
    ctx.restore();
  }

  // doc 102: when the story is off screen, a small button brings it back. It stands in the empty corner under the price axis,
  // beside the times: the old strip in the middle of the chart covered the candles (owner 30 Dec 2026, every chart)
  function sign(ctx) {
    let el = document.getElementById("storysign");
    const steps = on() ? st.story.steps.filter((x) => x.n && seen(x.at || x.ms)) : [];
    let side = null, text = "";
    if (steps.length) {
      let vr = null;
      try { vr = chart.timeScale().getVisibleRange(); } catch { /* none */ }
      const t0 = (steps[0].at || steps[0].ms) / 1000 + IST, t1 = (steps[steps.length - 1].at || steps[steps.length - 1].ms) / 1000 + IST;
      // a story over days names its steps' days ("Wed 01 Mar · 3:30 PM"), not only a clock time
      const w0 = steps[0].when || hm(steps[0].at || steps[0].ms), w1 = steps[steps.length - 1].when || hm(steps[steps.length - 1].at || steps[steps.length - 1].ms);
      if (vr && t0 > vr.to) { side = "right"; text = `The story starts ${w0}, further right: go to it`; }
      else if (vr && t1 < vr.from) { side = "left"; text = `The story was ${w0} to ${w1}, further left: go back to it`; }
    }
    if (!side) { if (el) el.hidden = true; return; }
    if (!el) {
      el = document.createElement("button");
      el.id = "storysign"; el.type = "button"; el.className = "storysign";
      el.onclick = () => start();
      (document.getElementById("chartwrap") || ctx.canvas.parentElement).appendChild(el);
    }
    el.hidden = false; el.textContent = side === "left" ? "‹ Story" : "Story ›"; el.dataset.side = side;
    el.title = text; el.setAttribute("aria-label", text);
    el.style.width = `${chart.priceScale("right").width()}px`; el.style.height = `${chart.timeScale().height()}px`;
  }

  // the signpost's tap (owner 1 Dec: "Story 06:30 must take me to the 06:30 candle"): the first step's candle at the
  // left, the story to its right at the chart's normal candle size, step 1 selected; the timeframe stays as it is
  function start() {
    if (!st) return;
    const first = st.story.steps.find((x) => x.n && seen(x.at || x.ms));
    if (!first) { frame(); return; }
    const at = (first.at || first.ms) / 1000, sec = TFS.find(([n]) => n === S.tf)[1], drawn = S.drawn || [];
    let i = drawn.findIndex((d) => d.t <= at && at < d.t + sec);
    if (i < 0) i = drawn.findIndex((d) => d.t >= at);
    st.sel = st.story.steps.indexOf(first);
    render(); panel();
    if (i < 0) { frame(); return; }
    const big = Math.max(ChartNav.MIN_BARS, Math.round(chart.timeScale().width() / ChartNav.PX_PER_BAR));
    try { chart.timeScale().setVisibleLogicalRange({ from: i - 3, to: i - 3 + big }); } catch { frame(); }
  }

  // ---- the panel ----
  function note(html) {
    const p = document.getElementById("storypanel");
    if (p) { p.hidden = false; p.innerHTML = `<div class="stnote">${html}</div>`; }
  }

  // ---- the options parts of a story (doc 104 §3, mockup 104): sent by an engine that has them, drawn only then ----
  const tone = (t) => (t > 0 ? "up" : t < 0 ? "dn" : "");
  function betHtml(s) {
    if (!s.bet || !s.bet.length) return "";
    return `<div class="stsec">The bet, in one look</div><div class="stbet">${s.bet.map((b) => `<div><span class="sttag ${esc(b.tone)}">${esc(b.tag)}</span><span>${esc(b.text)}</span></div>`).join("")}</div>`;
  }
  function resultHtml(s) {
    if (!s.result || !s.result.length) return "";
    return `<div class="stsec">Result</div><div class="stres">${s.result.map((r) => `<div><small>${esc(r.label)}</small><b class="${tone(r.tone)}">${esc(r.value)}</b><small>${esc(r.sub)}</small></div>`).join("")}</div>`;
  }
  function legsHtml(s) {
    const L = s.legs;
    if (!L || !L.rows) return "";
    const row = (r) => `<div class="stleg"><span class="sttag ${esc(r.tone)}">${esc(r.tag)}</span><b>${esc(r.name)}</b><span class="m">${esc(r.open)} → ${esc(r.close)}</span>` +
      `<span class="m">${esc(r.pts)} pts · charges ${esc(r.cost)}</span><span class="m ${tone(r.tone_v)}">${esc(r.inr)}</span></div>`;
    const tot = L.total ? `<div class="stleg tot"><span></span><b>Trade</b><span class="m">${esc(L.total.net)}</span><span class="m">${esc(L.total.pts)} pts · charges ${esc(L.total.cost)}</span><span class="m ${tone(L.total.tone_v)}">${esc(L.total.inr)}</span></div>` : "";
    return `<div class="stsec">${esc(L.title)}</div><div class="stlegs">${L.rows.map(row).join("")}${tot}</div>${L.note ? `<p class="stfoot">${esc(L.note)}</p>` : ""}`;
  }
  function wordsHtml(s) {
    if (!s.words || !s.words.length) return "";
    return `<div class="stsec">Words used here</div><dl class="stwords">${s.words.map(([k, v]) => `<dt>${esc(k)}</dt><dd>${esc(v)}</dd>`).join("")}</dl>`;
  }
  // "Your money, minute by minute" (option legs, owner 21 Dec 2026: "ui ux must be easy to understand so that analysis
  // why fails"): the money after charges at each stored option price (x = time), the limits as lines, the close point,
  // where a limit was crossed between two stored prices, and one row per stored price
  function pnlPathHtml(c) {
    const P = c.points || [];
    if (!P.length) return "";
    const W = 320, H = 150, L = 6, R = 64, T = 12, B = 18, w = W - L - R, h = H - T - B, v = (k) => `var(--${k})`;
    const t0 = P[0][0], t1 = Math.max(P[P.length - 1][0], c.close ? c.close.ms : 0);
    const vals = P.map((p) => p[1]).concat((c.guides || []).map((g) => g.v), [0], c.close ? [c.close.v] : []);
    let lo = Math.min(...vals), hi = Math.max(...vals);
    if (hi === lo) { hi += 1; lo -= 1; }
    const pad = (hi - lo) * 0.1; lo -= pad; hi += pad;
    const X = (t) => L + (t1 === t0 ? w / 2 : ((t - t0) / (t1 - t0)) * w), Y = (y) => T + ((hi - y) / (hi - lo)) * h;
    const hm = (t) => new Date(t + 19800000).toISOString().slice(11, 16);
    const lab = (x, y, t, col, a = "start") => `<text x="${x.toFixed(1)}" y="${y.toFixed(1)}" text-anchor="${a}" style="fill:${col}">${esc(t)}</text>`;
    let body = `<line x1="${L}" x2="${L + w}" y1="${Y(0).toFixed(1)}" y2="${Y(0).toFixed(1)}" style="stroke:${v("rule")}"/>` + lab(L + w + 4, Y(0) + 4, "₹0", v("ink-3"));
    (c.guides || []).forEach((g) => {
      body += `<line x1="${L}" x2="${L + w}" y1="${Y(g.v).toFixed(1)}" y2="${Y(g.v).toFixed(1)}" style="stroke:${v(g.tone)};stroke-width:1.5${g.dash ? ";stroke-dasharray:4 4" : ""}"/>` +
        lab(L + w + 4, Y(g.v) + 4, inr(g.v), v(g.tone));
    });
    body += `<polyline fill="none" points="${P.map((p) => `${X(p[0]).toFixed(1)},${Y(p[1]).toFixed(1)}`).join(" ")}" style="stroke:${v("ink")};stroke-width:2"/>`;
    P.forEach((p) => { body += `<circle cx="${X(p[0]).toFixed(1)}" cy="${Y(p[1]).toFixed(1)}" r="${P.length > 40 ? 1.8 : 3.2}" style="fill:${p[1] < 0 ? v("stop") : p[1] > 0 ? v("go") : v("ink")}"><title>${esc(hm(p[0]))} · ${esc(inr(p[1]))}</title></circle>`; });
    if (c.close) {
      const cx = X(c.close.ms), cy = Y(c.close.v), col = c.close.v < 0 ? v("stop") : v("go");
      body += `<circle cx="${cx.toFixed(1)}" cy="${cy.toFixed(1)}" r="6" style="fill:none;stroke:${col};stroke-width:2"/>` +
        // above or below the point, never on the money line (T40 24 Dec 2026: it sat on the line on a phone)
        lab(cx > L + w / 2 ? cx - 4 : cx + 4, cy - 10 > T + 8 && cy > T + h / 2 ? cy - 10 : Math.min(cy + 18, T + h - 2), c.close.label, col, cx > L + w / 2 ? "end" : "start");
    }
    body += lab(L, H - 4, hm(t0), v("ink-3")) + (t1 > t0 ? lab(L + w, H - 4, hm(t1), v("ink-3"), "end") : "");
    const legend = [`<span><i style="border-top:2px solid ${v("ink")}"></i>Your money</span>`]
      .concat((c.guides || []).map((g) => `<span><i style="border-top:2px ${g.dash ? "dashed" : "solid"} ${v(g.tone)}"></i>${esc(g.label)}</span>`)).join("");
    const T_ = c.table;
    const table = T_ && T_.rows.length ? `<details class="stpath"><summary>Every stored price (${T_.rows.length})</summary><div class="stpathwrap"><table><thead><tr>${T_.cols.map((x) => `<th>${esc(x)}</th>`).join("")}</tr></thead><tbody>` +
      T_.rows.map((r) => `<tr>${r.map((x, i) => `<td class="${i === 1 ? (x.startsWith("−") ? "dn" : x.startsWith("+") ? "up" : "") : ""}">${esc(x)}</td>`).join("")}</tr>`).join("") + "</tbody></table></div></details>" : "";
    return `<div class="stsec" id="stmoney">${esc(c.title)}</div><svg class="stchart" viewBox="0 0 ${W} ${H}" role="img" aria-label="${esc(c.title)}">${body}</svg><div class="stleg2">${legend}</div>` +
      (c.note ? `<p class="stcross" role="note">${esc(c.note)}</p>` : "") + (c.foot ? `<p class="stfoot">${esc(c.foot)}</p>` : "") + table;
  }
  // a small line chart in the panel: money by day (with / without the insurance) or the RSI with its 52 / 32 lines
  function chartHtml(c) {
    const W = 320, H = c.kind === "rsi" ? 110 : 130, L = 6, R = 44, T = 14, B = 18, w = W - L - R, h = H - T - B;
    const v = (k) => `var(--${k})`;
    if (c.kind === "pnl_path") return pnlPathHtml(c);
    if (c.kind === "prices") {  // each option over time (x = time): its fills, NSE closes and live captures
      const pts = c.series.flatMap((x) => x.points);
      if (!pts.length) return "";
      const t0 = Math.min(...pts.map((p) => p[0])), t1 = Math.max(...pts.map((p) => p[0])) || t0 + 1;
      let plo = Math.min(...pts.map((p) => p[1]).concat((c.guides || []).map((g) => g.v))), phi = Math.max(...pts.map((p) => p[1]).concat((c.guides || []).map((g) => g.v)));
      const pd = (phi - plo) * 0.1 || 1; plo -= pd; phi += pd;
      const X = (t) => L + ((t - t0) / (t1 - t0 || 1)) * w, Y = (y) => T + ((phi - y) / (phi - plo)) * h;
      const lab = (x, y, t, col, a = "start") => `<text x="${x.toFixed(1)}" y="${y.toFixed(1)}" text-anchor="${a}" style="fill:${col}">${esc(t)}</text>`;
      let body = "";
      const dp = phi - plo < 5 ? 2 : phi - plo < 50 ? 1 : 0;  // an indicator's small numbers keep their decimals
      (c.guides || []).forEach((g) => { body += `<line x1="${L}" x2="${L + w}" y1="${Y(g.v).toFixed(1)}" y2="${Y(g.v).toFixed(1)}" style="stroke:${v("ink-3")};stroke-dasharray:2 3"/>` + lab(L + 2, Y(g.v) - 3, g.label, v("ink-3")); });
      c.series.forEach((x) => {
        const col = v(x.tone);
        body += `<polyline fill="none" points="${x.points.map((p) => `${X(p[0]).toFixed(1)},${Y(p[1]).toFixed(1)}`).join(" ")}" style="stroke:${col};stroke-width:1.8${x.dash ? ";stroke-dasharray:4 3" : ""}"/>`;
        const lp = x.points[x.points.length - 1];
        if (lp) body += lab(Math.min(X(lp[0]) + 4, L + w + 4), Y(lp[1]) + 4, lp[1].toFixed(dp), col);
      });
      const oneDay = t1 - t0 < 86400000, dd = (t) => (oneDay ? hm(t) + " IST" : new Date(t + 19800000).toUTCString().slice(5, 11));
      body += lab(L, H - 4, dd(t0), v("ink-3")) + lab(L + w, H - 4, dd(t1), v("ink-3"), "end");
      const legend = c.series.map((x) => `<span><i style="border-top:2px ${x.dash ? "dashed" : "solid"} ${v(x.tone)}"></i>${esc(x.name)}</span>`).join("");
      return `<div class="stsec">${esc(c.title)}</div><svg class="stchart" viewBox="0 0 ${W} ${H}" role="img" aria-label="${esc(c.title)}">${body}</svg><div class="stleg2">${legend}</div>${c.note ? `<p class="stfoot">${esc(c.note)}</p>` : ""}`;
    }
    let body = "", vals = [], n = 0;
    if (c.kind === "money") { c.series.forEach((x) => { n = Math.max(n, x.points.length); x.points.forEach((p) => p[2] != null && vals.push(p[2])); }); vals.push(0); }
    else { n = c.points.length; vals = c.points.map((p) => p[1]).concat(c.guides.map((g) => g.v)); }
    if (n < 1 || !vals.length) return "";
    let lo = Math.min(...vals), hi = Math.max(...vals);
    if (hi === lo) { hi += 1; lo -= 1; }
    const pad = (hi - lo) * 0.12; lo -= pad; hi += pad;
    const X = (i) => L + (n === 1 ? w / 2 : (i * w) / (n - 1)), Y = (y) => T + ((hi - y) / (hi - lo)) * h;
    const lbl = (x, y, t, col, anchor = "middle") => `<text x="${x.toFixed(1)}" y="${y.toFixed(1)}" text-anchor="${anchor}" style="fill:${col}">${esc(t)}</text>`;
    const fmtK = (y) => `${y < 0 ? "−" : ""}₹${Math.abs(y) >= 1000 ? (Math.abs(y) / 1000).toFixed(Math.abs(y) >= 10000 ? 0 : 1) + "k" : Math.abs(Math.round(y))}`;
    if (c.kind === "money") {
      body += `<line x1="${L}" x2="${L + w}" y1="${Y(0)}" y2="${Y(0)}" style="stroke:${v("rule")}"/>` + lbl(L, Y(0) - 4, "₹0", v("ink-3"), "start");
      c.series.forEach((x) => {
        const pts = x.points.map((p, i) => (p[2] == null ? null : [X(i), Y(p[2])])).filter(Boolean);
        if (!pts.length) return;
        const col = v(x.tone === "ink" ? "ink" : x.tone);
        body += `<polyline fill="none" points="${pts.map((q) => q.map((z) => z.toFixed(1)).join(",")).join(" ")}" style="stroke:${col};stroke-width:${x.dash ? 1.5 : 2.5}${x.dash ? ";stroke-dasharray:5 4" : ""}"/>`;
        const last = x.points.length - 1, lp = x.points[last];
        if (lp[2] != null) body += lbl(Math.min(X(last), L + w) + 4, Y(lp[2]) + 4, fmtK(lp[2]), lp[2] < 0 ? v("stop") : lp[2] > 0 ? v("go") : v("ink"), "start");
        if (!x.dash) x.points.forEach((p, i) => { if (p[2] != null) body += `<circle cx="${X(i).toFixed(1)}" cy="${Y(p[2]).toFixed(1)}" r="${n > 12 ? 1.8 : 3.5}" style="fill:${p[2] < 0 ? v("stop") : p[2] > 0 ? v("go") : v("ink")}"/>`; });
      });
      const first = c.series[0].points[0], lastp = c.series[0].points[n - 1];
      body += lbl(L, H - 4, first[1].split(" · ")[0], v("ink-3"), "start") + (n > 1 ? lbl(L + w, H - 4, lastp[1].split(" · ")[0], v("ink-3"), "end") : "");
      const legend = c.series.map((x) => `<span><i style="border-top:2px ${x.dash ? "dashed" : "solid"} ${v(x.tone === "ink" ? "ink" : x.tone)}"></i>${esc(x.name)}</span>`).join("");
      return `<div class="stsec">${esc(c.title)}</div><svg class="stchart" viewBox="0 0 ${W} ${H}" role="img" aria-label="${esc(c.title)}">${body}</svg><div class="stleg2">${legend}</div>${c.note ? `<p class="stfoot">${esc(c.note)}</p>` : ""}`;
    }
    c.guides.forEach((g) => { body += `<line x1="${L}" x2="${L + w}" y1="${Y(g.v)}" y2="${Y(g.v)}" style="stroke:${v(g.tone)};stroke-dasharray:4 4"/>` + lbl(L + w + 4, Y(g.v) + 4, g.label, v(g.tone), "start"); });
    body += `<polyline fill="none" points="${c.points.map((p, i) => `${X(i).toFixed(1)},${Y(p[1]).toFixed(1)}`).join(" ")}" style="stroke:${v("chart-violet")};stroke-width:1.8"/>`;
    const at = new Map(c.points.map((p, i) => [p[0], i]));
    (c.dots || []).forEach((d) => { const i = at.get(d.ms); if (i == null) return; body += `<circle cx="${X(i).toFixed(1)}" cy="${Y(d.v).toFixed(1)}" r="4" style="fill:${v(d.tone)}"/>` + lbl(X(i), Y(d.v) - 7, d.label, v(d.tone)); });
    const d0 = new Date(c.points[0][0] + 19800000), d1 = new Date(c.points[n - 1][0] + 19800000), dd = (d) => d.toUTCString().slice(5, 11);
    body += lbl(L, H - 4, dd(d0), v("ink-3"), "start") + lbl(L + w, H - 4, dd(d1), v("ink-3"), "end");
    return `<div class="stsec">${esc(c.title)}</div><svg class="stchart" viewBox="0 0 ${W} ${H}" role="img" aria-label="${esc(c.title)}">${body}</svg>`;
  }

  // ---- the position as the trade goes (owner 6 Dec 2026: "as a trader I must see the options and the P&L of a positional
  // trade"): at the replay time, each option's LATEST REAL price at or before it (a fill, an NSE close, a live capture;
  // never filled in), its P&L, the total, without the insurance, the best and worst so far. Like a broker's positions.
  const inr = (v) => `${v < 0 ? "−" : v > 0 ? "+" : ""}₹${Math.round(Math.abs(v)).toLocaleString("en-IN")}`;
  const when = (ms) => { const d = new Date(ms + 19800000); return `${d.toUTCString().slice(5, 11)} ${d.toISOString().slice(11, 16)}`; };
  // closesOnly: only fills and NSE closes — every option priced at the same moment (a live capture of one option beside
  // another's older close would show a swing that never happened); used for best / worst and the P&L line
  const dayEnd = (p) => p[2] === "fill" || p[2] === "NSE close";
  function pnlAt(P, t, soldOnly = false, closesOnly = false) {  // points per lot at time t (ms), before charges; null when an open option has no price yet
    let tot = 0;
    for (const lg of P.legs) {
      if (soldOnly && lg.role !== "sold") continue;
      if (lg.open_ms > t) continue;
      const px = [...lg.prices].reverse().find((p) => p[0] <= t && (!closesOnly || dayEnd(p)));
      if (!px) return null;
      tot += lg.role === "sold" ? lg.open_px - px[1] : px[1] - lg.open_px;
    }
    return tot;
  }
  function pnlSeries(P) {  // every day end and fill, with the P&L then (with and without the insurance)
    const ts = [...new Set(P.legs.flatMap((lg) => lg.prices.filter(dayEnd).map((p) => p[0])))].sort((a, b) => a - b);
    return ts.map((t) => [t, pnlAt(P, t, false, true), pnlAt(P, t, true, true)]).filter((x) => x[1] != null);
  }
  // owner 7 Dec 2026 ("how 0 on trade, not possible"): in Live an open paper position's numbers come from ONE place on the
  // page — the chart's paper card (app.js S.paper, /api/rsi5232/now = rsi5232.position_now): the footer, the card, this
  // box and the chart's P&L label show the same prices and rupees; after the close the last price stays, never the entry
  function livePaper() {
    if (!st || S.mode !== "live" || typeof S.paper === "undefined" || !S.paper) return null;
    return S.paper.versions.find((v) => v.story === st.id && v.status === "open") || null;
  }
  function livePosHtml(P, v) {
    const lot = P.lot, closedNow = S.live && S.live.open === false;
    const src = (l) => (!l.src ? "no live price" : `${closedNow ? "last price" : String(l.src).startsWith("kotak") ? "live Kotak" : esc(l.src)} ${l.at_ms ? when(l.at_ms).slice(7) : ""}`);
    const laneOf = (l) => { const lg = P.legs.find((x) => x.role === l.role && x.name === l.name && x.close_ms == null); return lg ? legLane(P, lg, Date.now()) : ""; };
    const mine = (S.trades || []).find((x) => x.url && decodeURIComponent(x.url).endsWith(`story=${st.id}`));  // the coach's own sentence, as on Today
    const coach = mine ? `<div class="stcoach"><b>THE COACH</b>${esc([mine.say, mine.ends].filter(Boolean).join(" "))}</div>` : "";
    const rows = v.legs.map((l) => `<div class="stposr"><span class="sttag ${l.role === "sold" ? "sell" : "buy"}">${l.role === "sold" ? "SOLD" : "BOUGHT"}</span><b>${esc(l.name)}</b>` +
      `<span class="m">1 lot (${lot}) · in ${l.open_px.toFixed(2)} → now <b>${l.price != null ? l.price.toFixed(2) : "—"}</b> <small>${src(l)}</small></span>` +
      `<span class="m ${tone(l.pnl_pts || 0)}">${l.pnl_pts == null ? "—" : `${l.pnl_pts > 0 ? "+" : l.pnl_pts < 0 ? "−" : ""}${Math.abs(l.pnl_pts).toFixed(2)} pts · ${inr(l.pnl_pts * lot)}`}</span>${laneOf(l)}</div>`).join("");
    const bare = (v.legs.find((l) => l.role === "sold") || {}).pnl_pts;
    return `<div class="stpos" id="stpos"><div class="stposh">POSITION · now · ${v.legs.length} legs open${closedNow ? " · market closed, last prices" : ""}</div>${coach}${rows}` +
      `<div class="stpost"><span>P&amp;L now, after charges</span><b class="${tone(v.net_inr || 0)}">${v.net_inr == null ? "—" : inr(v.net_inr)}</b>` +
      `<small>${v.gross_pts == null ? "" : `${v.gross_pts >= 0 ? "+" : "−"}${Math.abs(v.gross_pts).toFixed(2)} pts before charges − ${v.costs_pts.toFixed(2)} pts charges`}</small></div>` +
      `<div class="stposx"><span>Without the insurance <b class="${tone(bare || 0)}">${bare == null ? "—" : inr(bare * lot)}</b> <small>before charges</small></span></div>` +
      moneyHtml(P, Date.now()) + `<p class="stfoot">The same numbers as the chart's paper card: each option's latest real price (live Kotak quote, else the last capture or NSE close), never the entry price.</p></div>`;
  }

  function posHtml(s) {
    const P = s.position;
    if (!P) return "";
    if (multi(s)) {
      const live = S.mode === "live", mine = live ? Legs.mineOf(st.id) : null;
      Legs.quote(Legs.norm(P), st.id);
      return Legs.box(P, Legs.now(), { esc, live, net: Legs.liveNet(st.id), daysOpen: st.daysOpen, closed: live && S.live && S.live.open === false,
        words: mine && mine.state === "open" ? [mine.say, mine.ends].filter(Boolean).join(" ") : "" });
    }
    const lp = livePaper();
    if (lp) return livePosHtml(P, lp);
    // ● Live on a running paper trade before the chart's paper card has answered (it reads every 20 s): say so, never the
    // replay maths at the chart clock for a moment (owner 10 Dec 2026, mockup 108 journeys)
    if (S.mode === "live" && S.exch && P.end_ms == null && !S.paper)
      return `<div class="stpos" id="stpos"><div class="stposh">POSITION · now</div><p class="stfoot">Loading the live prices of this paper trade…</p></div>`;
    const t = Math.min(S.asOf * 1000 + 60000, Date.now()), lot = P.lot;
    if (t < P.start_ms) return `<div class="stpos" id="stpos"><div class="stposh">POSITION · at ${esc(when(t))}</div><p class="stfoot">Not in the trade yet: it opens ${esc(when(P.start_ms + 60000))}.</p></div>`;
    const ended = P.end_ms != null && t >= P.end_ms;
    const rows = P.legs.filter((lg) => lg.open_ms <= t).map((lg) => {
      const px = [...lg.prices].reverse().find((p) => p[0] <= t), closed = lg.close_ms != null && lg.close_ms <= t;
      const v = px ? (lg.role === "sold" ? lg.open_px - px[1] : px[1] - lg.open_px) : null;
      const at = px ? px[3] || px[0] : null;  // the price's real time (a 15:30 close sits on the 15:15 candle)
      const src = !px ? "no price yet" : closed && px[2] === "fill" ? `closed ${when(at)}` : px[2] === "fill" ? `opened ${when(at)}` :
        px[2] === "NSE close" ? `NSE close ${when(at).slice(0, 6)}` : `live ${String(px[2]).startsWith("kotak") ? "Kotak" : "SmartAPI"} ${when(at).slice(7)}`;
      return `<div class="stposr${closed ? " shut" : ""}"><span class="sttag ${lg.role === "sold" ? "sell" : "buy"}">${lg.tag}</span><b>${esc(lg.name)}</b>` +
        `<span class="m">1 lot (${lot}) · in ${lg.open_px.toFixed(2)} → ${closed ? "out" : "now"} <b>${px ? px[1].toFixed(2) : "—"}</b> <small>${esc(src)}</small></span>` +
        `<span class="m ${tone(v || 0)}">${v == null ? "—" : `${v > 0 ? "+" : v < 0 ? "−" : ""}${Math.abs(v).toFixed(2)} pts · ${inr(v * lot)}`}</span>${legLane(P, lg, t)}</div>`;
    }).join("");
    const on = P.legs.filter((lg) => lg.open_ms <= t && !shut(lg, t)).length;
    const now = pnlAt(P, t), bare = pnlAt(P, t, true), ser = pnlSeries(P).filter((x) => x[0] <= t);
    const best = ser.length ? Math.max(...ser.map((x) => x[1])) : null, worst = ser.length ? Math.min(...ser.map((x) => x[1])) : null;
    const nf = [...P.nifty].reverse().find((x) => x[0] <= t), sold = P.legs.filter((lg) => lg.role === "sold" && lg.open_ms <= t).pop();
    const dist = nf && sold ? (P.side === "PE" ? nf[1] - +sold.name.split(" ")[0].replace(/,/g, "") : +sold.name.split(" ")[0].replace(/,/g, "") - nf[1]) : null;
    const k = sold ? sold.name.split(" ")[0] : "";
    const tot = ended && P.net != null
      ? `<div class="stpost"><span>Result, after charges</span><b class="${tone(P.net)}">${inr(P.net * lot)}</b><small>${P.net > 0 ? "+" : P.net < 0 ? "−" : ""}${Math.abs(P.net).toFixed(2)} pts × ${lot}</small></div>`
      : `<div class="stpost"><span>P&amp;L now (before charges)</span><b class="${tone(now || 0)}">${now == null ? "—" : inr(now * lot)}</b><small>${now == null ? "" : `${now > 0 ? "+" : now < 0 ? "−" : ""}${Math.abs(now).toFixed(2)} pts × ${lot}`}</small></div>`;
    return `<div class="stpos" id="stpos"><div class="stposh">POSITION · at ${esc(when(t))} · ${ended ? "TRADE OVER" : `${on} leg${on === 1 ? "" : "s"} open`}</div>` +
      (nf ? `<div class="stposn">NIFTY <b>${nf[1].toLocaleString("en-IN", { minimumFractionDigits: 2 })}</b>${dist != null ? ` · ${Math.round(Math.abs(dist)).toLocaleString("en-IN")} points ${(dist >= 0) === (P.side === "PE") ? "above" : "below"} our ${esc(k)}` : ""}</div>` : "") +
      rows + tot +
      `<div class="stposx"><span>Without the insurance <b class="${tone(bare || 0)}">${bare == null ? "—" : inr(bare * lot)}</b></span>` +
      `<span>Best day-end so far <b class="${tone(best || 0)}">${best == null ? "—" : inr(best * lot)}</b></span><span>Worst day-end so far <b class="${tone(worst || 0)}">${worst == null ? "—" : inr(worst * lot)}</b></span></div>` +
      moneyHtml(P, t) + `<p class="stfoot">Prices are the latest real ones at the replay time (a fill, NSE's close, or a live capture), never filled in. Before charges until the close.</p></div>`;
  }
  // Each leg and the whole trade in money on ONE clock (mockup 134 v3, owner 28 Dec 2026: "see how trade and each legs move … what
  // legs are doing"). The clock is NIFTY's own stored hours over the trade, so nights and weekends take no width.
  const legPl = (lg, px) => (lg.role === "sold" ? lg.open_px - px : px - lg.open_px);
  const shut = (lg, t) => lg.close_ms != null && lg.close_ms <= t;
  function totalSeries(P) {  // the whole trade at every moment all its open options have a price of the same few minutes
    const at = (lg, t) => { let v = null; for (const p of lg.prices) { if (p[0] > t) break; v = p; } return v; };
    const out = [];
    for (const t of [...new Set(P.legs.flatMap((lg) => lg.prices.map((p) => p[0])))].sort((a, b) => a - b)) {
      let tot = 0;
      for (const lg of P.legs) {
        if (lg.open_ms > t) continue;
        const p = at(lg, t);
        if (!p || (!shut(lg, t) && t - p[0] > 600000)) { tot = null; break; }
        tot += legPl(lg, p[1]);
      }
      if (tot != null) out.push([t, tot * P.lot]);
    }
    return out;
  }
  const legSeries = (P, lg) => lg.prices.map((p) => [p[0], legPl(lg, p[1]) * P.lot]);
  function clockX(P, w) {
    const end = P.end_ms || Math.max(...P.legs.flatMap((lg) => lg.prices.map((p) => p[0])));
    const T = [P.start_ms, ...(P.nifty || []).map((x) => x[0]).filter((ms) => ms > P.start_ms && ms < end), Math.max(end, P.start_ms + 1)];
    return (ms) => {
      if (ms <= T[0]) return 0;
      if (ms >= T[T.length - 1]) return w;
      let i = 1;
      while (T[i] < ms) i++;
      return ((i - 1 + (ms - T[i - 1]) / (T[i] - T[i - 1])) / (T.length - 1)) * w;
    };
  }
  let laneId = 0;
  function lane(P, ser, t, H, over) {  // ser: [[ms, ₹]]; over: when this leg / the trade closed (a ✓ or ✕ there), else null
    if (!ser.length) return "";
    const W = 320, w = W - 46, X = clockX(P, w), vals = [0, ...ser.map((x) => x[1])], lo = Math.min(...vals), hi = Math.max(...vals);
    const Y = (v) => 7 + ((hi - v) / (hi - lo || 1)) * (H - 14), y0 = Y(0), upto = ser.filter((x) => x[0] <= t), id = `stl${++laneId}`;
    let g = `<line x1="0" x2="${w}" y1="${y0.toFixed(1)}" y2="${y0.toFixed(1)}" style="stroke:var(--rule-2)"/><text x="${w + 5}" y="${(y0 + 4).toFixed(1)}" style="fill:var(--ink-3)">₹0</text>`;
    if (upto.length) {
      const e = Math.min(t, over != null ? over : t), pts = [...upto.map((x) => [X(x[0]), Y(x[1])]), [X(e), Y(upto[upto.length - 1][1])]];
      const d = pts.map((p, i) => `${i ? "L" : "M"}${p[0].toFixed(1)} ${p[1].toFixed(1)}`).join("");
      g += `<clipPath id="${id}u"><rect width="${W}" height="${y0.toFixed(1)}"/></clipPath><clipPath id="${id}d"><rect y="${y0.toFixed(1)}" width="${W}" height="${H}"/></clipPath>`;
      for (const [k, c] of [["u", "go"], ["d", "stop"]]) g += `<path d="${d}V${y0.toFixed(1)}H${pts[0][0].toFixed(1)}Z" style="fill:var(--${c});opacity:.25" clip-path="url(#${id}${k})"/>`;
      g += `<path d="${d}" fill="none" style="stroke:var(--ink);stroke-width:1.8"/>`;
      const [cx, cy] = pts[pts.length - 1], bad = upto[upto.length - 1][1] < 0;
      g += over != null && t >= over ? `<circle cx="${Math.max(7, cx - 2).toFixed(1)}" cy="${cy.toFixed(1)}" r="7" style="fill:var(--${bad ? "stop" : "go"})"/><text x="${Math.max(7, cx - 2).toFixed(1)}" y="${(cy + 3.5).toFixed(1)}" text-anchor="middle" style="fill:var(--bg);font-weight:700">${bad ? "✕" : "✓"}</text>`
        : `<circle cx="${cx.toFixed(1)}" cy="${cy.toFixed(1)}" r="3.5" style="fill:var(--ink)"/>`;
    }
    return `<svg class="stlane" viewBox="0 0 ${W} ${H}" aria-hidden="true">${g}<line x1="${X(t).toFixed(1)}" x2="${X(t).toFixed(1)}" y1="0" y2="${H}" style="stroke:var(--accent);stroke-width:1.5"/></svg>`;
  }
  const legLane = (P, lg, t) => lane(P, legSeries(P, lg), t, 44, lg.close_ms);
  function moneyHtml(P, t) {  // under the total: all legs together, then day by day with each week's total
    const ser = totalSeries(P);
    if (!ser.length) return "";
    const W = 320, end = P.end_ms || ser[ser.length - 1][0];
    return `<div class="stposh">ALL LEGS TOGETHER</div>${lane(P, ser, t, 64, P.end_ms)}<svg class="stlane" viewBox="0 0 ${W} 13" aria-hidden="true"><text x="0" y="10" style="fill:var(--ink-3)">${esc(when(P.start_ms).slice(0, 6))}</text><text x="${W - 46}" y="10" text-anchor="end" style="fill:var(--ink-3)">${esc(when(end).slice(0, 6))}</text></svg>` + daysHtml(P, ser, t);
  }
  const istDate = (ms) => new Date(ms + 19800000).toISOString().slice(0, 10);
  function daysHtml(P, ser, t) {
    const now = Date.now(), end = P.end_ms || Math.min(now, ser[ser.length - 1][0]), seenDays = new Map();
    for (const x of [...(P.nifty || []), ...ser]) if (x[0] >= P.start_ms && x[0] <= Math.max(end, P.start_ms)) seenDays.set(istDate(x[0]), Math.max(seenDays.get(istDate(x[0])) || 0, x[0]));
    const days = [...seenDays].sort((a, b) => a[0].localeCompare(b[0]));
    if (days.length < 2) return "";
    const at = (d) => { let v = 0; for (const x of ser) { if (istDate(x[0]) > d) break; v = x[1]; } return v; };
    const last = days[days.length - 1][0], worth = (d) => (d === last && P.end_ms != null && P.net != null ? P.net * P.lot : at(d));  // the last day with its charges: the result
    const word = (d) => new Date(d + "T12:00:00Z").toUTCString().slice(0, 11).replace(",", ""), week = (d) => Math.floor((Date.parse(d) / 86400000 + 3) / 7), money = (v) => `<b class="${tone(v)}">${inr(v)}</b>`;
    let out = "", before = 0, wk = null;
    for (const [d, ms] of days) {
      if (week(d) !== wk) {
        wk = week(d);
        const we = days.filter((x) => week(x[0]) === wk).pop()[0];
        out += `<div class="stwk"><span>Week of ${esc(word(d).slice(4))}</span><span>trade ${we === last && P.end_ms == null ? "now" : "at the end"} ${money(worth(we))}</span></div>`;
      }
      const ev = P.legs.flatMap((lg) => [...(istDate(lg.open_ms) === d ? [`${esc(lg.name)} ${lg.role === "sold" ? "sold" : "bought"}`] : []), ...(lg.close_ms != null && istDate(lg.close_ms) === d ? [`${esc(lg.name)} closed`] : [])]);
      const v = worth(d);
      out += `<button type="button" class="stdayr${Date.parse(d + "T00:00:00Z") - 19800000 > t ? " later" : ""}" data-hms="${ms}"><span class="t">${esc(word(d))}</span><span>${ev.length ? ev.join(", ") + (d === last && P.end_ms != null ? ". <b>Trade over</b>" : "") : "No leg changed"}</span><span class="n ${tone(v - before)}">${inr(v - before)}</span></button>`;
      before = v;
    }
    return `<details class="stdays"${st && st.daysOpen ? " open" : ""}><summary>Day by day, with each week's total</summary>${out}</details>`;
  }
  let posKey = null;
  // the step list follows the replay clock: steps not reached yet are faded, the current one marked and (while playing)
  // scrolled into view — without rebuilding the panel on every candle
  let followKey = null;
  function follow() {
    const cur = curStep(), k = `${st.id}|${cur ? cur.n : 0}|${st.view}`;
    if (k === followKey) return;
    followKey = k;
    document.querySelectorAll("#storypanel .ststep").forEach((b) => {
      const x = st.story.steps[+b.dataset.i];
      if (!x) return;
      b.classList.toggle("later", !seen(x.at || x.ms));
      b.classList.toggle("now", x === cur);
    });
    const el = document.querySelector("#storypanel .ststep.now");
    if (el && S.timer) reveal(el);
  }

  // the current step comes into view in the list. The public lab (owner 11 Dec 2026: the page jumped to the list while
  // the candles played on a phone) scrolls only inside the panel when it has its own scroll, never the page
  function reveal(el) {
    if (!opt.public) { el.scrollIntoView({ block: "nearest", behavior: "smooth" }); return; }
    const p = document.getElementById("storypanel");
    if (!p || p.scrollHeight <= p.clientHeight) return;
    const top = el.offsetTop - p.offsetTop, bottom = top + el.offsetHeight;
    if (top < p.scrollTop) p.scrollTo({ top, behavior: "smooth" });
    else if (bottom > p.scrollTop + p.clientHeight) p.scrollTo({ top: bottom - p.clientHeight, behavior: "smooth" });
  }

  // Play in a story (app.js): its time span, and the end — the last step (the result, "What next") shown
  function range() {
    const v = st.full.filter((x) => x.n && (x.at || x.ms));
    if (!v.length) return null;
    const P = st.story.position;  // a position closed after its last step's candle (the backtest's 3:30 PM close): play to it
    return { from: v[0].at || v[0].ms, to: Math.max((v[v.length - 1].at || v[v.length - 1].ms) + st.story.tf_ms, (P && P.end_ms) || 0), tf_ms: st.story.tf_ms };
  }
  function ended() {
    if (!st) return;
    // owner 30 Dec 2026 ("is trade still live? if so then must move to live status and continue"): a replay that reaches the
    // end of a trade still open goes on in Live, where the trade carries on; a closed one stays on its last step
    const P = st.story.position, open = P ? P.end_ms == null : !st.story.steps.some((x) => x.phase === "ended");
    if (open && S.mode !== "live" && S.day && S.day.source === "live") { replayRun++; enterLive(); return; }
    st.sel = st.story.steps.length - 1;
    followKey = null;
    panel();
    const el = document.querySelector("#storypanel .ststep.on");
    if (el) reveal(el);
  }

  function updatePos() {  // on every chart draw: the box follows the replay clock (only rebuilt when the minute changes)
    if (!on() || !st.story.position) return;
    const lp = livePaper(), el = document.getElementById("stpos"), k = `${Math.floor(S.asOf / 60)}|${S.mode}|${S.paper ? 1 : 0}|${lp ? lp.net_inr : ""}|${multi(st.story) ? Legs.liveNet(st.id) : ""}`;
    if (!el || k === posKey) return;
    posKey = k;
    el.outerHTML = posHtml(st.story);
  }

  // hour by hour: NIFTY's 1H candles over the trade, grouped by day — close, change, RSI, distance to the sold strike, each
  // option's price only where one exists (a live capture that hour, or NSE's close on the last hour); "—" otherwise
  function hoursHtml(s) {
    const H = s.hours || [];
    if (!H.length) return '<p class="stfoot">No hourly candles for this trade.</p>';
    const days = [];
    for (const h of H) { const d = days[days.length - 1]; if (!d || d.day !== h.day) days.push({ day: h.day, rows: [h] }); else d.rows.push(h); }
    const f2 = (v) => (+v).toLocaleString("en-IN", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const where = (h) => { const safe = h.dist >= 0, w = s.side === "short" ? (safe ? "below" : "above") : (safe ? "above" : "below");
      return `${Math.round(Math.abs(h.dist)).toLocaleString("en-IN")} ${w} ${Math.round(h.k).toLocaleString("en-IN")}`; };
    const opt = (o) => `<span>${esc(o[0])} <b>${o[1] == null ? "—" : f2(o[1])}</b>${o[1] != null && o[2] ? ` <small>${esc(o[2] === "NSE close" ? "NSE close" : o[2] === "kotak" ? "Kotak" : "SmartAPI")}</small>` : ""}</span>`;
    const row = (h) => `<button type="button" class="sthour${st.hsel === h.ms ? " on" : ""}" data-hms="${h.ms}"><span class="t">${esc(h.when)}</span>` +
      `<span>NIFTY <b>${f2(h.close)}</b>${h.chg == null ? "" : ` <small class="${tone(h.chg)}">${h.chg > 0 ? "+" : h.chg < 0 ? "−" : ""}${Math.abs(h.chg).toFixed(0)}</small>`}</span>` +
      `<span>RSI <b>${h.rsi == null ? "—" : h.rsi.toFixed(1)}</b></span><span>${esc(where(h))}</span>${h.opts.map(opt).join("")}</button>`;
    return `<p class="stfoot">${esc(s.hours_note)}</p>` + days.map((d, i) => {
      const c = d.rows[d.rows.length - 1], open = i === 0 || d.rows.some((h) => h.ms === st.hsel);
      return `<details class="stday"${open ? " open" : ""}><summary><b>${esc(d.day)}</b> · NIFTY ${f2(c.close)} · ${esc(where(c))}</summary>${d.rows.map(row).join("")}</details>`;
    }).join("");
  }

  // owner 6 Dec 2026 ("easy navigation"): a story opened from a Strategies list (strategies.js rememberList) gets the
  // previous / next trade of that same filtered list and the way back to the row it was opened from
  function navHtml() {
    let nav = null;
    try { nav = JSON.parse(sessionStorage.getItem("tg.storyNav") || "null"); } catch { return ""; }
    if (!nav || !nav.items || !st) return "";
    const idOf = (h) => { try { return new URL(h, location.href).searchParams.get("story"); } catch { return null; } };
    const i = nav.items.findIndex((x) => idOf(x.href) === st.id);
    if (i < 0) return "";
    const a = (x, t, cls) => (x ? `<a class="${cls}" href="${esc(x.href)}" title="${esc(x.label || "")}">${t}</a>` : `<span class="${cls} off">${t}</span>`);
    return `<div class="stnav" role="navigation" aria-label="Trades of the list">${a(nav.items[i - 1], "‹ Prev", "stprev")}` +
      `<span class="stpos"><b>${i + 1} of ${nav.items.length}</b><small>${esc(nav.title || "")}</small></span>${a(nav.items[i + 1], "Next ›", "stnext")}` +
      `<a class="stlist" href="${esc(nav.back)}">↩ List</a></div>`;
  }

  // on a phone the panel sits in a sheet: Prev / Next / ↩ List also float on the chart (CSS shows it below 761 px only)
  const floatH = () => { const el = document.getElementById("stfloat"); return el && el.offsetHeight ? el.offsetHeight + 6 : 0; };
  function floatNav() {
    const wrap = document.getElementById("chartwrap");
    let el = document.getElementById("stfloat");
    const html = on() ? navHtml() : "";
    if (!html) { if (el) el.remove(); return; }
    if (!el && wrap) { el = document.createElement("div"); el.id = "stfloat"; el.className = "stfloat"; wrap.appendChild(el); }
    if (el) el.innerHTML = html;
  }

  // owner 10 Dec 2026 ("I want forming to TP / SL … why TP or SL happened"; no new chart marks): under the story's last
  // step, why it ended there — the server's why_end (viewer/story_why.py), shown once the replay clock has reached it
  function whyEnd(x, i) {
    const w = st.story.why_end, steps = st.story.steps;
    if (!w || x.phase !== "ended" || i !== steps.length - 1 - [...steps].reverse().findIndex((y) => y.phase === "ended") || !seen(x.at || x.ms)) return "";
    return `<div class="stwhyend ${w.r > 0 ? "up" : w.r < 0 ? "dn" : ""}"><b>${esc(w.title)}</b><ul>${w.lines.map((l) => `<li>${esc(l)}</li>`).join("")}</ul></div>`;
  }

  function panel() {
    const p = document.getElementById("storypanel");
    if (!p) return;
    if (!on()) { p.hidden = true; p.innerHTML = ""; floatNav(); return; }
    const s = st.story, live = S.mode === "live";
    let lastPh = null;
    const steps = s.steps.map((x, i) => {
      const grp = s.numbered && x.phase && x.phase !== lastPh ? `<div class="stphgrp">${PH[x.phase] || ""}</div>` : "";
      if (x.phase) lastPh = x.phase;
      // a story over several days names the day of each step (x.when, e.g. "Tue 17 Mar · 2:15 PM") and its numbers (x.facts)
      const facts = (x.facts || []).map(([k, v, t]) => `<span>${esc(k)}<b class="${t > 0 ? "up" : t < 0 ? "dn" : ""}">${esc(v)}</b></span>`).join("");
      const quiet = st.view === "key" && x.quiet ? `<div class="stquiet">${esc(x.quiet)}</div>` : "";
      const why = x.why && x.why.length ? `<span class="stwhy"><b>Why this day:</b> ${esc(x.why.join(" "))}</span>` : "";
      return grp + quiet + `<button type="button" class="ststep${x.when ? " w" : ""}${i === st.sel ? " on" : ""}${seen(x.at || x.ms) ? "" : " later"}" data-i="${i}">` +
        `<span class="t">${x.n ? `<b class="stn">${x.n}</b> ` : ""}${esc(x.when || hm(x.at || x.ms))}</span><b>${esc(x.step)}${s.numbered && !s.no_bells && !opt.public ? ` <span class="stbell${x.ring ? " ring" : ""}">${x.ring ? "🔔 phone" : "silent"}</span>` : ""}</b>` +
        `<span class="d">${esc(x.text)}</span>${why}${facts ? `<span class="stfx">${facts}</span>` : ""}</button>` + whyEnd(x, i) +
        (x.link ? `<a class="stnextlink" href="./?mode=replay&date=${esc(x.link.date || "")}&story=${encodeURIComponent(x.link.story)}">Next trade's story ↗</a>` : "");
    }).join("");
    const cur = curStep(), reached = new Set(seenSteps().map((x) => x.phase));
    const phaseBar = s.numbered ? `<div class="stphases">${s.phases.map((k) => `<span class="stph${cur && k === cur.phase ? " cur" : reached.has(k) ? " done" : cur && cur.phase === "ended" ? " never" : ""}">${PH[k]}</span>`).join("")}</div>` +
      (cur && !multi(s) ? `<div class="stnowline${cur.ring ? " act" : ""}"><b>NOW · ${cur.when ? esc(cur.when) : `${hm(cur.at || cur.ms)} IST`}</b>${esc(cur.now)}</div>` : "") : "";
    const checks = s.checks.map((c) => `<li class="${c.ok ? "ok" : "no"}">${c.ok ? "✓" : "✗"} ${esc(c.text)}</li>`).join("");
    const facts = s.facts.map((f) => `<div><span>${esc(f.name)}</span><b>${esc(f.value)}</b></div>`).join("");
    const layers = LAYERS.filter(([k]) => (k !== "ema" || s.series.length) && (!s.layers || s.layers.includes(k))).map(([k]) => `<label class="stlayer"><input type="checkbox" data-layer="${k}"${st.layers.has(k) ? " checked" : ""}> ${esc(layerName(k))}</label>`).join("");
    p.hidden = false;
    floatNav();
    p.innerHTML = `<div class="sthead">${opt.public ? "<span></span>" : `<button type="button" class="stback" data-act="back">← ${esc(st.back === "analysis" ? "Analysis" : "Trading")} view</button>`}` +
      `<span class="stmode">${live ? "Live" : "Replay"}</span></div>` + navHtml() +
      `<h2 class="sttitle">${esc(s.name)}</h2><div class="stsub">${esc(s.head)}</div>` + phaseBar +
      (s.note ? `<div class="stnote">${esc(s.note)}</div>` : "") + posHtml(s) + betHtml(s) +
      (s.not_a_setup ? '<div class="stnas">⚪ Not a setup: the rule refused it. Everything after the confirm is followed as if taken, recorded only.</div>' : "") +
      (s.now && live ? `<div class="stnow"><b class="${s.now.r >= 0 ? "up" : "dn"}">${s.now.r >= 0 ? "+" : ""}${s.now.r.toFixed(2)}R</b> open · best +${s.now.best_r.toFixed(2)}R · SL ${s.now.sl.toFixed(2)}</div>` : "") +
      `<div class="stbtns"><button type="button" data-act="replay">▶ Replay from the setup</button>${live || opt.public ? "" : '<button type="button" data-act="live">● Live</button>'}<button type="button" data-act="frame">Whole trade</button>${s.numbered ? `<button type="button" data-act="simple">${st.simple ? "Simple" : "Full"}</button>` : ""}</div>` +
      (s.key_days ? `<div class="stsec">The story <small>${st.view === "hours" ? "tap an hour: its candle" : "tap a step: its candle"}</small></div>` +
        `<div class="stview" role="group" aria-label="How much of the story">${[["key", `Key days (${st.full.filter((x) => x.key).length})`], ["all", `Every day (${st.full.length})`], ["hours", "Hour by hour"]]
          .map(([v, t]) => `<button type="button" data-act="view" data-v="${v}" aria-pressed="${st.view === v}" class="${st.view === v ? "on" : ""}">${esc(t)}</button>`).join("")}</div>` +
        (st.view === "hours" ? hoursHtml(s) : `<div class="ststeps">${steps}</div>`)
        : `<div class="stsec">The story <small>tap a step: its candle</small></div><div class="ststeps">${steps}</div>`) +
      resultHtml(s) + (s.charts || []).map(chartHtml).join("") + legsHtml(s) +
      `<div class="stsec">What the rule saw</div><ul class="stchecks">${checks}</ul>` +
      (facts ? `<div class="stsec">Facts</div><div class="stfacts">${facts}</div>` : "") +
      wordsHtml(s) +
      (opt.public ? "" : `<div class="stsec">Your notes <small>what you saw, what you learned</small></div>` +
      (notes.length ? `<ul class="stnotes">${notes.map((n) => `<li><span class="t">${esc(n.at.slice(5, 16).replace("T", " "))}</span> ${esc(n.text)}</li>`).join("")}</ul>` : "") +
      `<textarea class="stnoteinput" rows="3" maxlength="1500" placeholder="e.g. the break was strong, but price stalled at the Asia low"></textarea>` +
      `<div class="stbtns"><button type="button" data-act="note">Save note</button><span class="stsaved" role="status"></span></div>`) +
      `<div class="stsec">On the chart</div><div class="stlayers">${layers}</div>` +
      `<p class="stfoot">Hover or tap anything drawn on the chart for what it is. ${live ? "" : "In Replay the story is drawn as far as the replay time; step or play to watch it unfold."}</p>`;
    p.onclick = (e) => {
      const b = e.target.closest("[data-i]");
      if (b) { focus(+b.dataset.i); return; }
      const hb = e.target.closest("[data-hms]");
      if (hb) { focusMs(+hb.dataset.hms); return; }
      const a = e.target.closest("[data-act]");
      if (!a) return;
      if (a.dataset.act === "view") {
        st.view = a.dataset.v; st.sel = null; st.hsel = null; applyView();
        if (st.view === "hours" && S.tf !== "1H") selectTfFromPanel("1H");
        render(); panel(); return;
      }
      if (a.dataset.act === "back") close();
      else if (a.dataset.act === "replay") replay();
      else if (a.dataset.act === "live") { replayRun++; enterLive(); }
      else if (a.dataset.act === "note") saveNote(p);
      else if (a.dataset.act === "simple") { st.simple = !st.simple; render(); panel(); }
      else if (a.dataset.act === "frame") { st.sel = null; if (S.tf !== s.tf) selectTfFromPanel(s.tf); render(); frame(true); panel(); }
    };
    p.dataset.days || p.addEventListener("toggle", (e) => { if (st && e.target.classList && e.target.classList.contains("stdays")) st.daysOpen = e.target.open; }, true);
    p.dataset.days = "1";
    p.onchange = (e) => {
      const c = e.target.closest("[data-layer]");
      if (!c) return;
      c.checked ? st.layers.add(c.dataset.layer) : st.layers.delete(c.dataset.layer);
      render();
    };
  }

  // a note on this trade: saved in the decisions record, as a Telegram reply is (Your decisions, the reviews)
  async function saveNote(p) {
    const box = p.querySelector(".stnoteinput"), out = p.querySelector(".stsaved"), text = (box.value || "").trim();
    if (!text) { out.textContent = "Write something first."; return; }
    out.textContent = "Saving…";
    try {
      const r = await fetch("/api/story/note", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ id: st.id, text }) });
      const d = await r.json();
      if (!r.ok) throw new Error(d.error || `HTTP ${r.status}`);
      notes = d.notes || notes;
      panel();
      const o = document.querySelector("#storypanel .stsaved");
      if (o) o.textContent = "Saved · it shows in Your decisions";
    } catch (e) { out.textContent = `Not saved: ${e.message}`; }
  }

  // the lines written at the chart's top left (the P&L, "Now · step 3 of 5") keep their own rows: the candles stay under them
  // (owner 30 Dec 2026: the story's strip covered the candles). Pixels, for the price axis (autoscale margins)
  function headroom() {
    if (!on()) return 0;
    const rows = (S.mode !== "live" && !opt.quiet ? 1 : 0) + (st.story.position ? 1 : 0), el = document.getElementById("chart");
    return rows ? Math.max(0, 6 + rows * 20 + floatH() - 0.06 * (el ? el.clientHeight : 0)) : 0;
  }

  // the prices the price axis keeps on screen: entry, SL (first and now), target / the next R level
  function prices() {
    if (!on()) return [];
    const s = st.story, out = [];
    // only the entry: the candles decide the price range (owner 19 Nov: big candles), an SL or target off the chart
    // gets an edge chip instead of squeezing them
    // and only while the entry's own candles are on screen (owner 16 Dec 2026: scrolled or replayed past the story, the
    // entry still stretched the axis and squeezed today's candles into a strip)
    let vr = null;
    try { vr = chart.timeScale().getVisibleRange(); } catch { /* no data yet */ }
    const shown = (l) => !vr || (l.from_ms / 1000 + IST <= vr.to && (l.to_ms == null ? S.asOf : Math.min(l.to_ms / 1000, S.asOf)) + IST >= vr.from);
    for (const l of s.levels) if (l.kind === "entry" && seen(l.from_ms) && shown(l)) out.push(+l.price);
    return out;
  }

  // a story link: the cover goes up before anything else draws (owner 1 Dec: never another chart first)
  try {
    if (new URLSearchParams(location.search).get("story")) {
      const up = () => cover("Opening the story…");
      document.readyState === "loading" ? document.addEventListener("DOMContentLoaded", up, { once: true }) : up();
    }
  } catch { /* no URL API: the prefetch puts it up */ }

  function setup(o) { Object.assign(opt, o); }

  return { setup, open, openReplay, close, on, range, ended, replay, told, ahead, focus: (i) => focus(i), newest() { if (st) { st.sel = null; st.hsel = null; render(); panel(); } }, get sel() { return st && st.sel; }, marks, lines, draw, panel, frame, refresh, prices, headroom, prefetch, free: () => free(), get id() { return st && st.id; }, get story() { return st && st.story; } };
})();
if (typeof module !== "undefined") module.exports = Story;
