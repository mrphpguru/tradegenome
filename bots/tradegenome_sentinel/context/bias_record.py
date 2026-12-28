"""The bias record (106_BIAS_RECORD.md; owner 9 Dec 2026): what the multi-timeframe labels said, stored for every market
and every strategy setup, so any trade can be read against the bias of its moment.

- market_bias_runs: each timeframe's regime label as runs (a row only when the label or the volatility changes),
  written by each market's chart job from its own regime rows (`sync`, after a build) — the chart's numbers; runs older
  than the first stored one are filled in too (a timeframe added later gets its whole history, 28 Dec 2026).
- setup_biases: one row per strategy setup, written by the alert job when the setup's card goes out (`save_setup`).

The label at t = the newest run known at or before t (`at`): the same row trader_view.row reads (rows closed at or before
t, never later ones). The bias is bias-0.1 (setups/stage_a_bias.py DEFAULT: 4H 1H 30M 15M, strict majority), the
meter is the chart's agreement meter (context/trader_view.py). Facts only here; since 28 Dec 2026 (owner) a BUILDER rule may
decide with it (Mark Library bias, marks/bias.py, only-if bias_side); live engines stay as they are.
"""
from __future__ import annotations

from bisect import bisect_right
from datetime import datetime

from bots.tradegenome_sentinel.context import trader_view as tv
from bots.tradegenome_sentinel.setups import stage_a_bias as B

TFS = ("1D", "4H", "1H", "30M", "15M", "5M")  # stored; 3M / 1M are shown on the chart but never vote and change too often
VERSION = {"1D": "regime-0.4"} | {tf: "regime-0.3" for tf in TFS if tf != "1D"}
VERSIONS = "bias-0.1/regime-0.3"
RELATION = {"long": {"long": "with", "short": "against"}, "short": {"short": "with", "long": "against"}}


# ---- runs ---------------------------------------------------------------------------------------------------------------

def _opened_ms(r: dict) -> int:
    v = r.get("opened_at")
    return int(datetime.fromisoformat(v).timestamp() * 1000) if isinstance(v, str) else int(r["at_ms"])


def runs(rows: list[dict]) -> list[dict]:
    """A timeframe's regime rows (oldest first: at_ms, label, volatility, opened_at) → runs of equal (label, volatility)."""
    out: list[dict] = []
    for r in rows or []:
        key = (r["label"], r.get("volatility"))
        if out and (out[-1]["label"], out[-1]["volatility"]) == key:
            out[-1]["last_ms"], out[-1]["bars"] = int(r["at_ms"]), out[-1]["bars"] + 1
        else:
            out.append({"label": r["label"], "volatility": r.get("volatility"), "opened_ms": _opened_ms(r),
                        "known_ms": int(r["at_ms"]), "last_ms": int(r["at_ms"]), "bars": 1})
    return out


def sync(conn, instrument_id: int, regime: dict[str, list[dict]]) -> int:
    """Store the runs this build knows and the database does not (and stretch the newest stored run). Returns rows
    written. Idempotent: run twice, the second writes nothing."""
    written = 0
    with conn.cursor() as c:
        for tf in TFS:
            rs = runs(regime.get(tf) or [])
            if not rs:
                continue
            c.execute("SELECT known_ms, last_ms FROM market_bias_runs WHERE instrument_id=%s AND tf=%s ORDER BY known_ms DESC LIMIT 1",
                      (instrument_id, tf))
            top = c.fetchone()
            last_known = int(top[0]) if top else -1
            c.execute("SELECT MIN(known_ms) FROM market_bias_runs WHERE instrument_id=%s AND tf=%s", (instrument_id, tf))
            first = c.fetchone()
            first_known = int(first[0]) if first and first[0] is not None else None
            # owner 28 Dec 2026 (the bias may decide builder rules): the older history the chart holds fills the store too, so a
            # timeframe added later (30M from Oct) has its labels for the whole test period; known_ms keeps it causal
            new = [r for r in rs if r["known_ms"] > last_known or (first_known is not None and r["known_ms"] < first_known)]
            cur = next((r for r in rs if r["known_ms"] == last_known), None)
            if cur is not None and top is not None and cur["last_ms"] != int(top[1]):
                c.execute("UPDATE market_bias_runs SET last_ms=%s, bars=%s WHERE instrument_id=%s AND tf=%s AND known_ms=%s",
                          (cur["last_ms"], cur["bars"], instrument_id, tf, last_known))
                written += 1
            if new:
                c.executemany("INSERT IGNORE INTO market_bias_runs (instrument_id, tf, version, label, volatility, opened_ms, known_ms, last_ms, bars) "
                              "VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s)",
                              [(instrument_id, tf, VERSION[tf], r["label"], r["volatility"], r["opened_ms"], r["known_ms"], r["last_ms"], r["bars"])
                               for r in new])
                written += len(new)
    conn.commit()
    return written


def load(conn, instrument_id: int, since_ms: int = 0) -> dict[str, list[tuple]]:
    """tf → [(known_ms, label, volatility, opened_ms)] oldest first; one query, index-ordered. `since_ms` keeps the run
    in force at since_ms too."""
    out: dict[str, list[tuple]] = {tf: [] for tf in TFS}
    with conn.cursor() as c:
        for tf in TFS:
            c.execute("SELECT known_ms, label, volatility, opened_ms FROM market_bias_runs WHERE instrument_id=%s AND tf=%s "
                      "AND known_ms >= COALESCE((SELECT MAX(known_ms) FROM market_bias_runs WHERE instrument_id=%s AND tf=%s AND known_ms <= %s), 0) "
                      "ORDER BY known_ms", (instrument_id, tf, instrument_id, tf, since_ms))
            out[tf] = [(int(k), lab, vol, int(o)) for k, lab, vol, o in c.fetchall()]
    return out


# ---- the snapshot at a moment ---------------------------------------------------------------------------------------------

def rows_at(loaded: dict[str, list[tuple]], t_ms: int) -> list[dict]:
    """Each stored timeframe's label known at t (status closed | missing), in trader_view's row shape."""
    out = []
    for tf in TFS:
        rs = loaded.get(tf) or []
        i = bisect_right(rs, t_ms, key=lambda r: r[0])
        if not i:
            out.append({"tf": tf, "status": "missing", "dir": "na"})
            continue
        k, lab, vol, _ = rs[i - 1]
        out.append({"tf": tf, "status": "closed", "label": lab, "dir": tv.DIRECTION.get(lab, "na"), "volatility": vol})
    return out


def snapshot(rows: list[dict]) -> dict:
    """The bias (bias-0.1), the meter and every timeframe's label from trader_view-shaped rows (chart or store)."""
    by = {r["tf"]: r for r in rows}
    d = B.decide(B.DEFAULT, {tf: {"status": by[tf]["status"] if tf in by else "unavailable", "label": by.get(tf, {}).get("label")}
                             for tf in B.DEFAULT.tfs})
    mt = tv.meter(rows)
    return {"bias": d["direction"], "bull": d["bull"], "bear": d["bear"], "n": d["n"], "meter": mt["score"],
            "labels": {tf: (by.get(tf) or {}).get("label") for tf in TFS},
            "vol": {tf: (by.get(tf) or {}).get("volatility") for tf in ("4H", "1H")},
            "missing": [tf for tf in TFS if (by.get(tf) or {}).get("status") != "closed"], "versions": VERSIONS}


def relation(side: str | None, snap: dict) -> str | None:
    """with | wait | against: the bias against the setup's side (long / short)."""
    if side not in ("long", "short") or not snap:
        return None
    return "wait" if snap["bias"] == "WAIT" else RELATION[side][snap["bias"]]


def tf_relation(side: str | None, label: str | None) -> str | None:
    """with | sideways | against for one timeframe's label (trader_view.relation); None without a label."""
    if side not in ("long", "short") or not label:
        return None
    return tv.relation(1 if side == "long" else -1, tv.DIRECTION.get(label, "na"))


WORD = {"trending_up": "up", "trending_down": "down", "transition_up": "turning up", "transition_down": "turning down",
        "ranging": "sideways"}


ICON = {"with": "✅", "against": "❌", "wait": "⚪"}


def line(snap: dict | None, side: str | None) -> str:
    """One line for a setup card: 🧭 Bias SHORT 3/4 · with the sell · 4H down · 1H sideways."""
    if not snap:
        return "❔ Bias: not known (the chart's labels could not be read)"
    rel = relation(side, snap)
    k = snap["bear"] if snap["bias"] == "short" else snap["bull"] if snap["bias"] == "long" else max(snap["bull"], snap["bear"])
    what = {"with": f"with the {'buy' if side == 'long' else 'sell'}", "against": f"against the {'buy' if side == 'long' else 'sell'}",
            "wait": "no clear majority"}.get(rel or "", "")
    big = " · ".join(f"{tf} {WORD.get(snap['labels'].get(tf) or '', '—')}" for tf in ("4H", "1H"))
    icon = ICON.get(rel or "", "⚪")  # owner 9 Dec 2026: see with / against at a glance
    return f"{icon} Bias {snap['bias'].upper() if snap['bias'] != 'WAIT' else 'WAIT'} {k}/{snap['n']}{' · ' + what if what else ''} · {big}"


def save_setup(conn, engine: str, instrument_id: int, key: str, at_ms: int, side: str | None, snap: dict, source: str,
               grade: str | None = None, liq: dict | None = None) -> None:
    lab, vol = snap["labels"], snap["vol"]
    with conn.cursor() as c:
        c.execute("INSERT IGNORE INTO setup_biases (engine, instrument_id, setup_key, at_ms, side, bias, relation, bull, bear, meter, "
                  "l_1d, l_4h, l_1h, l_30m, l_15m, l_5m, v_4h, v_1h, missing, source, versions, grade, liq_flow, liq_tp, liq_sl, liq_last) "
                  "VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)",
                  (engine, instrument_id, str(key)[:64], int(at_ms), side, snap["bias"], relation(side, snap), snap["bull"], snap["bear"],
                   snap["meter"], lab.get("1D"), lab.get("4H"), lab.get("1H"), lab.get("30M"), lab.get("15M"), lab.get("5M"),
                   vol.get("4H"), vol.get("1H"), ",".join(snap["missing"]) or None, source, snap["versions"], grade,
                   (liq or {}).get("flow"), (liq or {}).get("tp"), (liq or {}).get("sl"), (liq or {}).get("last")))
    conn.commit()


# ---- for the tracker: values at many instants of one market (one query per timeframe) ------------------------------------

_LOADED: dict = {}  # (instrument_id, minute) → loaded runs, so a page build reads the store once a minute


def snaps_at(pair: str, ms_list: list[int], conn=None) -> dict[int, dict]:
    import time

    from bots.tradegenome_sentinel.store import instrument_bars
    from bots.tradegenome_sentinel.store.db import connect
    if not ms_list:
        return {}
    own = conn is None
    conn = conn or connect()
    try:
        iid = instrument_bars.instrument_id(conn, pair)
        k = (iid, int(time.time() // 60))
        if k not in _LOADED:
            _LOADED.clear()
            _LOADED[k] = load(conn, iid)
        loaded = _LOADED[k]
    finally:
        if own:
            conn.close()
    return {ms: snapshot(rows_at(loaded, ms)) for ms in ms_list}
