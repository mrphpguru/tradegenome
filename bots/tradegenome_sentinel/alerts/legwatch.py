"""The every-second check of open option trades on paper (owner 27 Dec 2026: "Yes build it"), job `sentinel@leg-watch`.

The paper runner (alerts/irpaper.py) looks at the stored prices about once a minute, as the backtest does. This job follows
the same trades on live prices beside it:
  1. auto/legs_feed.py says what is open and on which legs;
  2. their Fyers symbols go to the Redis key md:want, sidecar-fyers/ticks.py subscribes them on its one socket and keeps the
     newest price of each at md:quote:<symbol>;
  3. once a second the prices are steadied (options/seconds.py) and kept in storage/bot-sentinel/leg-seconds/<trade>.jsonl;
  4. the rule's own evaluator (options/position.py) runs over them: no second copy of any rule.
Result per trade: storage/bot-sentinel/strategy-paper-seconds/v<version_id>__<market>.json, read by irpaper (its card) and the
version's page. It reads and records only: no Telegram, no order, and the paper record that counts is not touched.
When live prices stop, the stored ones go on and `off_ms` says since when. A trade with a future leg is not watched."""
from __future__ import annotations

import json
import os
import sys
import time
from bisect import bisect_left
from pathlib import Path

from bots.tradegenome_sentinel.data import native
from bots.tradegenome_sentinel.options import catalog, position, seconds

RECORD = native.STORAGE / "strategy-paper-seconds"
ROWS = native.STORAGE / "leg-seconds"
WANT, ALIVE, QUOTE = "md:want", "md:ticks:alive", "md:quote:"  # written / read by sidecar-fyers/ticks.py
TRIM = 3_600  # rows dropped at a time
WANT_EVERY_MS, WANT_TTL_S = 10_000, 60
FEED_FRESH_MS = 180_000  # the runner writes on every new market minute: older = the market is closed
FEED_GONE_MS = 7 * 86_400_000  # longer than any weekend with holidays: the rule was paused with the trade open, no result
BACK_MS = 600_000  # a trade can stay open for months: the walk goes on from where it stood this long ago, older live prices are dropped


def record(vid: int, market: str, folder: Path | None = None) -> dict:
    try:
        return json.loads(((folder or RECORD) / f"v{vid}__{market}.json").read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return {"trades": {}}


class Trade:
    """One open paper trade followed on live prices."""

    def __init__(self, feed: dict, key: str, ir: dict, chain, symbols, cfg: dict, folder: Path, old: dict | None = None) -> None:
        self.feed, self.key, self.pos, self.chain, self.cfg = feed, key, ir["position"], chain, cfg
        self.symbol_of, self.symbols, self.steady = symbols, {}, {}
        self.trade, self.count = feed["trades"][key], (old or {}).get("seconds") or 0
        self.path = folder / (key.replace("|", "_") + ".jsonl")
        self.rows = [json.loads(x) for x in self.path.read_text(encoding="utf-8").splitlines() if x.endswith("}]")] if self.path.exists() else []
        self.saved = self.path.with_suffix(".kept.json")
        self.kept = json.loads(self.saved.read_text(encoding="utf-8")) if self.saved.exists() else None
        self.next_ms = self.quiet_from = 0
        self.off_ms = (old or {}).get("off_ms") or 0
        self.live_from = (old or {}).get("live_from_ms") or (self.rows[0][0] if self.rows else None)
        self.error: str | None = None
        self.out: dict = {}
        self.legs(feed["trades"][key]["legs"])
        self.pulse = None  # MCX trades on after NIFTY's last tick: its future's ticks say that the socket is alive
        if (catalog.underlying(feed["underlying"]) or {}).get("venue") == "mcx":
            self.pulse = self.symbol_of({"kind": "FUT", "expiry": feed["trades"][key]["legs"][0]["expiry"]}, feed["underlying"])

    def wants(self) -> set[str]:
        return {*self.symbols.values(), *([self.pulse] if self.pulse else [])}

    def legs(self, rows: list[dict]) -> None:
        """The legs seen so far, by their Fyers symbol. A leg not found is tried again with the next look."""
        for lg in rows:
            n = seconds.name(lg)
            if n not in self.symbols:
                try:
                    self.symbols[n] = self.symbol_of(lg, self.feed["underlying"])
                    self.steady[n] = seconds.Steady(self.cfg["samples"])
                except Exception as e:  # noqa: BLE001 - the stored prices still price this leg
                    self.error = f"{n}: {e}"[:200]

    def sample(self, now: int, quotes: dict[str, dict], alive: bool) -> None:
        """One second: the steadied price of each leg becomes a row when it changed, and at least every row_s."""
        live = alive and bool(self.symbols) and all(s in quotes for s in self.symbols.values())
        if live:
            self.quiet_from = 0
        else:
            open_market = now - self.feed["at_ms"] <= FEED_FRESH_MS
            self.quiet_from = (self.quiet_from or now) if open_market else 0
            if self.quiet_from and not self.off_ms and now - self.quiet_from >= self.cfg["tell_after_s"] * 1000 and self.out.get("state") != "closed":
                self.off_ms = self.quiet_from
        if not alive or not quotes:
            for s in self.steady.values():
                s.q.clear()
            return
        got = {}
        for n, sym in self.symbols.items():
            if q := quotes.get(sym):
                if (v := self.steady[n].add(q.get("b"), q.get("a"), q.get("p"))) and (v[2] or (v[0] and v[1])):
                    got[n] = v
        if not got or (self.rows and got == self.rows[-1][1] and now - self.rows[-1][0] < self.cfg["row_s"] * 1000):
            return
        self.rows.append([now, got])
        self.count += 1
        self.live_from = self.live_from or now
        self.path.parent.mkdir(parents=True, exist_ok=True)
        with self.path.open("a", encoding="utf-8") as f:
            f.write(json.dumps(self.rows[-1], separators=(",", ":")) + "\n")

    def keep(self, kept: dict | None) -> None:
        """What a restart needs, and the prices still ahead of it: neither grows with the weeks a trade is open."""
        if not kept or kept == self.kept:
            return
        self.kept = kept
        first = bisect_left(self.rows, kept["ms"] - self.cfg["alive_s"] * 1000, key=lambda r: r[0])
        if first < TRIM:  # not on every look
            return
        self.rows = self.rows[first:]
        for p, text in ((self.saved, json.dumps(kept)), (self.path, "".join(json.dumps(r, separators=(",", ":")) + "\n" for r in self.rows))):
            tmp = p.with_suffix(".tmp")
            tmp.write_text(text, encoding="utf-8")
            os.replace(tmp, p)

    def evaluate(self, now: int) -> dict:
        """The rule over every price so far. final: nothing that is still to come can change it."""
        t, clock = self.feed["trades"].get(self.key, self.trade), time.perf_counter()
        self.trade = t
        end = t.get("chart_exit") or {}
        if hasattr(self.chain, "refresh"):
            self.chain.refresh()
        src = seconds.SecondsChain(self.chain, self.rows, self.cfg["alive_s"] * 1000)
        p = position.run(self.pos, {"side": t["side"], "entry_ms": t["at_ms"], "exit_ms": end.get("ms"), "exit_kind": end.get("kind")}, src, kept=self.kept, now=now, back=BACK_MS)
        self.keep(p.pop("kept", None))
        self.legs(p.get("legs") or [])
        over = p.get("status") in ("win", "loss")
        settled = over and t["status"] != "open" and (bool(end) or now - p["exit_ms"] >= self.cfg["final_after_s"] * 1000)
        lost = not settled and now - self.feed["at_ms"] > FEED_GONE_MS
        self.out = {"at_ms": t["at_ms"], "state": "final" if settled else "stopped" if lost else "closed" if over else "open",
                    **{k: p.get(k) for k in ("status", "net_inr", "charges_inr", "exit_kind", "exit_ms")},
                    "legs": [{k: lg.get(k) for k in ("n", "again", "side", "kind", "strike", "expiry", "entry", "entry_ms", "exit", "exit_ms", "stopped")} for lg in p.get("legs") or []],
                    "minute": {k: t.get(k) for k in ("status", "net_inr", "exit_kind", "exit_ms")}, "seconds": self.count,
                    "live_from_ms": self.live_from, "off_ms": self.off_ms or None, "error": self.error, "checked_ms": now}
        took = (time.perf_counter() - clock) * 1000
        asleep = 0 if now - self.feed["at_ms"] <= FEED_FRESH_MS or settled else 60_000  # nights and weekends: a look a minute is enough
        self.next_ms = now + max(self.cfg["evaluate_s"] * 1000, int(20 * took), asleep)  # never more than a twentieth of one core
        return self.out


class Watch:
    def __init__(self, r, symbol_of, chain_of=None, export=None, feeds=None, record_to: Path = RECORD, rows: Path = ROWS, cfg: dict | None = None) -> None:
        self.r, self.symbol_of, self.cfg = r, symbol_of, cfg or seconds.settings()
        self.chain_of, self.export, self.feeds = chain_of or position.chain_for, export, feeds
        self.record_to, self.rows = record_to, rows
        self.open: dict[str, Trade] = {}
        self.over: set[str] = set()
        self.want_ms = 0

    def step(self, now: int) -> None:
        self._take(now)
        if not self.open:
            return
        if now - self.want_ms >= WANT_EVERY_MS:
            self.want_ms = now
            self.r.set(WANT, json.dumps(sorted({s for t in self.open.values() for s in t.wants()})), ex=WANT_TTL_S)
        syms = sorted({s for t in self.open.values() for s in t.symbols.values()})
        alive_at, *raw = self.r.mget([ALIVE, *(QUOTE + s for s in syms)])
        alive = alive_at is not None and now - int(alive_at) <= self.cfg["alive_s"] * 1000
        quotes = {s: json.loads(x) for s, x in zip(syms, raw) if x}
        for key, t in list(self.open.items()):
            t.sample(now, {s: quotes[s] for s in t.symbols.values() if s in quotes}, alive)
            if now >= t.next_ms:
                try:
                    self._write(t, t.evaluate(now))
                except Exception:  # a lost database: the next second starts again from the kept rows
                    del self.open[key]
                    raise
                if t.out["state"] in ("final", "stopped"):
                    del self.open[key]
                    self.over.add(key)
                    getattr(getattr(t.chain, "conn", None), "close", lambda: None)()

    def _take(self, now: int) -> None:
        for feed in self.feeds():
            for key, t in feed["trades"].items():
                if key in self.open:
                    self.open[key].feed = feed
                elif key not in self.over:
                    old = record(feed["version_id"], feed["market"], self.record_to)["trades"].get(key)
                    fresh = t["status"] == "open" and now - feed["at_ms"] <= FEED_FRESH_MS
                    if (old or {}).get("state") in ("final", "stopped") or any(lg["kind"] == "FUT" for lg in t["legs"]) or not (old or t["status"] == "open"):
                        self.over.add(key)
                        continue
                    if not (old or fresh):
                        continue
                    e = self.export(feed.get("ir_file") or "")
                    if e:
                        self.open[key] = Trade(feed, key, e["ir"], self.chain_of(e["ir"]), self.symbol_of, self.cfg, self.rows, old)

    def _write(self, t: Trade, out: dict) -> None:
        vid, market = t.feed["version_id"], t.feed["market"]
        body = record(vid, market, self.record_to)
        body["trades"][t.key] = out
        both = [x for x in body["trades"].values() if x["state"] == "final" and x["seconds"] and x["minute"].get("status") in ("win", "loss")]
        body |= {"unit": "inr", "summary": {"trades": len(both), "net_inr": round(sum(x["net_inr"] for x in both), 2), "minute_net_inr": round(sum(x["minute"]["net_inr"] for x in both), 2)}}
        self.record_to.mkdir(parents=True, exist_ok=True)
        p = self.record_to / f"v{vid}__{market}.json"
        tmp = p.with_suffix(".tmp")
        tmp.write_text(json.dumps(body, indent=1), encoding="utf-8")
        os.replace(tmp, p)


def main() -> int:
    from bots.tradegenome_sentinel.alerts import irpaper
    from bots.tradegenome_sentinel.auto import legs_feed
    from bots.tradegenome_sentinel.broker.sidecar import Fyers
    from bots.tradegenome_sentinel.live.ticks import _redis
    names = Fyers()  # only its contract list is used here (instrument_master), never an order
    w = Watch(_redis(), lambda lg, und: names.contract(lg, und)["symbol"], export=irpaper.export, feeds=legs_feed.read)
    print("leg-watch: open paper legs on live prices, once a second; reads and records only", flush=True)
    said = None
    while True:
        t0 = time.time()
        try:
            w.step(int(t0 * 1000))
            said = None
        except Exception as e:  # noqa: BLE001 - one bad second never stops the next; the minute check does not depend on it
            if (err := f"{type(e).__name__}: {e}"[:200]) != said:
                print("leg-watch:", err, flush=True)
            said = err
            time.sleep(5)
        time.sleep(max(0.05, 1 - (time.time() - t0)))


if __name__ == "__main__":
    sys.exit(main())
