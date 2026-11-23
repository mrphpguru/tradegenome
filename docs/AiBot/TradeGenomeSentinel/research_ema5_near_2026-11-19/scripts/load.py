"""Data and settings for the EMA5 near-miss study (README.md). Read-only: the database's archived 1M candles (never a
sealed period), the live record in the live tree's state files, and the live EMA5 engine's own functions (imported,
never changed). Run from the live tree's venv: it needs the database (bots/.venv/bin/python)."""
from __future__ import annotations

import json
import sys
from datetime import UTC, datetime, timedelta
from decimal import Decimal
from pathlib import Path

HERE = Path(__file__).resolve().parent
STUDY = HERE.parent
LIVE_TREE = Path.home() / "sentinel" / "tradegenome"  # the running Sentinel: its engine (read only), database settings, state files
sys.path.insert(0, str(LIVE_TREE))

from bots.tradegenome_sentinel.alerts import ema5, store  # noqa: E402
from bots.tradegenome_sentinel.instrument import profile as ip  # noqa: E402

SLUG = {"xau": "gold", "xag": "silver", "natgas": "natgas", "cl": "crude", "btc": "btc", "eth": "eth"}
NAME = {"xau": "Gold", "xag": "Silver", "natgas": "Natural gas", "cl": "Crude oil", "btc": "Bitcoin", "eth": "Ether"}
# gold's ATR(5M) over the market's (instrument/profile.py notes): a market's values = gold's x scale, on its tick
SCALE = {"xau": Decimal(1), "xag": 1 / Decimal("32.4"), "cl": 1 / Decimal("20.2"), "natgas": 1 / Decimal(985),
         "btc": Decimal("27.88"), "eth": Decimal("1.10")}
SCALED = ("min_gap", "near_min", "cancel", "confirm", "stop_buffer", "stop", "target")


def gold_live_settings() -> dict:
    """Gold's EMA5 settings as running now (alerts/xau/alerts.json): rule 0.6 · gap 1 · near misses from 0.5."""
    saved = json.loads((LIVE_TREE / "storage/bot-sentinel/alerts/xau/alerts.json").read_text())["settings"]["ema5"]
    return ema5.settings_of(saved, "xau")


def settings(market: str) -> dict:
    """Gold: as live. Silver: the engine's own silver values (doc 78, as live). Others (EMA5 not live there): rule 0.6
    with gold's values x the market's scale on its tick, one tick minimum — the way doc 78 made silver's."""
    if market == "xau":
        return gold_live_settings()
    if market == "xag":
        return ema5.settings_of(None, "xag")
    g, tick = gold_live_settings(), ip.get(market).units.tick
    out = dict(g)
    for k in SCALED:
        v = (Decimal(g[k]) * SCALE[market] / tick).to_integral_value() * tick
        out[k] = format(max(v, tick) if Decimal(g[k]) else Decimal(0), "f")
    return out


def fee(market: str) -> Decimal:
    return ip.get(market).fee_rate


def lots(market: str) -> Decimal:
    """Size for the $ column: gold's 0.40 lots in the same money on a normal candle (0.40 / scale)."""
    return Decimal("0.40") / SCALE[market]


def ms(d: datetime) -> int:
    return int(d.timestamp() * 1000)


def windows(market: str, db_end_ms: int) -> list[tuple[str, int, int]]:
    """(name, from ms, to ms) the study may read. Gold: every period (all were already used for EMA5) and the forward
    record. Others: development, then the forward record; the sealed period between them is never read."""
    p = ip.get(market)
    fwd = ms(p.forward_from)
    out = []
    for name, (a, b) in p.periods.items():
        if name in ("warm-up", "sealed"):
            continue
        out.append((name, ms(a), min(ms(b) if b else fwd, fwd)))
    out.append(("forward", fwd, db_end_ms))
    return out


def minutes(market: str, frm: int, to: int, warm_ms: int = 2 * 86_400_000) -> dict[int, tuple[Decimal, ...]]:
    """open ms → (o, h, l, c) from the archive, `warm_ms` before `frm` (the EMA settles) to `to`. The warm-up never
    reaches back into a period the study may not read: on a market with a sealed period it starts at the window itself
    (EMA 5 on 3M settles within the first hour)."""
    if "sealed" in ip.get(market).periods:
        warm_ms = 0
    from bots.tradegenome_sentinel.store.db import connect
    conn = connect()
    from bots.tradegenome_sentinel.store import instrument_bars  # the one store since 22 Nov (sentinel_raw_candles dropped)
    rows = instrument_bars.minutes(conn, store.MARKETS[market].pair, frm - warm_ms, to)
    out = {int(t): (Decimal(str(o)), Decimal(str(h)), Decimal(str(lo)), Decimal(str(x))) for t, o, h, lo, x in rows}
    conn.close()
    return out


def db_end_ms(market: str) -> int:
    from bots.tradegenome_sentinel.store.db import connect
    conn = connect()
    from bots.tradegenome_sentinel.store import instrument_bars
    c = conn.cursor()
    c.execute("SELECT TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', MAX(ts_utc)) * 1000 FROM instrument_bars "
              "WHERE instrument_id=%s AND granularity='m1'", (instrument_bars.instrument_id(conn, store.MARKETS[market].pair),))
    v = int(c.fetchone()[0]) + 60_000
    conn.close()
    return v


def live_record(market: str) -> dict:
    """The live loop's own record (alerts/<market>/state.json `ema5`): `near` = every near miss followed to its stop /
    target (messages only), `trades` = the real EMA5 paper trades; and the near-miss messages' chart links."""
    base = LIVE_TREE / "storage/bot-sentinel/alerts" / market
    try:
        st = json.loads((base / "state.json").read_text())["ema5"]
    except (OSError, KeyError, ValueError):
        return {"near": [], "trades": [], "links": {}}
    links = {}
    try:
        for line in (base / "fired.jsonl").read_text().splitlines():
            r = json.loads(line)
            if r.get("kind") == "ema5_near" and r.get("event") == "near_ready" and r.get("url"):
                links[int(r["at_ms"])] = r["url"]  # at_ms = the confirm candle's close
    except OSError:
        pass
    return {"near": st.get("near") or [], "trades": st.get("trades") or [], "links": links}


def ist(ms_: int) -> str:
    return (datetime.fromtimestamp(ms_ / 1000, UTC) + timedelta(hours=5, minutes=30)).strftime("%d %b %H:%M")
