"""Rule pictures for the public lab (doc 111 §8.7, owner 12 Dec 2026: "put some real image as gallery to understand the
rule, as image speak louder").

Per published strategy x market: one clear backtest win and one clean stop-out, each already a public replay (so the
same lag rules hold). Each picture is the lab's own trade page frozen at one story moment (`?shot=1&at=<ms>&theme=`),
captured by Playwright as WebP in light and dark: setup, entry, management (trailing rules), target or exit, stop.

Runs off the live path at low priority (`nice -n 19 python -m bots.tradegenome_sentinel.publiclab gallery`), once per
strategy version: a market whose manifest names the current version and whose files exist is skipped (speed rule).
Writes storage/bot-sentinel/public/gallery/<id>__<market>/{<n>-light.webp, <n>-dark.webp, gallery.json}; the next
publish copies the manifest into the strategy file (`gallery`, publish.gallery_items).
"""
from __future__ import annotations

import json
import os
import subprocess
from datetime import datetime, timedelta, timezone
from pathlib import Path

from bots.tradegenome_sentinel.publiclab import guard, publish

SHOTS_JS = Path(__file__).resolve().parent / "shots.cjs"
BASE = "http://127.0.0.1"
W, H = 800, 450
IST = timezone(timedelta(hours=5, minutes=30))
PART_WORDS = {"setup": "Setup", "entry": "Entry", "management": "While the trade is open", "target": "Target",
              "exit": "Exit", "stop": "Stop loss"}


def _day(ms: int) -> str:
    return datetime.fromtimestamp(ms / 1000, IST).strftime("%-d %b %Y")


def _read(out: Path, name: str) -> dict | None:
    try:
        return json.loads((out / name).read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return None


def _sentence(words: str) -> str:
    w = " ".join(str(words or "").split()).rstrip(".")
    return w[:1].upper() + w[1:] if w else ""


def pick(doc: dict, out: Path) -> tuple[tuple[dict, dict] | None, tuple[dict, dict] | None]:
    """(win trade, its replay), (loss trade, its replay): the biggest backtest win, and the stop-out nearest −1 R."""
    wins, losses = [], []
    for t in doc.get("backtest_trades") or []:
        if not t.get("replay") or t.get("r") is None:
            continue
        rp = _read(out, t["replay"])
        if not rp or not (rp.get("story") or {}).get("steps"):
            continue
        reason = ((rp.get("summary") or {}).get("exit") or {}).get("reason")
        if t["result"] == "win" and t["r"] > 0:
            wins.append((t, rp))
        elif t["result"] == "loss" and (reason == "stop" or reason in (None, "other") and t["r"] <= -0.9):
            losses.append((t, rp))
    win = max(wins, key=lambda x: x[0]["r"], default=None)
    loss = min(losses, key=lambda x: abs(x[0]["r"] + 1), default=None)
    return win, loss


def shots(doc: dict, win, loss) -> list[dict]:
    """The story moments to picture, in rule-sheet order, each with a one-sentence caption from the engine's own story."""
    out = []

    def add(part, t, rp, at, words):
        last = max(int(b[0]) for b in rp["bars"]) if rp.get("bars") else at
        out.append({"part": part, "entry_ms": t["entry_ms"], "at_ms": min(int(at), last), "result": t["result"],
                    "caption": f"{PART_WORDS[part]}: {_sentence(words)}, {_day(t['entry_ms'])}."})

    if win:
        t, rp = win
        steps = rp["story"]["steps"]
        tf = int(rp.get("tf_ms") or 60_000)
        setup = [x for x in steps if x.get("phase") in ("pending", "setup") and x.get("ms")]
        if setup:
            x = setup[-1]  # "setup ready" can carry the entry's time; the picture is one minute before the entry at most
            add("setup", t, rp, min(int(x.get("at") or x["ms"]), t["entry_ms"] - 60_000), x.get("text"))
        ent = next((x for x in steps if x.get("phase") == "entered"), None)
        later = [int(x["ms"]) for x in steps if x.get("ms") and int(x["ms"]) > t["entry_ms"]]
        at = min([t["entry_ms"] + 3 * tf] + [m - m % tf - 60_000 for m in later])  # before the candle of the next step (e.g. +1R)
        add("entry", t, rp, max(at, t["entry_ms"] + 60_000), (ent or {}).get("text") or "the trade opens")
        moves = [x for x in steps if x.get("phase") == "entered" and x.get("sl") and x.get("ms")]
        if moves:
            add("management", t, rp, int(moves[0]["ms"]) + 2 * 60_000, moves[0].get("text"))
        reason = ((rp.get("summary") or {}).get("exit") or {}).get("reason")
        end = next((x for x in reversed(steps) if x.get("phase") == "ended"), None)
        words = (end or {}).get("text") or ""
        if reason not in ("target", "stop", "time", "trail"):
            words = f"the trade ends, {words}" if words else "the trade ends"
        add("target" if reason == "target" else "exit", t, rp, t["exit_ms"] + 3 * tf, words)
    if loss:
        t, rp = loss
        tf = int(rp.get("tf_ms") or 60_000)
        end = next((x for x in reversed(rp["story"]["steps"]) if x.get("phase") == "ended"), None)
        words = (end or {}).get("text") or ""
        if not any(w in words.lower() for w in ("sl", "stop")):  # some engines end with only "price · R"
            words = f"the stop is hit, {words}" if words else "the stop is hit"
        add("stop", t, rp, t["exit_ms"] + 3 * tf, words)
    return out


def capture(jobs: list[dict], timeout: int = 900) -> list[dict]:
    """Run the Playwright capture (shots.cjs): [{url, path}] → [{path, ok, error?}]."""
    env = {**os.environ, "NODE_PATH": os.environ.get("NODE_PATH", "/usr/local/lib/node_modules"),
           "PLAYWRIGHT_BROWSERS_PATH": os.environ.get("PLAYWRIGHT_BROWSERS_PATH", "/opt/pw-browsers")}
    r = subprocess.run(["node", str(SHOTS_JS)], input=json.dumps({"w": W, "h": H, "jobs": jobs}), text=True,
                       capture_output=True, timeout=timeout, env=env, check=False)
    try:
        return json.loads(r.stdout or "[]")
    except ValueError:
        return [{"path": j["path"], "ok": False, "error": (r.stderr or "")[-300:]} for j in jobs]


def run(out: Path = publish.OUT, cfg: dict | None = None, base: str = BASE, cap=capture, force: bool = False,
        only: str | None = None) -> dict:
    cfg = cfg or publish.config()
    idx = _read(out, "index.json") or {}
    done, kept, failed = [], [], []
    for s in idx.get("strategies") or []:
        key = f"{s['id']}__{s['market']}"
        if only and s["id"] != only:
            continue
        doc = _read(out, f"strategy/{key}.json")
        if not doc:
            continue
        folder = out / "gallery" / key
        man = _read(folder, "gallery.json") or {}
        if not force and man.get("version") == doc["version"] and all(
                (out / i[k]).exists() for i in man.get("items") or [] for k in ("light", "dark")):
            kept.append(key)
            continue
        items = shots(doc, *pick(doc, out))
        if guard.check({"items": items}, cfg):
            failed.append({"key": key, "why": guard.check({"items": items}, cfg)[:3]})
            continue
        folder.mkdir(parents=True, exist_ok=True)
        jobs = []
        for n, it in enumerate(items, start=1):
            for theme in ("light", "dark"):
                rel = f"gallery/{key}/{n}-{theme}.webp"
                it[theme] = rel
                jobs.append({"url": f"{base}/lab/{s['market']}/{s['id']}/trade/{it['entry_ms']}?shot=1&at={it['at_ms']}&theme={theme}",
                             "path": str(out / rel)})
            it["w"], it["h"] = W, H
        res = {r["path"]: r for r in cap(jobs)} if jobs else {}
        bad = [r for r in res.values() if not r.get("ok")] + [{"path": j["path"], "error": "no result"} for j in jobs if j["path"] not in res]
        if bad:
            failed.append({"key": key, "why": [f"{Path(b['path']).name}: {b.get('error')}" for b in bad[:3]]})
            continue
        publish._write(out, f"gallery/{key}/gallery.json", {"version": doc["version"], "items": items})
        done.append(key)
    return {"done": done, "kept": kept, "failed": failed}
