"""When to warn and what to say (62_NEWS_RISK.md §9). Pure: decide() gets the schedule, positions, forming setups,
prices, past stats, the sent keys and the clock, and returns messages. Sentinel only warns: nothing here can reach an
order, and a test checks this module imports no order code.

Owner, 07-11-2026: "I want always warn. If trade open warn multiple time and some red warning."
  digest 07:00 IST · T-60 always (tier 1) · T-15 if a position or a forming setup · T-5 and T+3 with a position ·
  TIME CHANGED / CONFLICT once each · daily and weekly reopen only with a position open across it.
A stage is sent inside its own few minutes only: a stage missed while the job was down is never sent late.
"""
from __future__ import annotations

import hashlib
from dataclasses import dataclass, field
from datetime import datetime, time, timedelta

from bots.tradegenome_sentinel.news import calendar, catalog

MIN = 60_000
STAGES = {"t60": (-60, 5), "t15": (-15, 3), "t5": (-5, 2), "after": (3, 7)}  # start offset (min), window (min)
DIGEST_IST = time(7, 0)
LABEL = {"xau": "GOLD", "xag": "SILVER", "natgas": "NATGAS", "cl": "CRUDE", "btc": "BTC", "eth": "ETH"}
DP = {"xau": 2, "xag": 2, "natgas": 3, "cl": 2, "btc": 1, "eth": 2}
FOOT = "Sentinel only warns. It never closes or changes a trade."


@dataclass
class Position:
    market: str
    key: str
    side: str
    qty: str
    entry: float
    stop: float | None

    def stop_distance(self, price: float | None) -> float | None:
        if self.stop is None or price is None:
            return None
        return (price - self.stop) if self.side == "long" else (self.stop - price)


@dataclass
class Message:
    title: str
    text: str
    url: str
    rows: list[dict] = field(default_factory=list)  # one sentinel_news_alerts row each (dedup keys)
    red: bool = False


def _p(market: str, v: float | None) -> str:
    return "—" if v is None else f"{v:.{DP.get(market, 2)}f}"


def _when(ms: int) -> str:
    return f"{catalog.ist(ms)} IST ({catalog.ny(ms)} New York)"


def _verdict(ev: dict) -> str:
    v = ev.get("verdict") or ""
    off = ", ".join(s.upper().replace("_WPSR", "") for s in ev.get("official") or {})
    return {"verified": f"verified FF + {off}", "ff_only": "Forex Factory only (no official date yet)",
            "official_only": f"official ({off}), not on Forex Factory yet", "manual": "entered by hand",
            "conflict": "⚠ SOURCES DISAGREE: " + "; ".join(f"{s} {catalog.ist(t)} IST" for s, t in
                                                          ([("FF", min(x['utc_ms'] for x in ev['ff'].values()))] if ev.get('ff') else [])
                                                          + [(s.upper(), o["utc_ms"]) for s, o in (ev.get("official") or {}).items()])
            }.get(v, v)


def _sev(type_key: str, stats: dict) -> str:
    from bots.tradegenome_sentinel.news import impact
    return impact.severity_line(type_key, stats, indent="   ")


def _stat_line(name: str, market: str, st: dict | None) -> str:
    from bots.tradegenome_sentinel.news import impact
    return f"Past {name} on CoinDCX " + impact.line(st or {}, market)


def _trade_line(p: Position, price: float | None) -> str:
    d = p.stop_distance(price)
    sl = f"SL {_p(p.market, p.stop)} ({_p(p.market, d)} away)" if p.stop is not None else "NO SL found on CoinDCX"
    return f"Your trade: {p.side.upper()} {p.qty} @ {_p(p.market, p.entry)} · now {_p(p.market, price)} · {sl}"


def _risk(type_key: str, market: str, side: str | None, stop: float | None, exc: dict | None, label: str) -> str | None:
    """The stop comparison (risk assessment only): how often past releases of this kind went past this stop."""
    if stop is None or stop <= 0 or exc is None:
        return None
    from bots.tradegenome_sentinel.news import impact
    rows = impact.excursions(type_key, market, exc)
    return "   " + impact.stop_line(impact.stop_risk(rows, stop), market, label, side)


def _setup(f) -> dict:
    return f if isinstance(f, dict) else {"title": str(f)}


def _setup_risk(type_key: str, market: str, f: dict, exc: dict | None, rule: dict | None) -> str | None:
    """A forming / ready setup: its own rule stop when the message gave it, else that rule's typical stop."""
    if f.get("stop_dist"):
        return _risk(type_key, market, f.get("side"), float(f["stop_dist"]), exc, "this setup's rule stop")
    r = ((rule or {}).get(market) or {}).get(f.get("engine") or "")
    if r:
        return _risk(type_key, market, f.get("side"), float(r["median"]), exc, f"{r['label']} (median of {r['n']} rule trades)")
    return None


def _row(key: str, ev: dict, market: str, stage: str, reason: str, now_ms: int, p: Position | None = None,
         price: float | None = None, extra: str = "") -> dict:
    dedup = f"{key}|v{ev['version']}|{market}|{stage}{extra}" + (f"|{p.key}" if p else "")
    return {"kind": "alert", "dedup_key": dedup, "event_key": key, "market": market, "stage": stage, "reason": reason,
            "position_key": p.key if p else "", "stop_distance_pts": p.stop_distance(price) if p else None,
            "sent_ms": now_ms, "telegram": "", "text_sha256": "", "scheduled_ms": ev.get("scheduled_ms"),
            "title": ev.get("name"), "local_time": catalog.ny(ev["scheduled_ms"], "%Y-%m-%dT%H:%M") if ev.get("scheduled_ms") else ""}


def _in(now_ms: int, at_ms: int, minutes: int) -> bool:
    return at_ms <= now_ms < at_ms + minutes * MIN


def decide(state: dict, now_ms: int, positions: dict[str, list[Position]], forming: dict, prices: dict,
           stats: dict, sent: set[str], tier2: frozenset = frozenset(), url: str = "", exc: dict | None = None,
           rule: dict | None = None) -> list[Message]:
    out: list[Message] = []
    forming = {m: _setup(f) for m, f in (forming or {}).items() if f}

    def trade(p: Position, type_key: str) -> list[str]:
        price = prices.get(p.market)
        lines = [_trade_line(p, price)]
        r = _risk(type_key, p.market, p.side, p.stop_distance(price), exc, "your SL")
        return lines + ([r] if r else [])

    def fresh(rows: list[dict]) -> list[dict]:
        return [r for r in rows if r["dedup_key"] not in sent]

    # ---- 07:00 IST digest: every tier-1 event of the next 24 h, always ----
    today = datetime.fromtimestamp(now_ms / 1000, catalog.IST).date()
    d_ms = int(datetime.combine(today, DIGEST_IST, catalog.IST).timestamp() * 1000)
    if _in(now_ms, d_ms, 10):
        evs = [(k, e) for k, e in calendar.upcoming(state, d_ms, 24 * 60 * MIN)
               if any(catalog.tier(e["type"], m, tier2) for m in catalog.MARKETS)]
        rows = [_row(k, e, "all", "digest", "always", now_ms, extra=f"|{today}") for k, e in evs]
        lines = [f"• {catalog.ist(e['scheduled_ms'])} IST · {e['name']} · "
                 f"{', '.join(LABEL[m] for m in catalog.MARKETS if catalog.tier(e['type'], m, tier2))}"
                 + ("" if e.get("verdict") == "verified" else f" · {_verdict(e)}")
                 + "\n" + _sev(e["type"], stats) for _, e in evs]
        if fresh(rows) or (not evs and f"digest|{today}" not in sent):
            text = "\n".join(lines) if lines else "No tier-1 news in the next 24 hours."
            out.append(Message(f"📅 NEWS TODAY · {today:%a %d %b}", text, url,
                               fresh(rows) or [{"kind": "marker", "dedup_key": f"digest|{today}"}]))

    for key, ev in calendar.upcoming(state, now_ms, 61 * MIN, before_ms=11 * MIN):
        t = ev["scheduled_ms"]
        markets = [m for m in catalog.MARKETS if catalog.tier(ev["type"], m, tier2)]
        if not markets:
            continue
        held = [p for m in markets for p in positions.get(m, [])]
        name = ev["name"]
        from bots.tradegenome_sentinel.news import impact
        head = f"{name} · {_when(t)} · {_verdict(ev)}\n{impact.severity_line(ev['type'], stats)}"
        # T-60: always
        if _in(now_ms, t + STAGES["t60"][0] * MIN, STAGES["t60"][1]):
            rows = [_row(key, ev, m, "t60", "always", now_ms) for m in markets]
            rows += [_row(key, ev, p.market, "t60", "position", now_ms, p, prices.get(p.market)) for p in held]
            if fresh(rows):
                body = [head] + [x for p in held for x in trade(p, ev["type"])]
                body += [_stat_line(name, m, stats.get((ev["type"], m))) for m in markets]
                icon = "🟠" if held else "⚠️"
                out.append(Message(f"{icon} NEWS IN 60 MIN · {', '.join(LABEL[m] for m in markets)}",
                                   "\n".join(body + [FOOT]), url, fresh(rows)))
        # T-15: position (red) or a setup forming
        if _in(now_ms, t + STAGES["t15"][0] * MIN, STAGES["t15"][1]):
            form = [m for m in markets if forming.get(m)]
            rows = [_row(key, ev, p.market, "t15", "position", now_ms, p, prices.get(p.market)) for p in held]
            rows += [_row(key, ev, m, "t15", "setup", now_ms) for m in form]
            if fresh(rows):
                body = [head] + [x for p in held for x in trade(p, ev["type"])]
                for m in form:
                    body.append(f"{LABEL[m]} setup: {forming[m]['title']}")
                    r = _setup_risk(ev["type"], m, forming[m], exc, rule)
                    if r:
                        body.append(r)
                body += [_stat_line(name, p.market, stats.get((ev["type"], p.market))) for p in held]
                icon = "🔴" if held else "🟠"
                out.append(Message(f"{icon} NEWS IN 15 MIN · {', '.join(sorted({LABEL[m] for m in [p.market for p in held] + form}))}",
                                   "\n".join(body + [FOOT]), url, fresh(rows), red=bool(held)))
        # T-5: position only, last warning
        if held and _in(now_ms, t + STAGES["t5"][0] * MIN, STAGES["t5"][1]):
            rows = [_row(key, ev, p.market, "t5", "position", now_ms, p, prices.get(p.market)) for p in held]
            if fresh(rows):
                body = [head] + [x for p in held for x in trade(p, ev["type"])] + [FOOT]
                out.append(Message(f"🔴🔴 NEWS IN 5 MIN · LAST WARNING · {', '.join(sorted({LABEL[p.market] for p in held}))}",
                                   "\n".join(body), url, fresh(rows), red=True))
        # T+3: what happened, position only
        if held and _in(now_ms, t + STAGES["after"][0] * MIN, STAGES["after"][1]):
            rows = [_row(key, ev, p.market, "after", "position", now_ms, p, prices.get(p.market)) for p in held]
            if fresh(rows):
                body = [f"{name} came out at {_when(t)}"] + [_trade_line(p, prices.get(p.market)) for p in held] + [FOOT]
                out.append(Message(f"⚪ NEWS OUT · {', '.join(sorted({LABEL[p.market] for p in held}))}",
                                   "\n".join(body), url, fresh(rows)))

    # ---- TIME CHANGED / CONFLICT: once per version, for tier-1 events in the next 7 days that were already warned ----
    warned: dict[str, set[str]] = {}
    for r in sent:
        parts = r.split("|")
        if len(parts) > 2 and parts[1].startswith("v"):
            warned.setdefault(parts[0], set()).add(parts[1])
    for key, ev in calendar.upcoming(state, now_ms, 7 * 24 * 60 * MIN):
        if not any(catalog.tier(ev["type"], m, tier2) for m in catalog.MARKETS):
            continue
        if key in warned and ev["changes"] and f"v{ev['version']}" not in warned[key]:
            ch = ev["changes"][-1]
            rows = [_row(key, ev, "all", "changed", "always", now_ms)]
            if fresh(rows):
                out.append(Message(f"🕒 TIME CHANGED · {ev['name']}",
                                   f"Was {_when(ch['from_ms'])}\nNow {_when(ch['to_ms'])}\n{_verdict(ev)}", url, fresh(rows)))
        if ev.get("verdict") == "conflict":
            d = ev.get("verdict_detail") or []
            rows = [_row(key, ev, "all", "conflict", "always", now_ms, extra=f"|{hashlib.sha256(str(d).encode()).hexdigest()[:10]}")]
            if fresh(rows):
                out.append(Message(f"⚠ CALENDAR CONFLICT · {ev['name']}",
                                   f"{_verdict(ev)}\nSentinel warns at the earlier time: {_when(ev['scheduled_ms'])}", url, fresh(rows)))

    # ---- the daily reopen (62 §5): only with a position open across it ----
    out += _reopen(now_ms, positions, prices, sent, url)
    return out


def reopen_points(now_ms: int) -> list[tuple[int, str, int]]:
    """(warn at ms, stage, reopen ms) around now. New York: Mon-Thu 16:45 and 17:50 for the 18:00 reopen;
    Friday 16:45 for the weekend; Sunday 17:45 for the weekly reopen."""
    d = datetime.fromtimestamp(now_ms / 1000, catalog.NY).date()
    out = []
    for day in (d - timedelta(days=1), d):
        wd = day.weekday()
        at = lambda hh, mm, dd=day: int(datetime.combine(dd, time(hh, mm), catalog.NY).timestamp() * 1000)  # noqa: E731
        if wd <= 3:
            out += [(at(16, 45), "reopen_quiet", at(18, 0)), (at(17, 50), "reopen", at(18, 0))]
        elif wd == 4:
            sunday = day + timedelta(days=2)
            out.append((at(16, 45), "reopen_weekend", at(18, 0, sunday)))
        elif wd == 6:
            out.append((at(17, 45), "reopen_weekly", at(18, 0)))
    return out


def _reopen(now_ms: int, positions: dict, prices: dict, sent: set, url: str) -> list[Message]:
    out = []
    held = [p for ps in positions.values() for p in ps]
    if not held:
        return out
    for warn_ms, stage, reopen_ms in reopen_points(now_ms):
        if not _in(now_ms, warn_ms, 3):
            continue
        key = catalog.event_key(catalog.REOPEN, reopen_ms)
        ev = {"version": 1, "name": catalog.REOPEN.name, "scheduled_ms": reopen_ms}
        rows = [_row(key, ev, p.market, stage, "position", now_ms, p, prices.get(p.market)) for p in held]
        rows = [r for r in rows if r["dedup_key"] not in sent]
        if not rows:
            continue
        what = {"reopen_quiet": "The quiet hour starts at 17:00 New York (thin trading until the 18:00 reopen).",
                "reopen": "The market reopens at 18:00 New York: the first minute can jump.",
                "reopen_weekend": "Weekend: Saturday is flat on CoinDCX and the weekly reopen is Sunday 18:00 New York, "
                                  "the strongest minute of the week (19 of 32 gold reopen shocks).",
                "reopen_weekly": "The weekly reopen is at 18:00 New York: the strongest minute of the week."}[stage]
        body = [what, f"Reopen: {_when(reopen_ms)}"] + [_trade_line(p, prices.get(p.market)) for p in held] + [FOOT]
        out.append(Message(f"{'🔴' if stage in ('reopen', 'reopen_weekly') else '🟠'} REOPEN RISK · "
                           f"{', '.join(sorted({LABEL[p.market] for p in held}))}", "\n".join(body), url, rows,
                           red=stage in ("reopen", "reopen_weekly")))
    return out


def positions_from_lots(views: dict, pairs: dict[str, str]) -> dict[str, list[Position]]:
    """market → open lots, with the SL from the lot's stop order, the page's typed level, or the position's own SL."""
    from bots.tradegenome_sentinel.account import wallets
    out: dict[str, list[Position]] = {}
    for market, pair in pairs.items():
        for v in (views.get(b) or {} for b in wallets.books(pair)):  # every wallet's position (65_TWO_WALLETS.md)
            pos_sl = (v.get("position_tpsl") or [None, None])[0]
            for lot in v.get("lots") or []:
                stop = (lot.get("sl") or {}).get("level") or (lot.get("manual") or {}).get("stop") or pos_sl
                try:
                    stop_f = float(stop) if stop not in (None, "") else None
                except (TypeError, ValueError):
                    stop_f = None
                out.setdefault(market, []).append(Position(market, str(lot.get("key")), str(lot.get("side")), str(lot.get("qty")),
                                                           float(lot.get("entry")), stop_f))
    return out
