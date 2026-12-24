"""Levels for the charts (TODO LV-6, owner 24 Dec 2026 "Yes, add them"): the Mark Library levels a chart did not draw yet,
stored once a trading day by sentinel@chart-lines beside the trend lines, as storage/bot-sentinel/chart-lines/<market>-levels.json.
A chart only reads that file (speed rule, doc 110 §7). The numbers are the library's own answers (strategies/levels.value,
marks.value), so the chart shows the levels a rule trades. Previous day and session ranges stay where the charts draw them.

A row is one trading day: from_ms, to_ms, week = the previous week's [high, low], and the opens of the day, the week and the
month as [price, known from ms]; None where the data does not reach. rounds = the market's round-number steps.
"""
from __future__ import annotations

import json
import os
from contextlib import nullcontext

from bots.tradegenome_sentinel import marks, markets
from bots.tradegenome_sentinel.marks import clock, indicators, lines_job

VERSION = "chart-levels-1"
MIN, DAY_MS = 60_000, 86_400_000
PACK = {"nse": "nse", "coindcx": "crypto"}  # venue -> its builder pack, whose time zone its rules read levels in
RETRY_MS = 5 * MIN  # a day whose first minute is not there yet (a holiday) is looked at again, not every round


class Minutes:
    """The stored minutes as the library reads them (f.get(ms)), one UTC day at a time and only a few days in memory."""

    def __init__(self, load, market: str, until: int, keep: int = 3):
        self.load, self.market, self.until, self.keep, self.days = load, market, until, keep, {}

    def get(self, t: int):
        d = t // DAY_MS
        if d not in self.days:
            while len(self.days) >= self.keep:
                self.days.pop(next(iter(self.days)))
            self.days[d] = self.load(self.market, d * DAY_MS, min((d + 1) * DAY_MS, self.until)) if d * DAY_MS < self.until else {}
        return self.days[d].get(t)


def zone(market: str) -> str:
    packs = json.loads((lines_job.REPO / "config" / "market_packs.json").read_text(encoding="utf-8"))["packs"]
    return next(p["tz"] for p in packs if p["id"] == PACK[markets.get(market).venue])


def path_of(market: str):
    return lines_job.OUT / f"{market}-levels.json"


def day_row(f: Minutes, market: str, tz: str, a: int, b: int, last: dict | None) -> dict:
    """One trading day's levels. Read as at its end, so its week and month are its own (a Monday that opens on Sunday evening
    is the new week); each is known earlier: the previous week from the start, an open once its first minute has closed.
    The database's minutes are Decimals; a stored row holds plain numbers."""
    from bots.tradegenome_sentinel.strategies import levels
    end = b - 1
    row = {"from_ms": a, "to_ms": b, "week": None}
    for p in ("day", "week", "month"):
        v = marks.value(f"open:{p}", f, market, tz, end)
        row[f"open_{p}"] = [float(v["high"]), v["from_ms"]] if v else None
    if last and last["open_week"] and last["open_week"] == row["open_week"] and last["week"]:
        row["week"] = last["week"]  # the same week: not read again
    elif v := levels.value("lvl:prev_week", f, market, tz, end):
        row["week"] = [float(v["high"]), float(v["low"])]
    return row


def read(market: str) -> dict:
    return lines_job.file_of(path_of(market)) or {"error": "no levels stored for this market yet"}


def run_due(now_ms: int, done: dict, minutes_of=None, log=print) -> int:
    """The next market whose trading day has begun, one a call, so a first fill (keep_days back) never holds up the trend
    lines. A market that fails is said and tried again in RETRY_MS; the others and the trend lines go on."""
    keep = indicators.settings("trendline")["chart"]["keep_days"]
    for market in markets.keys():
        days = [d for d in clock._days(clock.day_window(market), zone(market), now_ms - lines_job.SETTLE_MS - MIN, keep) if d[0] >= now_ms - keep * DAY_MS]
        if not days or done.get((market, "levels")) == days[0][0] or now_ms < done.get((market, "levels", "again"), 0):
            continue
        done[(market, "levels", "again")] = now_ms + RETRY_MS
        try:
            if refresh(market, days, now_ms, minutes_of, log):
                done[(market, "levels")] = days[0][0]
        except Exception as e:  # noqa: BLE001 - a missing minute or a database restart
            log(f"{market} levels failed: {type(e).__name__}: {e}")
        return 1
    return 0


def refresh(market: str, days: list, now_ms: int, minutes_of, log) -> bool:
    """Work out the days the file does not hold yet and write it; True once the newest day's open is known."""
    try:
        body = json.loads(path_of(market).read_text(encoding="utf-8"))
        old = {r["from_ms"]: r for r in body["days"]} if body["version"] == VERSION else {}
    except (OSError, ValueError, KeyError):
        old = {}
    rows, tz = [], zone(market)
    with nullcontext(minutes_of) if minutes_of else lines_job.stored_minutes() as load:
        f = Minutes(load, market, now_ms - now_ms % MIN)
        for a, b in reversed(days):
            rows.append(old.get(a) or day_row(f, market, tz, a, b, rows[-1] if rows else None))
    suggest = marks.entry("round")["param"]["suggest"]
    lines_job.write(path_of(market), {"version": VERSION, "market": market, "rounds": suggest.get(market, suggest["default"]),
                                      "days": [r for r in rows if r["open_day"]]})
    if len(old) < 2:
        log(f"{market} levels: {len(rows)} days, memory {lines_job.memory_mb()[0]} MB")
    return bool(rows[-1]["open_day"])
