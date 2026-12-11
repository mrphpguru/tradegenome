// Live price (11_LIVE_VIEWER.md §12): CoinDCX's trades drawn on the forming candle. Display only. The polled feed stays
// the source of stored candles, facts, strategies and alerts; nothing here writes to S.day or reaches the server. A closed
// candle is always the server's. Pure helpers, shared by app.js and the Node tests (tests/test_sentinel_live_tick.py).
const LiveTick = {
  FRESH_MS: 30000,  // nothing heard from the stream for this long: treat it as gone and show the polled feed again
  KEEP_MINUTES: 1500,

  empty() { return { minutes: [], price: null, lastT: 0, lastRecv: 0 }; },

  // One trade: price and exchange time in ms. Returns false for a row that cannot be a trade.
  add(st, price, T, recvMs = 0) {
    const p = +price, at = +T;
    if (!Number.isFinite(p) || p <= 0 || !Number.isFinite(at) || at <= 0) return false;
    const t = Math.floor(at / 60000) * 60;
    let i = st.minutes.length - 1;
    while (i >= 0 && st.minutes[i].t > t) i--;
    let m = i >= 0 && st.minutes[i].t === t ? st.minutes[i] : null;
    if (!m) {
      m = { t, o: p, h: p, l: p, c: p, first: at, last: at };
      st.minutes.splice(i + 1, 0, m);
      if (st.minutes.length > this.KEEP_MINUTES) st.minutes.shift();
    } else {
      m.h = Math.max(m.h, p); m.l = Math.min(m.l, p);
      if (at >= m.last) { m.c = p; m.last = at; }
      if (at < m.first) { m.o = p; m.first = at; }
    }
    if (at >= st.lastT) { st.lastT = at; st.price = p; }
    st.lastRecv = Math.max(st.lastRecv, recvMs);
    return true;
  },

  fresh(st, connected, nowMs) { return !!connected && st.price !== null && nowMs - st.lastRecv < this.FRESH_MS; },

  // After one poll of /api/live/ticks: only the viewer's own "connected: false" ends the live price at once. A poll
  // with no answer (timed out while the viewer was busy with its minute build, or a dropped phone request) keeps the
  // last state; FRESH_MS then decides (owner 11 Dec 2026: the gold forming candle flipped to the grey 10 s candle).
  connectedAfter(was, answer) { return answer == null ? !!was : !!answer.connected; },

  // The trades of [from, to): open, high, low, close; null when there were none.
  range(st, from, to) {
    let out = null;
    for (const m of st.minutes) {
      if (m.t < from || m.t >= to) continue;
      if (!out) out = { o: m.o, h: m.h, l: m.l, c: m.c };
      else { out.h = Math.max(out.h, m.h); out.l = Math.min(out.l, m.l); out.c = m.c; }
    }
    return out;
  },

  // A copy of the server's unfinished candles (oldest first) with the trades on them, plus a candle for each bucket
  // the server has not reached yet (the feed polls every 10 s, so a new candle starts here first).
  bars(list, st, closedEnd, tfSec) {
    const out = list.map((b) => {
      const r = this.range(st, b.t, b.ct);
      return r ? { ...b, h: String(Math.max(+b.h, r.h)), l: String(Math.min(+b.l, r.l)), c: String(r.c) } : b;
    });
    let end = out.length ? out[out.length - 1].ct : closedEnd;
    for (const m of st.minutes) {
      if (m.t < end) continue;
      const t = m.t - (m.t % tfSec), r = this.range(st, t, t + tfSec);
      if (t < end) continue;  // a bucket that began before the known candles end: not ours to draw
      out.push({ t, ct: t + tfSec, o: String(r.o), h: String(r.h), l: String(r.l), c: String(r.c), v: null, forming: true });
      end = t + tfSec;
    }
    return out;
  },

  // The portfolio with this page's market revalued at the trade price, so every P&L on the page uses one price.
  // Other markets keep the server's numbers.
  revalue(pf, pair, price) {
    if (!pf || price === null || !(pf.positions || []).some((p) => p.pair === pair)) return pf;
    const rate = pf.rate != null ? +pf.rate : null;
    let total = pf.total_usdt != null ? +pf.total_usdt : null;
    const pnlAt = (side, qty, entry) => (side === "long" ? 1 : -1) * (price - +entry) * +qty;
    const positions = pf.positions.map((p) => {
      if (p.pair !== pair || p.entry == null || p.qty == null) return p;
      const pnl = pnlAt(p.side, p.qty, p.entry);
      if (total !== null && p.pnl_usdt != null) total += pnl - +p.pnl_usdt;
      return { ...p, last: String(price), pnl_usdt: String(pnl), pnl_inr: rate ? String(pnl * rate) : p.pnl_inr,
        roe_pct: p.margin_usdt && +p.margin_usdt ? String(pnl / +p.margin_usdt * 100) : p.roe_pct,
        lots: (p.lots || []).map((l) => {
          if (l.qty == null || l.entry == null) return l;
          const v = pnlAt(l.side, l.qty, l.entry);
          return { ...l, pnl_usdt: String(v), pnl_inr: rate ? String(v * rate) : l.pnl_inr };
        }) };
    });
    return { ...pf, positions, total_usdt: total === null ? pf.total_usdt : String(total),
      total_inr: total !== null && rate ? String(total * rate) : pf.total_inr };
  },
};
