"""Market data for a non-gold instrument profile (31_MULTI_INSTRUMENT_ARCHITECTURE.md §6): download and gate.

    python -m bots.tradegenome_sentinel.data.market_data download <profile>   1M history -> the profile's cache
    python -m bots.tradegenome_sentinel.data.market_data gate <profile>       quality report of that cache

Download: the public CoinDCX candles endpoint (no credentials, read-only), paged with data/native.fetch, for the
profile's pair, from its history start to the last closed minute. The cache has gold's cache format (pair,
resolution, from, to, downloaded_at, rows) so data/loader.load_cache and everything downstream read it unchanged;
the request log is kept beside it. Gold's data is never touched (its profile is refused here).

Gate: the loader's row checks (malformed, misaligned, unfinished, duplicate, conflicting, inconsistent OHLC, volume)
plus what a single-source market can show: coverage of the open-market minutes of the session calendar (lq-0.5), the
missing runs, rows inside closed windows (kept in the cache, never a session bar), prices off the tick grid and the
largest one-minute moves in ticks. It reports; it sets no pass threshold (an owner decision), and lists what it found.
"""
from __future__ import annotations

import json
import sys
import urllib.error
import urllib.parse
import urllib.request
from collections import Counter
from datetime import datetime, timedelta, timezone
from decimal import Decimal
from pathlib import Path

from bots.tradegenome_sentinel import definition
from bots.tradegenome_sentinel.data import native
from bots.tradegenome_sentinel.data.bars import Timeframe
from bots.tradegenome_sentinel.data.loader import load_cache
from bots.tradegenome_sentinel.data.sessions import closed
from bots.tradegenome_sentinel.instrument import profile as ip

UTC = timezone.utc
MINUTE = timedelta(minutes=1)
VERSION = "market-data-0.1"


def root() -> Path:
    return native.REPO_ROOT


def http_get_for(pair: str):
    """data/native.http_get for another pair (same endpoint, parameters and error handling)."""
    def get(resolution: str, start: datetime, end: datetime) -> native.Response:
        query = urllib.parse.urlencode({"pair": pair, "from": int(start.timestamp()), "to": int(end.timestamp()),
                                        "resolution": resolution, "pcode": "f"})
        req = urllib.request.Request(f"{native.URL}?{query}", headers={"Accept": "application/json", "User-Agent": native.USER_AGENT})
        try:
            with urllib.request.urlopen(req, timeout=native.TIMEOUT_SECONDS) as r:
                return native.Response(r.status, json.loads(r.read().decode("utf-8")))
        except urllib.error.HTTPError as e:
            return native.Response(e.code, None, f"HTTP {e.code} {e.reason}")
        except (urllib.error.URLError, TimeoutError, json.JSONDecodeError) as e:
            return native.Response(None, None, str(e))
    return get


def market(key: str) -> ip.Profile:
    p = ip.get(key)
    if p.key == ip.DEFAULT:
        raise SystemExit("gold's data has its own gated pipeline (data/gate.py); this tool is for other markets")
    return p


def download(p: ip.Profile, now: datetime | None = None, get=None) -> Path:
    now = (now or datetime.now(UTC)).replace(second=0, microsecond=0)
    start, end = p.history_start.replace(hour=0, minute=0), now  # the whole first day; rows before the start are kept, not read
    rows, log = native.fetch("1", 1, start, end, get=get or http_get_for(p.feed_pair))
    path = root() / p.storage.cache_1m
    path.parent.mkdir(parents=True, exist_ok=True)
    rows = sorted({r["time"]: r for r in rows}.values(), key=lambda r: r["time"])
    path.write_text(json.dumps({"pair": p.feed_pair, "resolution": "1", "from": start.isoformat(), "to": end.isoformat(),
                                "downloaded_at": datetime.now(UTC).isoformat(),
                                "provenance": {"source": native.URL, "pcode": "f", "user_agent": native.USER_AGENT,
                                               "credentials": "none (public endpoint)", "tool": VERSION, "profile": p.key},
                                "rows": rows}), encoding="utf-8")
    (path.parent / (path.stem + "_requests.json")).write_text(json.dumps(log, indent=1), encoding="utf-8")
    return path


def gate(p: ip.Profile, path: Path | None = None, now: datetime | None = None) -> dict:
    path = path or root() / p.storage.cache_1m
    s = load_cache(path, Timeframe.M1)
    start = p.history_start
    end = (s.last + MINUTE) if s.last else start
    tick = p.units.tick
    with definition.active(definition.LQ05):
        open_minutes, missing, closed_rows = [], [], Counter()
        t = start
        while t < end:
            kind = closed(t)
            if kind is None:
                open_minutes.append(t)
                if t not in s.bars:
                    missing.append(t)
            elif t in s.bars:
                closed_rows[kind] += 1
            t += MINUTE
    runs = []
    for t in missing:
        if runs and t - runs[-1][1] == MINUTE:
            runs[-1][1] = t
        else:
            runs.append([t, t])
    runs = [{"from": a.isoformat(), "to": (b + MINUTE).isoformat(), "minutes": int((b - a) / MINUTE) + 1} for a, b in runs]
    bars = [b for at, b in s.bars.items() if at >= start]
    off_grid = [b.opened_at.isoformat() for b in bars if any(v % tick for v in (b.open, b.high, b.low, b.close))]
    moves = sorted(((abs(b.close - a.close) / tick, b.opened_at.isoformat()) for a, b in zip(bars, bars[1:])
                    if b.opened_at - a.opened_at == MINUTE), reverse=True)[:10]
    ranges = [(b.high - b.low) / tick for b in bars]
    issues = Counter(i.kind for i in s.issues)
    report = {
        "version": VERSION, "profile": p.to_json(), "cache": path.relative_to(root()).as_posix(), "built_at": (now or datetime.now(UTC)).isoformat(),
        "rows": s.rows, "valid_bars": len(s.bars), "first": s.first.isoformat() if s.first else None,
        "last": s.last.isoformat() if s.last else None, "loader_issues": dict(issues),
        "calendar": "lq-0.5 session calendar (data/sessions)", "window": [start.isoformat(), end.isoformat()],
        "open_market_minutes": len(open_minutes), "missing_open_minutes": len(missing),
        "coverage_pct": round(100 * (1 - len(missing) / len(open_minutes)), 4) if open_minutes else None,
        "missing_runs": len(runs), "longest_missing_runs": sorted(runs, key=lambda r: -r["minutes"])[:10],
        "rows_in_closed_windows": dict(closed_rows),
        "off_tick_grid": {"count": len(off_grid), "first": off_grid[:5]},
        "largest_1m_close_moves_ticks": [[str(m), at] for m, at in moves],
        "median_1m_range_ticks": str(sorted(ranges)[len(ranges) // 2]) if ranges else None,
        "zero_range_share": round(sum(r == 0 for r in ranges) / len(ranges), 4) if ranges else None,
    }
    flags = []
    for k in ("malformed", "misaligned", "conflicting", "inconsistent", "negative_volume"):
        if issues.get(k):
            flags.append(f"{issues[k]} {k} rows")
    if off_grid:
        flags.append(f"{len(off_grid)} bars off the {tick} tick grid")
    if missing:
        flags.append(f"{len(missing)} open-market minutes missing in {len(runs)} runs")
    report["flags"] = flags
    from bots.tradegenome_sentinel.instrument import pipeline  # here: the pipeline imports the engine
    _, syn = pipeline.fill_no_trade(p, {t: b for t, b in s.bars.items() if t >= start})
    counts = pipeline.fill_counts(syn)
    report["no_trade_fill"] = {"max_run": p.no_trade_fill, "closed_fill": p.closed_fill, **counts,
                               "still_missing_open_minutes": len(missing) - counts["open_market"],
                               "rule": "a run of at most max_run missing open-market minutes between two present "
                                       "open-market minutes = no trades: flat at the previous close, volume 0, synthetic; "
                                       "with closed_fill, also missing closed-window minutes inside a mixed 4H bucket"}
    return report


def write_gate(p: ip.Profile) -> Path:
    report = gate(p)
    out = root() / p.storage.native.rsplit("/", 1)[0] / "reports" / f"gate_{datetime.now(UTC):%Y%m%dT%H%M%SZ}.json"
    out.parent.mkdir(parents=True, exist_ok=True)
    out.write_text(json.dumps(report, indent=1), encoding="utf-8")
    return out


def main(argv: list[str]) -> None:
    if len(argv) != 2 or argv[0] not in ("download", "gate"):
        raise SystemExit(__doc__)
    p = market(argv[1])
    if argv[0] == "download":
        path = download(p)
        print(f"{p.key}: {path}")
    else:
        out = write_gate(p)
        r = json.loads(out.read_text(encoding="utf-8"))
        print(f"{p.key}: {out}\n  rows {r['rows']}, coverage {r['coverage_pct']}% of {r['open_market_minutes']} open-market minutes, "
              f"flags: {r['flags'] or 'none'}")


if __name__ == "__main__":
    main(sys.argv[1:])
