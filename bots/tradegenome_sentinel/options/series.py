"""THE front-month future series of an underlying whose chart is its future (SC-1 R19 library first; MCX builder, owner
22 Dec 2026: "builder means any instrument will work", "we will collect main only").

MCX has no index: a rule's chart is the main contract's front-month future, read from Laravel's per-contract 1-minute
bars (`instrument_bars`, the canonical series: SmartAPI first, Fyers a labelled fallback, doc 18) and joined by one
written roll rule from config/option_underlyings.json: on IST day D the chart is the contract with the nearest expiry
whose expiry minus `roll_days_before_expiry` is still after D. Prices are never adjusted across a roll (an option leg is
priced on the real future, so the chart shows the real one too). Contracts are Laravel's `instruments` rows found by
canonical key (`future_prefix` + YYYYMMDD), never by database id.

Read-only. A mini contract (GOLDM, CRUDEOILM …) is priced from the main contract (owner 22 Dec 2026), so there is one
series per underlying.
"""
from __future__ import annotations

from datetime import date, datetime, time, timedelta, timezone
from decimal import Decimal

IST = timezone(timedelta(hours=5, minutes=30))


def contracts(conn, prefix: str) -> list[tuple[int, date]]:
    """(instrument id, expiry) of every stored contract under the prefix, nearest expiry first."""
    with conn.cursor() as c:
        c.execute("SELECT id, canonical_key FROM instruments WHERE canonical_key LIKE %s", (prefix + "%",))
        rows = c.fetchall()
    out = []
    for iid, key in rows:
        tail = str(key)[len(prefix):]
        if len(tail) == 8 and tail.isdigit():
            out.append((int(iid), date(int(tail[:4]), int(tail[4:6]), int(tail[6:]))))
    return sorted(out, key=lambda x: x[1])


def _day_ms(d: date) -> int:
    return int(datetime.combine(d, time(0), IST).timestamp() * 1000)


def windows(cons: list[tuple[int, date]], roll_days: int) -> list[tuple[int, int, int, date]]:
    """(instrument id, from_ms, to_ms, expiry): when each contract is the chart. A contract stops being the front at
    00:00 IST of (its expiry − roll_days); the next one starts there."""
    out, start = [], 0
    for iid, exp in cons:
        end = _day_ms(exp - timedelta(days=roll_days))
        if end > start:
            out.append((iid, start, end, exp))
            start = end
    return out


def front_minutes(conn, und: dict, lo: int, hi: int, volumes: dict | None = None) -> dict:
    """{open_ms: (open, high, low, close)} of the front-month future in [lo, hi), as bench.load_minutes gives a market;
    `volumes`, when given, also gets {open_ms: volume or None} of the same minutes (marks/volume.py)."""
    from bots.tradegenome_sentinel.store import instrument_bars
    out: dict[int, tuple] = {}
    for iid, a, b, _ in windows(contracts(conn, und["future_prefix"]), int(und.get("roll_days_before_expiry") or 0)):
        s, e = max(a, lo), min(b, hi)
        if s >= e:
            continue
        with conn.cursor() as c:
            c.execute("SELECT TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', ts_utc) * 1000, open, high, low, close, volume FROM instrument_bars "
                      "WHERE instrument_id=%s AND granularity='m1' AND ts_utc >= %s AND ts_utc < %s ORDER BY ts_utc",
                      (iid, instrument_bars._dt(s), instrument_bars._dt(e)))
            for t, o, h, lw, cl, v in c.fetchall():
                out[int(t)] = tuple(Decimal(str(x)) for x in (o, h, lw, cl))
                if volumes is not None:
                    volumes[int(t)] = v
    return out


def rolls(conn, und: dict, lo: int, hi: int) -> list[tuple[int, float]]:
    """[(roll ms, new contract − old contract)] in (lo, hi]: the two closes at the last minute both traded before the chart moved on.
    A roll whose contracts share no minute in the week before has no known gap and is left out."""
    from bots.tradegenome_sentinel.store import instrument_bars
    ws, out = windows(contracts(conn, und["future_prefix"]), int(und.get("roll_days_before_expiry") or 0)), []
    for (a, _, end, _), (b, *_) in zip(ws, ws[1:]):
        if not lo < end <= hi:
            continue
        with conn.cursor() as c:
            c.execute("SELECT x.close, y.close FROM instrument_bars x JOIN instrument_bars y ON y.instrument_id=%s AND y.granularity='m1' AND y.ts_utc=x.ts_utc "
                      "WHERE x.instrument_id=%s AND x.granularity='m1' AND x.ts_utc >= %s AND x.ts_utc < %s ORDER BY x.ts_utc DESC LIMIT 1",
                      (b, a, instrument_bars._dt(end - 7 * 86_400_000), instrument_bars._dt(end)))
            row = c.fetchone()
        if row:
            out.append((end, float(row[1]) - float(row[0])))
    return out


def day_closes(conn, iid: int, day: date) -> tuple[list[int], list[float]]:
    """(when each 1-minute bar of the contract finished, its close) on one IST day."""
    from bots.tradegenome_sentinel.store import instrument_bars
    lo = _day_ms(day)
    with conn.cursor() as c:
        c.execute("SELECT TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', ts_utc) * 1000, close FROM instrument_bars "
                  "WHERE instrument_id=%s AND granularity='m1' AND ts_utc >= %s AND ts_utc < %s ORDER BY ts_utc", (iid, instrument_bars._dt(lo), instrument_bars._dt(lo + 86_400_000)))
        rows = c.fetchall()
    return [int(t) + 60_000 for t, _ in rows], [float(v) for _, v in rows]


def front_at(conn, und: dict, ms: int) -> tuple[int, date] | None:
    """(instrument id, expiry) of the chart's contract at ms (the Story names it)."""
    for iid, a, b, exp in windows(contracts(conn, und["future_prefix"]), int(und.get("roll_days_before_expiry") or 0)):
        if a <= ms < b:
            return iid, exp
    return None


def settles_on(cons: list[tuple[int, date]], expiry: date) -> tuple[int, date] | None:
    """The future an option of `expiry` settles on: the first contract expiring on or after it (MCX options on futures
    expire a few days before their own future, owner 25 Dec 2026: the January natural gas options were read against
    the December future, 28 points away)."""
    return next((c for c in cons if c[1] >= expiry), None)


def front_on(cons: list[tuple[int, date]], day: date) -> tuple[int, date] | None:
    """The contract a chain capture's future_ref is on that IST day: the nearest one not yet expired (Laravel
    AbstractChainCaptureProvider::frontFuture, expiry_date >= today)."""
    return next((c for c in cons if c[1] >= day), None)


def price_at(conn, iid: int, ms: int, stale_ms: int = 10 * 60_000) -> float | None:
    """The close of the contract's last 1-minute bar FINISHED by ms (a bar opened at ts closes at ts + 1 minute, so a
    test never reads a price from after its moment), at most stale_ms old (instrument_bars, the canonical series)."""
    from bots.tradegenome_sentinel.store import instrument_bars
    with conn.cursor() as c:
        c.execute("SELECT close FROM instrument_bars WHERE instrument_id=%s AND granularity='m1' AND ts_utc <= %s AND ts_utc >= %s "
                  "ORDER BY ts_utc DESC LIMIT 1", (iid, instrument_bars._dt(ms - 60_000), instrument_bars._dt(ms - stale_ms)))
        row = c.fetchone()
    return float(row[0]) if row and row[0] is not None else None
