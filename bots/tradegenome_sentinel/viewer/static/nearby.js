// Facts near price (fnp-0.1): pure helpers for the Sentinel viewer, shared by app.js and the Node tests
// (tests/test_sentinel_viewer_nearby.py). Display only — nothing here feeds the fact builders, the engine or a ranking.
// Times are epoch seconds (UTC). A candle is {t: open, ct: close, o, h, l, c}; `forming: true` marks an unfinished one.
// Prices are compared as exact decimals (integers at 1e-8), never as floats, so equal distances are really equal.
const Nearby = {
  VERSION: "fnp-0.1",
  CAP: 20,
  ts(iso) { return Math.floor(Date.parse(iso) / 1000); },

  units(v) {
    const s = String(v).trim();
    if (/e/i.test(s)) return Math.round(Number(s) * 1e8);
    const neg = s.startsWith("-"), [i, f = ""] = s.replace(/^[-+]/, "").split(".");
    const u = Number(i || "0") * 1e8 + Number((f + "00000000").slice(0, 8));
    return neg ? -u : u;
  },
  price(u, dp = 2) { return (u / 1e8).toFixed(dp); },

  isZone(f) { return f.kind === "fvg" || f.kind === "ob"; },
  isPd(f) { return f.kind === "liq.pdh" || f.kind === "liq.pdl"; },
  group(f) { return Nearby.isZone(f) ? "zone" : f.kind === "liq.pool" ? "pool" : Nearby.isPd(f) ? "pd" : "level"; },
  // The timeframe of a fact's source candle: PDH/PDL are a 1M minute (the day's extreme), every other fact its own tf.
  sourceTf(f) { return Nearby.isPd(f) ? "1M" : f.tf; },

  // Reference price: the close of the latest completed 1M candle at or before asOf — the same rule in Live and Replay
  // and on every timeframe tab. Forming / settling candles are never a reference (they are never a fact input).
  refPrice(day, asOf) {
    let best = null;
    for (const b of ((day && day.bars) || {})["1M"] || []) {
      if (!b.forming && b.ct <= asOf && (best === null || b.ct > best.ct)) best = b;
    }
    return best ? { price: best.c, u: Nearby.units(best.c), t: best.t, ct: best.ct } : null;
  },

  // Signed = fact − reference (positive above price, negative below). Zones measure to the nearest edge; a reference
  // inside the zone is distance 0, "inside".
  distance(f, refU) {
    let signed, inside = false;
    if (Nearby.isZone(f)) {
      const top = Nearby.units(f.attributes.top), bottom = Nearby.units(f.attributes.bottom);
      if (refU > top) signed = top - refU;
      else if (refU < bottom) signed = bottom - refU;
      else { signed = 0; inside = true; }
    } else signed = Nearby.units(f.price) - refU;
    return { signed, abs: Math.abs(signed), inside, where: inside ? "inside" : signed > 0 ? "above" : signed < 0 ? "below" : "at" };
  },

  // The facts the table may show (unchanged rule): confirmed, not pooled / expired / unknown; active or touched, or
  // changed within the last 2 hours.
  eligible(f, st, asOf) {
    if (st === "pending" || st === "pooled" || st === "expired" || st === "unknown") return false;
    if (st === "active" || st === "touched") return true;
    const seen = f.events.filter((e) => Nearby.ts(e.at) <= asOf);
    const lastEv = seen[seen.length - 1];
    return !!lastEv && asOf - Nearby.ts(lastEv.at) <= 7200;
  },

  // Deterministic order: |distance|, then the most recently confirmed, then tf, kind and the fact id.
  compare(a, b) {
    const s = (x, y) => (x < y ? -1 : x > y ? 1 : 0);
    const cms = (f) => (f.confirmed_at_ms !== undefined ? f.confirmed_at_ms : Nearby.ts(f.confirmed_at) * 1000);
    return a.abs - b.abs || cms(b.f) - cms(a.f) || s(a.f.tf, b.f.tf) || s(a.f.kind, b.f.kind) || s(a.f.id, b.f.id);
  },

  DEFAULT_FILTERS: { side: "all", tf: "all", state: "all", groups: { level: true, pool: true, pd: true, zone: true } },
  passes(r, flt) {
    const x = { ...Nearby.DEFAULT_FILTERS, ...(flt || {}) }, g = { ...Nearby.DEFAULT_FILTERS.groups, ...(x.groups || {}) };
    if (x.side === "above" && r.where === "below") return false;
    if (x.side === "below" && r.where === "above") return false;
    if (x.tf !== "all" && r.f.tf !== x.tf) return false;
    if (x.state !== "all" && r.st !== x.state) return false;
    return g[Nearby.group(r.f)] !== false;
  },

  // One merged list, nearest first. stateAt is the page's point-in-time projection (passed in, never duplicated).
  list(facts, ref, asOf, stateAt, flt, cap = Nearby.CAP) {
    if (!ref) return { rows: [], eligible: 0, matching: 0 };
    const all = [];
    for (const f of facts) {
      const st = stateAt(f, asOf);
      if (Nearby.eligible(f, st, asOf)) all.push({ f, st, ...Nearby.distance(f, ref.u) });
    }
    all.sort(Nearby.compare);
    const match = all.filter((r) => Nearby.passes(r, flt));
    return { rows: match.slice(0, cap), eligible: all.length, matching: match.length };
  },

  // ---- source candles --------------------------------------------------------------------------------------------
  closedBars(day, tf, asOf) { return (((day && day.bars) || {})[tf] || []).filter((b) => !b.forming && b.ct <= asOf); },

  missing(day, tf, at, asOf, edge) {
    const all = (((day && day.bars) || {})[tf] || []).filter((b) => !b.forming);
    let reason;
    if (!all.length) reason = `no ${tf} candles are loaded`;
    else if (at < all[0].t) reason = `before the loaded ${tf} history`;
    else if (all.some((b) => (edge === "open" ? b.t : b.ct) === at)) reason = `that ${tf} candle has not closed at this time`;
    else reason = `no valid ${tf} candle ${edge === "open" ? "opens" : "closes"} at that time in the loaded data`;
    return { status: "missing", tf, at, edge, reason, loadedFrom: all.length ? all[0].t : null };
  },
  exactOpen(day, tf, t, asOf) {
    const bar = Nearby.closedBars(day, tf, asOf).find((b) => b.t === t);
    return bar ? { status: "exact", tf, bar } : Nearby.missing(day, tf, t, asOf, "open");
  },
  exactClose(day, tf, ct, asOf) {
    const bar = Nearby.closedBars(day, tf, asOf).find((b) => b.ct === ct);
    return bar ? { status: "exact", tf, bar } : Nearby.missing(day, tf, ct, asOf, "close");
  },

  // The source candle's own prices against the fact, where the definition fixes them (a check, never a lookup key).
  priceCheck(f, bar) {
    const u = Nearby.units;
    if (f.kind === "liq.level" || Nearby.isPd(f)) {
      const hi = f.side === "buy_side";
      return { ok: u(hi ? bar.h : bar.l) === u(f.price), what: `candle ${hi ? "high" : "low"} = fact price` };
    }
    if (f.kind === "ob") {
      return { ok: u(bar.h) === u(f.attributes.top) && u(bar.l) === u(f.attributes.bottom), what: "candle range = zone" };
    }
    return null;
  },

  // Source identity of a confirmed fact: the candle opening at formed_at (on its source tf) and the candle closing at
  // confirmed_at. Exact time equality only; a candle is never chosen by price. Nothing is resolved before confirmation.
  sources(f, day, asOf, facts) {
    const confirmed = Nearby.ts(f.confirmed_at);
    if (confirmed > asOf) return { status: "pending" };
    const tf = Nearby.sourceTf(f), formed = Nearby.ts(f.formed_at);
    const out = { status: "ok", tf, formed, confirmed };
    out.source = Nearby.exactOpen(day, tf, formed, asOf);
    if (out.source.status === "exact") out.source.check = Nearby.priceCheck(f, out.source.bar);
    out.confirm = Nearby.exactClose(day, tf, confirmed, asOf);
    if (Nearby.isPd(f) && out.source.status !== "exact") out.containing = Nearby.containing(day, "1H", formed, asOf);
    if (f.kind === "fvg" && out.source.status === "exact") out.first = Nearby.fvgFirst(f, day, asOf, out.source.bar, out.confirm);
    if (f.derived_from && f.derived_from.length) {
      out.members = f.derived_from.map((id) => {
        const m = (facts || []).find((x) => x.id === id);
        if (!m || Nearby.ts(m.confirmed_at) > asOf) return { id, status: "not loaded", reason: "fact not in this day's payload" };
        const src = Nearby.exactOpen(day, Nearby.sourceTf(m), Nearby.ts(m.formed_at), asOf);
        return { id, fact: m, source: src };
      });
    }
    out.shared = Nearby.shared(f, facts || [], asOf);
    return out;
  },

  // D5: the 1H candle that contains a 1M source minute — only when that candle is loaded, closed by asOf and
  // [t, ct) verifiably contains the minute. Labelled as containing, never as the source.
  containing(day, tf, t, asOf) {
    const bar = Nearby.closedBars(day, tf, asOf).find((b) => b.t <= t && t + 60 <= b.ct);
    return bar ? { status: "containing", tf, bar, minute: t }
      : { status: "missing", tf, at: t, reason: `no loaded ${tf} candle contains that minute` };
  },

  // FVG candle i−1 is not recorded: it is inferred as the loaded candle closing where i opens, and its gap edge is
  // compared with the zone (bull: high(i−1) = bottom; bear: low(i−1) = top).
  fvgFirst(f, day, asOf, mid, confirm) {
    const prev = Nearby.closedBars(day, f.tf, asOf).filter((b) => b.ct <= mid.t).pop();
    if (!prev) return { status: "inferred-missing", tf: f.tf, reason: "no earlier loaded candle" };
    const u = Nearby.units, bull = f.side === "bull";
    const edge = u(bull ? prev.h : prev.l) === u(bull ? f.attributes.bottom : f.attributes.top);
    const far = confirm.status === "exact" && u(bull ? confirm.bar.l : confirm.bar.h) === u(bull ? f.attributes.top : f.attributes.bottom);
    const contiguous = prev.ct === mid.t && confirm.status === "exact" && mid.ct === confirm.bar.t;
    return { status: "inferred", tf: f.tf, bar: prev, contiguous, edgesMatch: edge && far };
  },

  // Other confirmed facts formed on, or confirmed at the close of, the same candle. Facts not yet confirmed at asOf
  // are never listed (that would show the future).
  shared(f, facts, asOf) {
    const tf = Nearby.sourceTf(f), formed = Nearby.ts(f.formed_at), confirmed = Nearby.ts(f.confirmed_at);
    const known = facts.filter((g) => g.id !== f.id && Nearby.sourceTf(g) === tf && Nearby.ts(g.confirmed_at) <= asOf);
    return { formed: known.filter((g) => Nearby.ts(g.formed_at) === formed).map((g) => g.id),
             confirmed: known.filter((g) => Nearby.ts(g.confirmed_at) === confirmed).map((g) => g.id) };
  },

  // ---- events (D6) ------------------------------------------------------------------------------------------------
  // Only `taken` records its candle (attributes.minute_utc). For the rest the candle is inferred from the definition:
  // the candle of that timeframe closing at the event time. Inferred is never presented as a source identity.
  EVENT_TF: { sweep: "15M", run: "15M", sweep_failed: "15M", sweep_unresolved: "15M", touch: "1M", ce: "1M", fill: "1M" },
  eventCandle(f, e, day, asOf) {
    const at = Nearby.ts(e.at);
    if (at > asOf) return null;
    if (e.kind === "taken" && e.attributes && e.attributes.minute_utc) {
      const r = Nearby.exactOpen(day, "1M", Nearby.ts(e.attributes.minute_utc), asOf);
      return { ...r, basis: "recorded minute_utc" };
    }
    const tf = Nearby.EVENT_TF[e.kind] || (e.kind === "invalid" ? f.tf : null);
    if (!tf) return { status: "none", reason: "time-based event; no candle" };
    const bar = Nearby.closedBars(day, tf, asOf).find((b) => b.ct === at);
    return bar ? { status: "inferred", tf, bar, basis: `${tf} candle closing at the event time (from the definition)` }
      : { status: "inferred-missing", tf, reason: `no loaded ${tf} candle closes at the event time` };
  },

  // What Locate highlights: the exact source candle, else (PDH/PDL) the verified containing 1H candle, else nothing.
  locateTarget(res) {
    if (!res || res.status !== "ok") return null;
    if (res.source.status === "exact") return { tf: res.source.tf, t: res.source.bar.t, kind: "source" };
    if (res.containing && res.containing.status === "containing") return { tf: res.containing.tf, t: res.containing.bar.t, kind: "containing" };
    return null;
  },
};
if (typeof module !== "undefined") module.exports = Nearby;
