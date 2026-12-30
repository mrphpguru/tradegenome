"""The Story of every builder strategy's paper trade, made by Sentinel itself (doc 116 item 116-2; owner 29 Dec 2026: "builder =
research and must not disturb Sentinel; once on paper or live, Sentinel takes care of everything"). Job `sentinel@stories`, nice 10.

The calculation is the builder's own (publiclab/builder.py story), so the rupees are the same; only the process is another one: a
search or a preview in sentinel@builder can no longer make a running trade's Story wait. No strategy maths in a chart viewer or a page.

What it follows is what the alert loop writes (alerts/irpaper.py: stages.json and v<version>__<market>.json); it asks nobody else.
* an open trade: made as soon as it is in the record, again at once when a leg changes, else every EVERY_S (WATCHED_S while someone
  looks at it), only when there is a newer minute, and never more than about a tenth of the time (a long trade costs more to tell)
* a closed one: at the close, and once more when its last candles (builder.TAIL_MS) are stored
* one that is asked for (Redis list WANT, pushed by viewer/legs_rows.py): any trade of a version that is or was on paper

Kept in Redis under key(); read by the chart (viewer/legs_rows.py) and by the Story page (Laravel BuilderJobs::story, Sentinel's
first). It reads and records only: no alert, no order, no strategy decision.
"""
from __future__ import annotations

import json
import sys
import time
from pathlib import Path

from bots.tradegenome_sentinel.alerts import irpaper
from bots.tradegenome_sentinel.strategies import ir_eval

STORY = "sentinel:story:"
WANT = "sentinel:stories:want"
KEEP_S = 30 * 86_400
EVERY_S, WATCHED_S, LOOK_S = 300, 60, 150  # an open trade nobody looks at, one on a screen, and how long one look counts
RETRY_S, SHARE = 60, 10  # a Story that could not be made; at most one part in SHARE of the time goes to one trade
RECENT_MS, NEWEST = 7 * 86_400_000, 20  # closed trades made without being asked: this young, this many per version
NOT_PAPER = "not on paper"
PASS_S = 10


def key(version: int, conf_ms: int, market: str) -> str:
    return f"{STORY}{int(version)}:{int(conf_ms)}:{market}:{ir_eval.ENGINE_VERSION}.{ir_eval.STORY_VERSION}"


def _read(p: Path):
    try:
        return json.loads(p.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return None


def rows(folder: Path | None = None) -> dict[tuple[int, str], dict]:
    """(version, market) → the alert loop's row, for what is on paper, live or only finishing its trade."""
    return {(int(r["version_id"]), r["market"]): r for r in _read((folder or irpaper.PAPER) / "stages.json") or [] if r.get("version_id")}


def trades(folder: Path | None = None) -> dict[tuple[int, int, str], dict]:
    """(version, signal, market) → {market as the rule names it, end_ms or None, at_ms, legs}, from the paper records."""
    out = {}
    for p in (folder or irpaper.PAPER).glob("v*__*.json"):
        vid, _, raw = p.stem[1:].partition("__")
        rec = _read(p)
        if not vid.isdigit() or not isinstance(rec, dict):
            continue
        mk = ir_eval.MARKET.get(raw, raw)
        for t in sorted((t for t in rec.get("trades") or [] if t.get("conf_ms")), key=lambda t: t["conf_ms"])[-NEWEST:]:
            out[(int(vid), int(t["conf_ms"]), mk)] = {"raw": raw, "end_ms": t.get("exit_ms") or t["conf_ms"], "at_ms": None, "legs": None, "rec": t}
        for t in rec.get("open") or []:
            if t.get("conf_ms"):
                seen = [[lg.get(k) for k in ("n", "again", "qty", "stopped", "exit_ms")] if lg.get("stopped") else [lg.get("n"), lg.get("again")] for lg in t.get("legs") or []]
                out[(int(vid), int(t["conf_ms"]), mk)] = {"raw": raw, "end_ms": None, "at_ms": t.get("at_ms"), "legs": json.dumps(seen)}
    return out


def due(t: dict, was: dict | None, looked: float, now: float) -> bool:
    """Is it time to make this trade's Story (again)? was: what was last made of it."""
    from bots.tradegenome_sentinel.publiclab import builder
    if was is None:
        return t["end_ms"] is None or now * 1000 - t["end_ms"] < RECENT_MS or now - looked < LOOK_S
    if not was["ok"]:
        return now - was["at"] >= max(RETRY_S, SHARE * was["cost"]) and (t["end_ms"] is None or now * 1000 - t["end_ms"] < RECENT_MS or now - looked < LOOK_S)
    if t["end_ms"] is not None:
        full = (t["end_ms"] + builder.TAIL_MS) / 1000 + 120
        # made at the close before its last minute was stored, it still says "open": again each RETRY_S until it says the end
        return was["end_ms"] is None or not was.get("ended", True) and now - was["at"] >= RETRY_S or was["at"] < full <= now
    if t["legs"] != was["legs"]:
        return True
    return t["at_ms"] != was["at_ms"] and now - was["at"] >= max(WATCHED_S if now - looked < LOOK_S else EVERY_S, SHARE * was["cost"])


def make(vid: int, conf_ms: int, market: str, raw: str, row: dict | None, tell=None, rec: dict | None = None) -> dict:
    """One trade's Story, by the builder's own calculation, with the page's plain start words (strategy:stages); a closed
    trade with the record's own fills and result (rec)."""
    from bots.tradegenome_sentinel.marks import volume
    from bots.tradegenome_sentinel.publiclab import builder
    try:
        e = irpaper.export(row["ir_file"]) if row and row.get("ir_file") else None
        return (tell or builder.story)(vid, conf_ms, raw, words=(row or {}).get("words") or None, **({"load": lambda _: e} if e else {}), **({"record": rec} if rec else {}))
    except Exception as x:  # noqa: BLE001 - the screen says why, the job goes on
        return {"ok": False, "why": f"{type(x).__name__}: {x}"[:300]}
    finally:
        volume.forget()  # the loader keeps each minute's volume: this job reads a trade's days and lets them go


class Stories:
    def __init__(self, r, pfx: str, folder: Path | None = None, tell=None) -> None:
        self.r, self.pfx, self.folder, self.tell = r, pfx, folder, tell
        self.made: dict[tuple, dict] = {}
        self.looked: dict[tuple, float] = {}

    def want(self, raw: str, now: float) -> None:
        try:
            j = json.loads(raw)
            self.looked[(int(j["version"]), int(j["conf_ms"]), str(j["market"]))] = now
        except (ValueError, KeyError, TypeError):
            return

    def one(self, k: tuple, t: dict, row: dict | None, now: float) -> None:
        clock = time.perf_counter()
        body = make(k[0], k[1], k[2], t["raw"], row, self.tell, t.get("rec"))
        cost, at = time.perf_counter() - clock, self.pfx + key(*k)
        if body.get("ok"):
            self.r.set(at, json.dumps(body, separators=(",", ":"), default=str), ex=KEEP_S)
            self.r.delete(at + ":why")
        else:
            self.r.set(at + ":why", str(body.get("why") or "This trade's story could not be made."), ex=RETRY_S * 2)
        st = body.get("story") or {}
        told = (st.get("play") or {}).get("to_ms") is not None or any(x.get("step") == "Result" or x.get("phase") == "ended" for x in st.get("steps") or [])
        self.made[k] = {**t, "ok": bool(body.get("ok")), "at": now, "cost": cost, "ended": told}
        print(time.strftime("%H:%M:%S"), f"story v{k[0]} {k[1]} {k[2]}: {'ok' if body.get('ok') else body.get('why')} in {cost:.1f} s", flush=True)

    def pass_(self, now: float | None = None) -> int:
        now = now or time.time()
        self.looked = {k: v for k, v in self.looked.items() if now - v < LOOK_S}
        on, known, n = rows(self.folder), trades(self.folder), 0
        for k in self.looked:  # asked for: older than the newest of its record, or its record's trade is not written yet
            if k not in known:
                raw = next((m for v, m in on if v == k[0] and ir_eval.MARKET.get(m, m) == k[2]), None) or next(
                    (p.stem.partition("__")[2] for p in (self.folder or irpaper.PAPER).glob(f"v{k[0]}__*.json") if ir_eval.MARKET.get(p.stem.partition("__")[2], p.stem.partition("__")[2]) == k[2]), None)
                if raw is None:
                    self.r.set(self.pfx + key(*k) + ":why", NOT_PAPER, ex=RETRY_S * 2)
                else:
                    known[k] = {"raw": raw, "end_ms": k[1], "at_ms": None, "legs": None}
        # an open trade first, then the newest
        for k, t in sorted(known.items(), key=lambda kv: (kv[1]["end_ms"] is not None, -kv[0][1])):
            was = self.made.get(k)
            if was is None and t["end_ms"] is not None and now * 1000 - t["end_ms"] > 2 * 3600_000 and self.r.exists(self.pfx + key(*k)):
                self.made[k] = {**t, "ok": True, "at": now, "cost": 0.0}  # made before this start, and it can't change any more
            elif due(t, was, self.looked.get(k, 0.0), now):
                self.one(k, t, on.get((k[0], t["raw"])), now)
                n += 1
        self.made = {k: v for k, v in self.made.items() if k in known}
        return n


def run() -> None:
    import os
    from bots.tradegenome_sentinel.publiclab import builder
    os.nice(10)  # below the charts and the alerts (speed rule)
    r, pfx = builder.connect()
    s, last = Stories(r, pfx), 0.0
    print(time.strftime("%H:%M:%S"), f"stories: paper trades of {irpaper.PAPER}, asked for on {pfx}{WANT}", flush=True)
    while True:
        try:
            got = r.blpop(pfx + WANT, timeout=max(1, int(PASS_S - (time.time() - last))))
            while got:
                s.want(got[1], time.time())
                got = (None, raw) if (raw := r.lpop(pfx + WANT)) is not None else None
            s.pass_()
            last = time.time()
        except Exception as e:  # noqa: BLE001 - Redis away for a moment: wait and go on
            print(f"stories: {type(e).__name__}: {e}"[:300], file=sys.stderr, flush=True)
            time.sleep(5)


if __name__ == "__main__":
    run()
