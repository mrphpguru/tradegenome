"""The day's price of the markets whose minutes Laravel stores (NIFTY and the four MCX front-month futures), for Markets, Strategies
and Today (mockup 136). Read by the home server's background refresh, never by a page request.

Two traps, both seen on 28 Dec 2026: the previous close comes from the SAME contract (across a roll the old month's close is another
price), and minutes outside the exchange's hours are no trades (NIFTY jumped 400 points at 15:31)."""
from __future__ import annotations

from datetime import datetime, timedelta, timezone

from bots.tradegenome_sentinel import session_catalog

IST = timezone(timedelta(hours=5, minutes=30))
ROWS = 2000  # two full MCX days
POINTS = 100


def day_of(rows: list[tuple[int, object]], x: str) -> dict | None:
    """rows: (open ms, close) of one instrument, oldest first → its last trading day: price, change since the day before, small line."""
    m = session_catalog.market(x)
    days: dict = {}
    for ms, close in rows:
        t = datetime.fromtimestamp(ms / 1000, IST)
        if m["open"] <= f"{t:%H:%M}" < (session_catalog.mcx_close(t) if x == "mcx" else m["close"]):
            days.setdefault(t.date(), []).append((ms, float(close)))
    if not days:
        return None
    *before, day = sorted(days)
    pts, prev = days[day], days[before[-1]][-1][1] if before else None
    step = max(1, len(pts) // POINTS)
    dp = min(2, max(len(f"{v:.4f}".rstrip("0").partition(".")[2]) for _, v in pts))
    return {"price": pts[-1][1], "at_ms": pts[-1][0] + 60_000, "prev": prev, "change_pct": round((pts[-1][1] / prev - 1) * 100, 2) if prev else None,
            "dp": dp, "spark": [v for _, v in pts[::step]] + ([pts[-1][1]] if (len(pts) - 1) % step else [])}


def _closes(conn, iid: int) -> list[tuple[int, object]]:
    with conn.cursor() as c:
        c.execute("SELECT TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', ts_utc) * 1000, close FROM instrument_bars WHERE instrument_id=%s AND granularity='m1' "
                  "ORDER BY ts_utc DESC LIMIT %s", (iid, ROWS))
        return [(int(t), v) for t, v in reversed(c.fetchall())]


def read(conn, now_ms: int, index: dict[str, str]) -> dict[str, dict]:
    """{market: day_of(...) + "sub"}. index: the NSE index markets, key → canonical key."""
    from bots.tradegenome_sentinel.options import catalog, series
    from bots.tradegenome_sentinel.store import instrument_bars
    want = [(k, "nse", instrument_bars.instrument_id(conn, pair), "Index") for k, pair in index.items()]
    for u in catalog.underlyings()["underlyings"]:
        if u.get("future_prefix") and u.get("market") and (front := series.front_at(conn, u, now_ms)):
            want.append((u["market"], "mcx", front[0], f"{front[1]:%B} future"))
    out = {}
    for key, x, iid, sub in want:
        d = day_of(_closes(conn, iid), x)
        if d:
            out[key] = d | {"sub": sub}
    return out
