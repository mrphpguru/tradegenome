"""Where a strategy's backtest result came from (doc 111 §10.9): cohort splits of its own trades, with sample sizes,
and one plain paragraph built from them. Past facts only: no advice, no causes, no predictions. The page only shows it."""
from __future__ import annotations

from bots.tradegenome_sentinel import session_catalog as sc

SMALL = 5  # a group with fewer trades is marked "few trades"
TOP = 5
EXIT_LABEL = {"target": "Target reached", "stop": "Stop hit", "time": "Time exit", "trail": "Trailing stop", "other": "Other exit"}
EXIT_KIND = {"stop": "stop", "sl": "stop", "be": "stop", "target": "target", "tp": "target", "1R": "target", "2R": "target",
             "3R": "target", "time": "time", "trail": "trail"}


def _val(t: dict, unit: str) -> float:
    return float((t.get("r") if unit == "R" else t.get("net_pts")) or 0.0)


def _fmt(x: float, unit: str) -> str:
    return f"{x:+.1f} {unit}" if unit == "R" else f"{x:+,.1f} pts"


def _exit(t: dict) -> str:
    kind = EXIT_KIND.get(str(t.get("exit_kind")))
    if kind is None and t.get("exit") is not None:
        kind = "stop" if t["exit"] == t.get("stop") else "target" if t["exit"] == t.get("target") else None
    return kind or "other"


def _session(t: dict, market: str) -> str | None:
    if t.get("entry_ms") is None:
        return None
    try:
        return sc.label(sc.session_of(int(t["entry_ms"]), market), short=False)
    except Exception:  # an unknown market's session set: the split is left out, never guessed
        return None


def _rows(groups: dict[str, list[dict]], unit: str, order: list[str] | None = None) -> list[dict]:
    keys = order or sorted(groups, key=lambda k: -abs(sum(_val(t, unit) for t in groups[k])))
    out = []
    for k in keys:
        ts = groups.get(k) or []
        if not ts:
            continue
        wins = sum(1 for t in ts if t.get("result") == "win")
        out.append({"label": k, "trades": len(ts), "net": round(sum(_val(t, unit) for t in ts), 2),
                    "win_pct": round(100 * wins / len(ts), 1), "small": len(ts) < SMALL})
    return out


def _group(trades: list[dict], key) -> dict[str, list[dict]]:
    g: dict[str, list[dict]] = {}
    for t in trades:
        k = key(t)
        if k is not None:
            g.setdefault(k, []).append(t)
    return g


def _trades(n: int) -> str:
    return f"{n} trade" if n == 1 else f"{n} trades"


def where_from(trades: list[dict], market: str, random_pct: float | None = None, others: list[dict] | None = None) -> dict | None:
    """None below SMALL trades. Otherwise {unit, trades, net, groups: [{id, title, rows}], top: {...}, lines: [sentence], text}."""
    if len(trades) < SMALL:
        return None
    unit = "R" if all(t.get("r") is not None for t in trades) else "pts"
    net = round(sum(_val(t, unit) for t in trades), 2)
    ordered = sorted(trades, key=lambda t: t["exit_ms"])
    half = len(ordered) // 2
    groups = [
        {"id": "side", "title": "Long and short", "rows": _rows(_group(trades, lambda t: "Long" if t["side"] == "long" else "Short"), unit, ["Long", "Short"])},
        {"id": "session", "title": "By session", "rows": _rows(_group(trades, lambda t: _session(t, market)), unit)},
        {"id": "exit", "title": "How trades ended", "rows": _rows(_group(trades, lambda t: EXIT_LABEL[_exit(t)]), unit, list(EXIT_LABEL.values()))},
        {"id": "time", "title": "Over time", "rows": _rows({"First half of the test": ordered[:half], "Second half of the test": ordered[half:]}, unit,
                                                           ["First half of the test", "Second half of the test"])},
    ]
    groups = [g for g in groups if len(g["rows"]) > 1 or g["id"] == "exit"]
    gained = net > 0
    big = sorted(trades, key=lambda t: _val(t, unit), reverse=gained)[:TOP]
    big_net = round(sum(_val(t, unit) for t in big), 2)
    rest_net = round(net - big_net, 2)
    top = {"label": f"The {TOP} largest {'wins' if gained else 'losses'}", "trades": len(big), "net": big_net,
           "rest_label": f"The other {len(trades) - len(big)} trades", "rest_net": rest_net}

    s = [f"Over {_trades(len(trades))} the backtest {'gained' if net > 0 else 'lost' if net < 0 else 'ended flat at'} "
         f"{_fmt(net, unit)} after fees."]
    side = next(g for g in groups if g["id"] == "side") if any(g["id"] == "side" for g in groups) else None
    if side:
        s.append(" ".join(f"{r['label']} trades: {_fmt(r['net'], unit)} over {_trades(r['trades'])}." for r in side["rows"]))
    ses = next((g for g in groups if g["id"] == "session"), None)
    if ses:
        lead = ses["rows"][0]
        s.append(f"The largest part by session was {lead['label']}: {_fmt(lead['net'], unit)} over {_trades(lead['trades'])}"
                 f"{' (few trades)' if lead['small'] else ''}.")
    s.append(f"{top['label']} add up to {_fmt(big_net, unit)}; {top['rest_label'].lower()} {_fmt(rest_net, unit)}.")
    ex = {r["label"]: r for r in next(g for g in groups if g["id"] == "exit")["rows"]}
    parts = [f"{r['trades']} at the stop ({_fmt(r['net'], unit)})" if k == "Stop hit" else
             f"{r['trades']} at the target ({_fmt(r['net'], unit)})" if k == "Target reached" else
             f"{r['trades']} by time ({_fmt(r['net'], unit)})" if k == "Time exit" else
             f"{r['trades']} on the trailing stop ({_fmt(r['net'], unit)})" if k == "Trailing stop" else
             f"{r['trades']} another way ({_fmt(r['net'], unit)})"
             for k, r in ex.items()]
    parts = [p for p in parts if p]
    if parts:
        s.append("Trades ended " + ", ".join(parts) + ".")
    tm = next((g for g in groups if g["id"] == "time"), None)
    if tm:
        a, b = tm["rows"]
        s.append(f"The first half of the test made {_fmt(a['net'], unit)}, the second half {_fmt(b['net'], unit)}.")
    if random_pct is not None:
        s.append(f"Same-risk random entries did worse in {random_pct:g} % of runs.")
    lost = [o.get("name") or o.get("market") for o in others or [] if o.get("net") is not None and o["net"] <= 0]
    if lost:
        s.append(f"The same rules lost on {', '.join(lost)}.")
    return {"unit": unit, "trades": len(trades), "net": net, "groups": groups, "top": top, "lines": s, "text": " ".join(s)}
