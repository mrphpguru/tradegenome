// Chart drawing tools draw-0.1, shared by app.js and the Node tests (tests/test_sentinel_chart_tools.py). Display only:
// a drawing is the trader's own markup — anchors in (epoch seconds, price) — and is never a fact, a signal or an order.
// It is drawn on its own canvas over the chart; nothing here reads candles beyond the drawn ones it is handed.
//
// Time <-> x uses the same rule as the session layer (sessions.js Sessions.timeToX): inside a candle the time is
// interpolated, inside a closure gap it sits on the edge after the earlier candle, beyond the data it continues at the
// timeframe's spacing. Anchors are absolute times, so a drawing stays at the same instant on every timeframe and day.
const Draw = {
  VERSION: "draw-0.1",
  // points: anchors placed by clicks; `two` = drag or a second click sets the second anchor
  TOOLS: [
    { id: "trend", label: "Trend line", icon: "╱", points: 2 },
    { id: "ray", label: "Ray (extends right)", icon: "↗", points: 2 },
    { id: "hline", label: "Horizontal line", icon: "─", points: 1 },
    { id: "hray", label: "Horizontal ray", icon: "⟶", points: 1 },
    { id: "vline", label: "Vertical line", icon: "│", points: 1 },
    { id: "rect", label: "Rectangle", icon: "▭", points: 2 },
    { id: "prange", label: "Price range", icon: "↕", points: 2 },
    { id: "drange", label: "Date range", icon: "↔", points: 2 },
    { id: "fib", label: "Fibonacci retracement", icon: "𝑭", points: 2 },
    { id: "long", label: "Long position", icon: "▲", points: 2 },
    { id: "short", label: "Short position", icon: "▼", points: 2 },
    { id: "text", label: "Text note", icon: "T", points: 1 },
  ],
  FIB: [0, 0.236, 0.382, 0.5, 0.618, 0.786, 1],
  get COLOR() { return PAL.k("accent"); },
  GREEN: "34,197,94",
  RED: "239,68,68",
  HIT: 6,

  tool(id) { return Draw.TOOLS.find((t) => t.id === id) || null; },

  // ---- time <-> logical bar index (x = the chart's logicalToCoordinate(logical), linear) ----------------------------
  timeToLogical(t, bars, tfSec) {
    if (!bars.length) return null;
    if (t < bars[0].t) return -0.5 - (bars[0].t - t) / tfSec;
    let lo = 0, hi = bars.length - 1;
    while (lo < hi) { const mid = (lo + hi + 1) >> 1; if (bars[mid].t <= t) lo = mid; else hi = mid - 1; }
    const frac = (t - bars[lo].t) / tfSec;
    if (frac > 1 && lo < bars.length - 1) return lo + 0.5;
    return lo - 0.5 + frac;
  },

  logicalToTime(l, bars, tfSec) {
    if (!bars.length) return null;
    const n = bars.length;
    if (l < -0.5) return Math.round(bars[0].t - (-0.5 - l) * tfSec);
    if (l >= n - 0.5) return Math.round(bars[n - 1].t + (l - n + 1.5) * tfSec);
    const i = Math.floor(l + 0.5);
    return Math.round(bars[i].t + (l + 0.5 - i) * tfSec);
  },

  // ---- model ---------------------------------------------------------------------------------------------------------
  create(tool, a, b, id) {
    const T = Draw.tool(tool);
    if (!T) return null;
    const d = { id: id || `d${Date.now().toString(36)}${Math.floor(Math.random() * 1e6).toString(36)}`, tool, pts: [{ t: a.t, p: a.p }] };
    if (T.points === 2) d.pts.push({ t: (b || a).t, p: (b || a).p });
    if (tool === "long" || tool === "short") d.stop = Draw.defaultStop(tool, d.pts[0].p, d.pts[1].p);
    if (tool === "text") d.text = "";
    return d;
  },

  // the stop opposite the target at half its distance (a 2 R default the trader then drags)
  defaultStop(tool, entry, target) {
    const dist = Math.abs(target - entry) || Math.max(entry * 0.001, 0.5);
    return tool === "long" ? entry - dist / 2 : entry + dist / 2;
  },

  valid(d) {
    const T = d && Draw.tool(d.tool);
    if (!T || typeof d.id !== "string" || !Array.isArray(d.pts) || d.pts.length !== T.points) return false;
    if (!d.pts.every((q) => q && Number.isFinite(q.t) && Number.isFinite(q.p))) return false;
    if ((d.tool === "long" || d.tool === "short") && !Number.isFinite(d.stop)) return false;
    if (d.tool === "text" && typeof d.text !== "string") return false;
    return true;
  },

  load(raw) {
    const items = raw && raw.version === Draw.VERSION && Array.isArray(raw.items) ? raw.items : [];
    return items.filter(Draw.valid);
  },

  // ---- measurements (shown on price range, date range and positions) ------------------------------------------------
  pct(from, to) { return from ? ((to - from) / from) * 100 : 0; },
  signed(v, dp = 2) { return `${v >= 0 ? "+" : "−"}${Math.abs(v).toFixed(dp)}`; },
  duration(sec) {
    sec = Math.abs(Math.round(sec));
    const d = Math.floor(sec / 86400), h = Math.floor((sec % 86400) / 3600), m = Math.floor((sec % 3600) / 60);
    return d ? `${d}d ${h}h` : h ? `${h}h ${m}m` : `${m}m`;
  },
  barsBetween(t1, t2, bars) {
    const a = Math.min(t1, t2), b = Math.max(t1, t2);
    return bars.filter((x) => x.t >= a && x.t < b).length;
  },
  priceRangeText(p1, p2, dp = 2) { return `${Draw.signed(p2 - p1, dp)} (${Draw.signed(Draw.pct(p1, p2))}%)`; },
  dateRangeText(t1, t2, bars) { const n = Draw.barsBetween(t1, t2, bars); return `${n} bar${n === 1 ? "" : "s"} · ${Draw.duration(t2 - t1)}`; },
  position(d) {
    const entry = d.pts[0].p, target = d.pts[1].p, stop = d.stop, long = d.tool === "long";
    const reward = long ? target - entry : entry - target, risk = long ? entry - stop : stop - entry;
    return { entry, target, stop, reward, risk, rr: risk > 0 ? reward / risk : null,
      ok: risk > 0 && reward > 0, side: long ? "long" : "short" };
  },

  targetText(s, px, dp = 2) { return `Target ${px(s.target)} · ${Draw.signed(s.reward, dp)} pts (${Math.abs(Draw.pct(s.entry, s.target)).toFixed(2)}%)`; },
  stopText(s, px, dp = 2) { return `Stop ${px(s.stop)} · ${Draw.signed(-s.risk, dp)} pts (${Math.abs(Draw.pct(s.entry, s.stop)).toFixed(2)}%)`; },

  // ---- geometry: primitives for drawing and hit-testing ------------------------------------------------------------
  // M: { X(t), Y(p), W, H (the price pane), bars, tfSec, px(p) price text, dp (price decimals; 2 if absent) }
  geometry(d, M) {
    const out = { lines: [], rects: [], texts: [], handles: [] };
    const P = d.pts.map((q) => ({ x: M.X(q.t), y: M.Y(q.p) }));
    if (P.some((q) => q.x === null || q.y === null)) return out;
    const c = d.color || Draw.COLOR;
    const line = (x1, y1, x2, y2, o = {}) => out.lines.push({ x1, y1, x2, y2, color: o.color || c, dash: o.dash || null, width: o.width || 1.5 });
    const text = (x, y, s, o = {}) => out.texts.push({ x, y, s, color: o.color || PAL.k("ink"), bg: o.bg || PAL.a("s1", 0.85), align: o.align || "left", base: o.base || "middle" });
    const box = (x1, y1, x2, y2, fill, stroke) => out.rects.push({ x: Math.min(x1, x2), y: Math.min(y1, y2), w: Math.abs(x2 - x1), h: Math.abs(y2 - y1), fill, stroke });
    const [a, b] = P;
    switch (d.tool) {
      case "trend": line(a.x, a.y, b.x, b.y); break;
      case "ray": {
        const dx = b.x - a.x, dy = b.y - a.y;
        if (Math.abs(dx) < 1e-9) { line(a.x, a.y, b.x, dy >= 0 ? M.H : 0); break; }
        const xe = dx > 0 ? M.W : 0;
        line(a.x, a.y, xe, a.y + (dy / dx) * (xe - a.x));
        break;
      }
      case "hline": line(0, a.y, M.W, a.y); text(M.W - 4, a.y - 8, M.px(d.pts[0].p), { align: "right", color: c }); break;
      case "hray": line(a.x, a.y, M.W, a.y); text(M.W - 4, a.y - 8, M.px(d.pts[0].p), { align: "right", color: c }); break;
      case "vline": line(a.x, 0, a.x, M.H); break;
      case "rect": box(a.x, a.y, b.x, b.y, PAL.a("accent", 0.12), c); break;
      case "prange": {
        const up = d.pts[1].p >= d.pts[0].p, rgb = up ? Draw.GREEN : Draw.RED;
        box(a.x, a.y, b.x, b.y, `rgba(${rgb},0.12)`, `rgba(${rgb},0.8)`);
        const mx = (a.x + b.x) / 2;
        line(mx, a.y, mx, b.y, { color: `rgb(${rgb})` });
        text(mx, up ? Math.min(a.y, b.y) - 10 : Math.max(a.y, b.y) + 10, Draw.priceRangeText(d.pts[0].p, d.pts[1].p, M.dp), { align: "center" });
        break;
      }
      case "drange": {
        box(a.x, a.y, b.x, b.y, PAL.a("accent", 0.12), c);
        const my = (a.y + b.y) / 2;
        line(a.x, my, b.x, my);
        text((a.x + b.x) / 2, Math.max(a.y, b.y) + 10, Draw.dateRangeText(d.pts[0].t, d.pts[1].t, M.bars), { align: "center" });
        break;
      }
      case "fib": {
        const x1 = Math.min(a.x, b.x), x2 = Math.max(a.x, b.x);
        line(a.x, a.y, b.x, b.y, { dash: [4, 4], width: 1 });
        for (const lv of Draw.FIB) {
          const pr = d.pts[1].p + (d.pts[0].p - d.pts[1].p) * lv, y = M.Y(pr);
          if (y === null) continue;
          line(x1, y, x2, y, { width: 1 });
          text(x1 + 2, y - 7, `${lv} (${M.px(pr)})`, { color: c });
        }
        break;
      }
      case "long": case "short": {
        const s = Draw.position(d), ys = M.Y(d.stop);
        if (ys === null) break;
        const x1 = Math.min(a.x, b.x), x2 = Math.max(a.x, b.x);
        box(x1, a.y, x2, b.y, `rgba(${Draw.GREEN},0.16)`, `rgba(${Draw.GREEN},0.7)`);
        box(x1, a.y, x2, ys, `rgba(${Draw.RED},0.16)`, `rgba(${Draw.RED},0.7)`);
        line(x1, a.y, x2, a.y, { color: typeof TH !== "undefined" ? PAL.k("ink") : PAL.k("ink"), width: 1 });
        const cx = (x1 + x2) / 2;
        text(cx, b.y + (b.y < a.y ? -10 : 10), Draw.targetText(s, M.px, M.dp), { align: "center", color: `rgb(${Draw.GREEN})` });
        text(cx, ys + (ys > a.y ? 10 : -10), Draw.stopText(s, M.px, M.dp), { align: "center", color: `rgb(${Draw.RED})` });
        text(cx, a.y, `${s.side === "long" ? "Long" : "Short"} ${M.px(s.entry)} · ${s.ok ? `R:R ${s.rr.toFixed(2)} · risk ${s.risk.toFixed(M.dp === undefined ? 2 : M.dp)} pts` : "stop / target on the wrong side"}`, { align: "center" });
        out.handles.push({ x: x1, y: ys, i: "stop" });
        break;
      }
      case "text": text(a.x, a.y, d.text || "(empty note)", { color: c, bg: PAL.a("s1", 0.9) }); break;
      default: break;
    }
    P.forEach((q, i) => out.handles.push({ x: d.tool === "hline" ? M.W / 2 : q.x, y: q.y, i }));
    return out;
  },

  distToSeg(px, py, l) {
    const dx = l.x2 - l.x1, dy = l.y2 - l.y1, L = dx * dx + dy * dy;
    const u = L ? Math.max(0, Math.min(1, ((px - l.x1) * dx + (py - l.y1) * dy) / L)) : 0;
    return Math.hypot(px - (l.x1 + u * dx), py - (l.y1 + u * dy));
  },

  // {part: "handle", i} | {part: "body"} | null; handles only when `withHandles` (the selected drawing)
  hit(d, M, x, y, withHandles = false) {
    const g = Draw.geometry(d, M);
    if (withHandles) for (const h of g.handles) if (Math.hypot(x - h.x, y - h.y) <= Draw.HIT + 2) return { part: "handle", i: h.i };
    if (g.lines.some((l) => Draw.distToSeg(x, y, l) <= Draw.HIT)) return { part: "body" };
    if (g.rects.some((r) => x >= r.x - 2 && x <= r.x + r.w + 2 && y >= r.y - 2 && y <= r.y + r.h + 2)) return { part: "body" };
    if (d.tool === "text" && g.texts.some((t) => Math.abs(y - t.y) <= 9 && x >= t.x - 4 && x <= t.x + Math.max(40, 7 * t.s.length))) return { part: "body" };
    return null;
  },

  // the drawing after dragging part `part` from (t0, p0) to (t1, p1) in chart units (dt seconds, dp price)
  moved(d, part, start, now, M) {
    const out = JSON.parse(JSON.stringify(d));
    const shiftT = (t) => M.T(M.X(t) + (now.x - start.x));
    if (part.part === "body") {
      out.pts = d.pts.map((q) => ({ t: shiftT(q.t), p: q.p + (now.p - start.p) }));
      if (d.stop !== undefined) out.stop = d.stop + (now.p - start.p);
      return out;
    }
    if (part.i === "stop") { out.stop = now.p; return out; }
    out.pts[part.i] = { t: d.tool === "hline" ? d.pts[part.i].t : now.t, p: d.tool === "vline" ? d.pts[part.i].p : now.p };
    if ((d.tool === "long" || d.tool === "short") && part.i === 0) out.stop = d.stop + (now.p - d.pts[0].p);  // the stop moves with the entry
    return out;
  },
};
if (typeof module !== "undefined") module.exports = Draw;
