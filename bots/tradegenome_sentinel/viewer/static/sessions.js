// Market-session, kill-zone and analysis-day context for the Sentinel viewer, shared by app.js (Live and Replay) and
// the Node tests (tests/test_sentinel_viewer_sessions.py). Display context only: nothing here is a liquidity fact, an
// observer input or a signal, and the lq-0.x definitions never read it. Times are epoch seconds (UTC); local wall
// times are converted per IANA zone with the runtime's tz data (Intl), so daylight saving is followed automatically.
const Sessions = {
  VERSION: "sess-0.1",
  // The analysis day D runs from 05:30 IST on D to 05:30 IST on D+1 (= the UTC day, since IST has no DST).
  ANALYSIS_DAY: { tz: "Asia/Kolkata", time: "05:30" },
  // Analytical windows, not exchange hours. `days`: ISO weekdays (1 = Mon) of the window's local start date.
  WINDOWS: [
    { id: "asia", kind: "session", name: "Asian / Tokyo", short: "Asia", tz: "Asia/Tokyo", start: "09:00", end: "18:00", days: [1, 2, 3, 4, 5] },
    { id: "london", kind: "session", name: "London", short: "London", tz: "Europe/London", start: "08:00", end: "17:00", days: [1, 2, 3, 4, 5] },
    { id: "newyork", kind: "session", name: "New York", short: "NY", tz: "America/New_York", start: "08:00", end: "17:00", days: [1, 2, 3, 4, 5] },
    { id: "london_kz", kind: "killzone", name: "London Kill Zone", short: "London KZ", tz: "Europe/London", start: "07:00", end: "10:00", days: [1, 2, 3, 4, 5] },
    { id: "ny_kz", kind: "killzone", name: "New York Kill Zone", short: "NY KZ", tz: "America/New_York", start: "07:00", end: "10:00", days: [1, 2, 3, 4, 5] },
  ],
  OVERLAP: { id: "ldn_ny", name: "London–New York overlap", short: "LDN/NY overlap", of: ["london", "newyork"] },
  // Asian range: high/low of the completed 15M candles inside the Asian session; complete (knowable) at the session
  // end; the completed levels extend until the next Asian session starts.
  ASIAN_RANGE: { session: "asia", tf: "15M" },

  _fmt: {},
  _parts(sec, tz) {
    const f = Sessions._fmt[tz] || (Sessions._fmt[tz] = new Intl.DateTimeFormat("en-US", { timeZone: tz, hourCycle: "h23",
      year: "numeric", month: "2-digit", day: "2-digit", hour: "2-digit", minute: "2-digit", second: "2-digit" }));
    const p = {};
    for (const x of f.formatToParts(new Date(sec * 1000))) p[x.type] = x.value;
    return { y: +p.year, m: +p.month, d: +p.day, hh: +p.hour % 24, mm: +p.minute, ss: +p.second };
  },
  // UTC offset of `tz` at instant `sec`, in seconds (BST → 3600, EDT → -14400, IST → 19800).
  offset(sec, tz) {
    const p = Sessions._parts(sec, tz);
    return Date.UTC(p.y, p.m - 1, p.d, p.hh, p.mm, p.ss) / 1000 - sec;
  },
  localDate(sec, tz) {
    const p = Sessions._parts(sec, tz);
    return `${p.y}-${String(p.m).padStart(2, "0")}-${String(p.d).padStart(2, "0")}`;
  },
  // Wall time `hhmm` on local date `date` in `tz` → epoch seconds. Window times (07:00–18:00) never fall in a DST gap.
  localToUtc(date, hhmm, tz) {
    const [y, m, d] = date.split("-").map(Number), [hh, mm] = hhmm.split(":").map(Number);
    const wall = Date.UTC(y, m - 1, d, hh, mm) / 1000;
    const guess = wall - Sessions.offset(wall, tz);
    return wall - Sessions.offset(guess, tz);
  },
  shiftDate(date, n) { return new Date(Date.parse(date + "T00:00:00Z") + n * 86400000).toISOString().slice(0, 10); },
  isoWeekday(date) { return new Date(date + "T00:00:00Z").getUTCDay() || 7; },

  analysisDay(sec) {
    const { tz, time } = Sessions.ANALYSIS_DAY, d = Sessions.localDate(sec, tz);
    return sec < Sessions.localToUtc(d, time, tz) ? Sessions.shiftDate(d, -1) : d;
  },
  analysisDayStart(date) { return Sessions.localToUtc(date, Sessions.ANALYSIS_DAY.time, Sessions.ANALYSIS_DAY.tz); },

  // Every window instance overlapping [from, to), sorted by start. Overlapping sessions are all returned.
  windowsBetween(from, to, ids = null) {
    const out = [];
    for (const w of Sessions.WINDOWS) {
      if (ids && !ids.includes(w.id)) continue;
      const last = Sessions.localDate(to, w.tz);
      for (let d = Sessions.shiftDate(Sessions.localDate(from, w.tz), -1); d <= last; d = Sessions.shiftDate(d, 1)) {
        if (!w.days.includes(Sessions.isoWeekday(d))) continue;
        const start = Sessions.localToUtc(d, w.start, w.tz);
        let end = Sessions.localToUtc(d, w.end, w.tz);
        if (end <= start) end = Sessions.localToUtc(Sessions.shiftDate(d, 1), w.end, w.tz);
        if (start < to && end > from) out.push({ id: w.id, kind: w.kind, name: w.name, short: w.short, tz: w.tz, date: d, start, end });
      }
    }
    return out.sort((a, b) => a.start - b.start || a.id.localeCompare(b.id));
  },
  overlaps(windows) {
    const [a, b] = Sessions.OVERLAP.of, out = [];
    for (const x of windows.filter((w) => w.id === a))
      for (const y of windows.filter((w) => w.id === b)) {
        const start = Math.max(x.start, y.start), end = Math.min(x.end, y.end);
        if (start < end) out.push({ id: Sessions.OVERLAP.id, kind: "overlap", name: Sessions.OVERLAP.name, short: Sessions.OVERLAP.short, start, end });
      }
    return out;
  },
  // What a reader at `clock` may see of a window: nothing before it starts; up to the clock while it runs; its end
  // only once it has happened. A function of the clock alone, so stepping backwards removes what was not yet known.
  clip(w, clock) {
    if (w.start >= clock) return null;
    return { ...w, shownEnd: Math.min(w.end, clock), complete: w.end <= clock };
  },
  activeAt(clock) {
    const ws = Sessions.windowsBetween(clock - 86400, clock + 1);
    const on = ws.filter((w) => w.start <= clock && clock < w.end);
    return [...on, ...Sessions.overlaps(on).filter((o) => o.start <= clock && clock < o.end)];
  },

  // ---- Clocks and the session board (doc 73 §4): the chip's clock in a chosen zone, the sheet's sessions with
  // countdowns, and the ribbon's one session line. A function of `clock` alone (Live: now; Replay: the replay time).
  ZONES: [{ id: "ist", tz: "Asia/Kolkata", short: "IST" }, { id: "ny", tz: "America/New_York", short: "NY" },
    { id: "ldn", tz: "Europe/London", short: "LDN" }, { id: "utc", tz: "UTC", short: "UTC" }],
  BOARD: ["newyork", "london", "ldn_ny", "asia", "ny_kz"],
  CME: { tz: "America/New_York", close: "17:00", reopen: "18:00" },

  hhmm(sec, tz) {
    const p = Sessions._parts(sec, tz);
    return `${String(p.hh).padStart(2, "0")}:${String(p.mm).padStart(2, "0")}`;
  },

  dur(s) {
    s = Math.max(0, Math.round(s / 60)) * 60;
    const d = Math.floor(s / 86400), h = Math.floor((s % 86400) / 3600), m = Math.floor((s % 3600) / 60);
    return d ? `${d}d ${h}h` : h ? `${h}h ${String(m).padStart(2, "0")}m` : `${m}m`;
  },

  // Per board window: the one running at `clock`, else the next to start. { id, short, name, kind, on, start, end, left }
  board(clock) {
    const ws = Sessions.windowsBetween(clock - 86400, clock + 6 * 86400);
    const all = [...ws, ...Sessions.overlaps(ws)];
    return Sessions.BOARD.map((id) => {
      const mine = all.filter((w) => w.id === id && w.end > clock).sort((a, b) => a.start - b.start);
      const w = mine[0];
      if (!w) return { id, on: false, start: null, end: null };
      const on = w.start <= clock;
      return { id, short: w.short, name: w.name, kind: w.kind, on, start: w.start, end: w.end, left: on ? w.end - clock : w.start - clock };
    });
  },

  // The next CME daily close (17:00 New York, Mon–Fri) and reopen (18:00 New York, Sun–Thu) after `clock` — the 1D
  // candle boundary of data/daily.py. Calendar only: listed holidays are not applied here.
  cme(clock) {
    const tz = Sessions.CME.tz, d0 = Sessions.localDate(clock, tz);
    let close = null, reopen = null;
    for (let i = 0; i < 8 && (close === null || reopen === null); i++) {
      const d = Sessions.shiftDate(d0, i), wd = Sessions.isoWeekday(d);
      const c = Sessions.localToUtc(d, Sessions.CME.close, tz), r = Sessions.localToUtc(d, Sessions.CME.reopen, tz);
      if (close === null && wd <= 5 && c > clock) close = c;
      if (reopen === null && (wd <= 4 || wd === 7) && r > clock) reopen = r;
    }
    return { close, reopen };
  },

  // The ribbon's session line: a running kill zone, else the overlap, else the open session ending last, else the next
  // window to open. { text, on }
  headline(clock) {
    const b = Sessions.board(clock).filter((w) => w.start !== null);
    const on = b.filter((w) => w.on);
    const pick = on.find((w) => w.kind === "killzone") || on.find((w) => w.kind === "overlap") ||
      on.filter((w) => w.kind === "session").sort((a, c) => c.end - a.end)[0];
    if (pick) return { on: true, id: pick.id, text: `${pick.short} · ${Sessions.dur(pick.left)} left` };
    const next = b.filter((w) => w.kind === "session").sort((a, c) => a.start - c.start)[0];
    return next ? { on: false, id: next.id, text: `${next.short} opens in ${Sessions.dur(next.left)}` } : { on: false, id: null, text: "" };
  },

  // Asian high/low per Asian session that has started by `clock`, from completed candles closed by `clock` only
  // (forming candles and candles outside the session are ignored), so later candles can never change the result.
  asianRanges(bars, from, clock) {
    const out = [];
    for (const w of Sessions.windowsBetween(from, clock, [Sessions.ASIAN_RANGE.session])) {
      if (w.start >= clock) continue;
      const inside = bars.filter((b) => !b.forming && b.t >= w.start && b.ct <= w.end && b.ct <= clock);
      const complete = w.end <= clock;
      const r = { date: w.date, start: w.start, end: w.end, state: complete ? "complete" : "forming",
        knowableAt: complete ? w.end : null, high: null, low: null, highAt: null, lowAt: null, n: inside.length, extendUntil: null };
      for (const b of inside) {
        if (r.high === null || +b.h > +r.high) { r.high = b.h; r.highAt = b.t; }
        if (r.low === null || +b.l < +r.low) { r.low = b.l; r.lowAt = b.t; }
      }
      if (complete) {
        const next = Sessions.windowsBetween(w.end, w.end + 7 * 86400, [Sessions.ASIAN_RANGE.session]).find((x) => x.start >= w.end);
        r.extendUntil = Math.min(next ? next.start : w.end + 86400, clock);
      }
      out.push(r);
    }
    return out;
  },

  // Chart x of instant `t` over the drawn candles (sorted, `t` = open, UTC): `coordOf(i)` is the centre of candle i.
  // Interpolates inside a candle, so a boundary sits at the same instant on every timeframe; inside a gap between
  // candles (a market closure) it sits on the edge after the earlier candle.
  timeToX(t, bars, tfSec, coordOf) {
    if (!bars.length) return null;
    const sp = bars.length > 1 ? coordOf(1) - coordOf(0) : 6;
    let lo = 0, hi = bars.length - 1;
    if (t < bars[0].t) return coordOf(0) - sp / 2 - ((bars[0].t - t) / tfSec) * sp;
    while (lo < hi) { const mid = (lo + hi + 1) >> 1; if (bars[mid].t <= t) lo = mid; else hi = mid - 1; }
    const frac = (t - bars[lo].t) / tfSec;
    if (frac > 1 && lo < bars.length - 1) return coordOf(lo) + sp / 2;
    return coordOf(lo) - sp / 2 + frac * sp;
  },
};
if (typeof module !== "undefined") module.exports = Sessions;
