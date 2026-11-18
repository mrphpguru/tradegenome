"""My trading rules for the decision coach (82_DECISION_COACH_C1_PLAN.md §4, §8). One file, one writer (the home
server, POST /api/coach/rules); the viewers and Telegram only read it.

Every save appends a version, so each coach answer can name the rules it used, and older rules are never lost. One set
of rules covers every instrument, current and future: an instrument without its own wallet row uses `default`, and a
strategy can be allowed on an instrument only while it is live there (strategies/registry.json).

Exit plans can be picked only from measured options: the strategy's tested plan, or a style the trail replay
(trail/replay.json, the same next_stop() the live trail job runs) has a result for on that strategy × instrument.
"""
from __future__ import annotations

import copy
import json
import time
from decimal import Decimal, InvalidOperation
from pathlib import Path

from bots.tradegenome_sentinel.data import native

RULES = native.STORAGE / "coach" / "rules.json"
FORMAT = "tg-coach-rules/1"
WALLETS = ("INR", "USDT")
PLAN_KINDS = ("full", "partial_trail", "trail")
TRAIL_STYLES = ("rsteps", "candle", "distance")  # trail/styles.py B, C, D
STYLE_NAMES = {"rsteps": "B · R-steps", "candle": "C · 15M candle trail", "distance": "D · 1R behind best"}
REPLAY_NAME = {("full", None): "fixed", ("trail", "rsteps"): "rsteps_notarget", ("trail", "candle"): "candle_notarget",
               ("trail", "distance"): "distance_notarget", ("partial_trail", "candle"): "book50_candle",
               ("partial_trail", "rsteps"): "book50_rsteps"}
# the plan each strategy was tested with (its own exits; doc 79 §4.3)
TESTED_PLAN = {"ema5": {"kind": "full", "style": None}, "ngfvg": {"kind": "full", "style": None},
               "emabuy": {"kind": "trail", "style": "rule"}, "trend200": {"kind": "trail", "style": "rule"}}
GROUPS = {"metals": ["xau", "xag"], "energy": ["cl", "natgas"], "crypto": ["btc", "eth"]}

# (key, default, lowest, highest) for the numeric limits; every limit is {on, hard, value}
LIMITS = {
    "against_15m": (None, None, None), "news_min": ("15", "0", "240"), "rr_min": ("1.5", "0.5", "10"),
    "daily_stop_r": ("-3", "-20", "-0.5"), "daily_stop_money_x": ("3", "1", "20"), "max_trades": ("4", "1", "50"),
    "cooloff_losses": ("2", "1", "10"), "cooloff_min": ("15", "1", "240"), "stop_wide_atr": ("3", "0.5", "20"),
    "chase_r": ("0.3", "0.05", "2"), "open_risk_pct": ("2", "0.1", "20"), "group_risk_pct": ("1.5", "0.1", "20"),
    "leverage_max": ("10", "1", "100"),
}
SOFT_BY_DEFAULT = {"stop_wide_atr", "chase_r"}
OFF_BY_DEFAULT = {"chase_r"}


def _limits_default() -> dict:
    out = {}
    for k, (val, _, _) in LIMITS.items():
        out[k] = {"on": k not in OFF_BY_DEFAULT, "hard": k not in SOFT_BY_DEFAULT}
        if val is not None:
            out[k]["value"] = val
    return out


def defaults(live: dict[str, list[str]]) -> dict:
    """The starting rules. `live`: instrument → the engines live there (registry)."""
    return {
        "wallets": {"default": {"wallet": "INR", "risk_pct": "0.5"}, "xau": {"wallet": "INR", "risk_pct": "0.75"}},
        "allowed": {k: list(v) for k, v in live.items()},
        "exit_plan": {},  # "<engine>|<market>": {kind, style}; missing = the tested plan
        # owner 18 Nov 2026: book 50 % at 1R, SL to entry, trail the rest. "3M swings" is not a style Sentinel has or has
        # measured; C (15M candle trail) is the nearest measured one, to be confirmed by the owner on the rules page.
        "default_plan": {"kind": "partial_trail", "style": "candle"},
        "limits": _limits_default(),
        "brakes": {"losses_in_row": {"on": True, "count": "3", "half_next": "2"},
                   "week_r": {"on": True, "value": "-6"}, "month_pct": {"on": True, "value": "-10"}},
        "groups": copy.deepcopy(GROUPS),
        "counter_trend": "never",
        "atr_band": {"low": "0.6", "high": "2"},
        "day_start_ist": "05:30",
    }


# ---- the live strategies and measured exit plans (read-only inputs) ------------------------------------------------

def live_engines() -> dict[str, list[str]]:
    """instrument → engines live there, from strategies/registry.json."""
    from bots.tradegenome_sentinel.strategies import tracker
    out: dict[str, list[str]] = {}
    for st in tracker.registry()["strategies"]:
        for mk, ms in st["markets"].items():
            if (ms or {}).get("status") == "live":
                out.setdefault(mk, []).append(st["engine"])
    return out


def measured(replay: dict | None = None) -> dict[str, dict]:
    """"<engine>|<market>" → {plan id: {kind, style, n, avg_r}} from the trail replay (its `fixed` row = the full plan)."""
    if replay is None:
        try:
            replay = json.loads((native.STORAGE / "trail" / "replay.json").read_text(encoding="utf-8"))
        except (OSError, ValueError):
            replay = {}
    out = {}
    for key, row in (replay.get("rules") or {}).items():
        mk, eng = key.split(":", 1)
        res = row.get("results") or {}
        opts = {}
        for (kind, style), name in REPLAY_NAME.items():
            a = (res.get(name) or {}).get("all") or {}
            if a.get("n"):
                opts[plan_id(kind, style)] = {"kind": kind, "style": style, "n": a["n"], "avg_r": a.get("avg_r")}
        out[f"{eng}|{mk}"] = opts
    return out


def plan_id(kind: str, style: str | None) -> str:
    return kind if not style else f"{kind}:{style}"


def options(engine: str, market: str, meas: dict) -> dict[str, dict]:
    """The exit plans that may be picked for a strategy on an instrument: its tested plan, plus every measured one."""
    t = TESTED_PLAN.get(engine, {"kind": "full", "style": None})
    out = {plan_id(t["kind"], t["style"]): {**t, "tested": True}}
    for pid, o in (meas.get(f"{engine}|{market}") or {}).items():
        out.setdefault(pid, {**o, "tested": pid == plan_id(t["kind"], t["style"])})
        out[pid] |= {"n": o.get("n"), "avg_r": o.get("avg_r")}
    return out


# ---- validation ------------------------------------------------------------------------------------------------------

class RulesError(ValueError):
    pass


def _num(v, what: str, lo: str | None, hi: str | None) -> str:
    try:
        d = Decimal(str(v).strip())
    except (InvalidOperation, ValueError):
        raise RulesError(f"{what} must be a number") from None
    if not d.is_finite() or (lo is not None and d < Decimal(lo)) or (hi is not None and d > Decimal(hi)):
        raise RulesError(f"{what} must be between {lo} and {hi}")
    return format(d.normalize(), "f")


def clean(new: dict, markets: list[str], live: dict[str, list[str]], meas: dict) -> dict:
    """Validate a full rules object from the page; returns the cleaned rules or raises RulesError (nothing saved)."""
    base = defaults(live)
    r = copy.deepcopy(base)
    for k in ("wallets", "allowed", "exit_plan", "default_plan", "limits", "brakes", "groups", "counter_trend", "atr_band"):
        if k in new:
            r[k] = new[k]
    # wallets
    if "default" not in r["wallets"]:
        raise RulesError("the Default wallet row is required (new instruments use it)")
    for mk, w in r["wallets"].items():
        if mk != "default" and mk not in markets:
            raise RulesError(f"unknown instrument {mk!r}")
        if (w or {}).get("wallet") not in WALLETS:
            raise RulesError(f"{mk}: wallet must be INR or USDT")
        r["wallets"][mk] = {"wallet": w["wallet"], "risk_pct": _num(w.get("risk_pct"), f"{mk} risk %", "0.05", "5")}
    # allowed strategies: live ones only
    for mk, engs in r["allowed"].items():
        if mk not in markets:
            raise RulesError(f"unknown instrument {mk!r}")
        bad = [e for e in engs if e not in live.get(mk, [])]
        if bad:
            raise RulesError(f"{mk}: {', '.join(bad)} is not live there (only live strategies can be allowed)")
        r["allowed"][mk] = sorted(set(engs))
    # exit plans: measured options only
    for key, p in list(r["exit_plan"].items()):
        eng, _, mk = key.partition("|")
        pid = plan_id(p.get("kind"), p.get("style"))
        if pid not in options(eng, mk, meas):
            raise RulesError(f"{key}: {pid} is not a measured exit plan for it")
        r["exit_plan"][key] = {"kind": p["kind"], "style": p.get("style")}
    dp = r["default_plan"]
    if dp.get("kind") not in PLAN_KINDS or (dp.get("kind") != "full" and dp.get("style") not in TRAIL_STYLES):
        raise RulesError("default plan: full, or a trail with style B, C or D")
    if dp.get("kind") == "partial_trail" and dp.get("style") == "distance":
        raise RulesError("default plan: 50 % + trail is measured with B or C only")
    r["default_plan"] = {"kind": dp["kind"], "style": None if dp["kind"] == "full" else dp["style"]}
    # limits
    lim = {}
    for k, (_, lo, hi) in LIMITS.items():
        v = r["limits"].get(k) or base["limits"][k]
        row = {"on": bool(v.get("on", True)), "hard": bool(v.get("hard", True))}
        if lo is not None:
            row["value"] = _num(v.get("value", base["limits"][k]["value"]), k.replace("_", " "), lo, hi)
        lim[k] = row
    r["limits"] = lim
    # brakes
    b = r["brakes"]
    r["brakes"] = {"losses_in_row": {"on": bool(b["losses_in_row"].get("on")),
                                     "count": _num(b["losses_in_row"].get("count"), "losses in a row", "1", "20"),
                                     "half_next": _num(b["losses_in_row"].get("half_next"), "trades at half risk", "1", "20")},
                   "week_r": {"on": bool(b["week_r"].get("on")), "value": _num(b["week_r"].get("value"), "week brake R", "-50", "-0.5")},
                   "month_pct": {"on": bool(b["month_pct"].get("on")), "value": _num(b["month_pct"].get("value"), "month brake %", "-90", "-0.5")}}
    # groups: each instrument in at most one group
    seen = {}
    for g, mks in r["groups"].items():
        for mk in mks:
            if mk not in markets:
                raise RulesError(f"group {g}: unknown instrument {mk!r}")
            if mk in seen:
                raise RulesError(f"{mk} is in two groups ({seen[mk]}, {g})")
            seen[mk] = g
    if r["counter_trend"] not in ("never", "warn"):
        raise RulesError("counter-trend must be never or warn")
    lo, hi = _num(r["atr_band"].get("low"), "ATR band low", "0.1", "1"), _num(r["atr_band"].get("high"), "ATR band high", "1", "10")
    r["atr_band"] = {"low": lo, "high": hi}
    r["day_start_ist"] = "05:30"
    return r


# ---- store -------------------------------------------------------------------------------------------------------------

def _flat(d, prefix=""):
    out = {}
    for k, v in (d or {}).items():
        key = f"{prefix}{k}"
        if isinstance(v, dict):
            out |= _flat(v, key + ".")
        else:
            out[key] = json.dumps(v, sort_keys=True)
    return out


def changes(old: dict, new: dict) -> list[str]:
    a, b = _flat(old), _flat(new)
    return [f"{k}: {a.get(k, '—')} → {b.get(k, '—')}" for k in sorted(set(a) | set(b)) if a.get(k) != b.get(k)]


def load(path: Path = RULES, live: dict[str, list[str]] | None = None) -> dict:
    """{"version": n, "saved_at": …, "rules": {...}}; version 0 = the defaults (nothing saved yet)."""
    try:
        body = json.loads(path.read_text(encoding="utf-8"))
        v = body["versions"][-1]
        return {"version": v["version"], "saved_at": v["saved_at"], "rules": v["rules"]}
    except (OSError, ValueError, KeyError, IndexError):
        return {"version": 0, "saved_at": None, "rules": defaults(live if live is not None else live_engines())}


def save(new: dict, markets: list[str], live: dict[str, list[str]], meas: dict, path: Path = RULES,
         now: float | None = None) -> dict:
    """Validate and append a version. Returns {"version", "saved_at", "changes"}; nothing is written when unchanged."""
    cur = load(path, live)
    rules = clean(new, markets, live, meas)
    diff = changes(cur["rules"], rules)
    if not diff and cur["version"]:
        return {"version": cur["version"], "saved_at": cur["saved_at"], "changes": []}
    try:
        body = json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        body = {"format": FORMAT, "versions": []}
    now = time.time() if now is None else now
    saved_at = time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime(now))
    version = (body["versions"][-1]["version"] if body["versions"] else 0) + 1
    body["versions"].append({"version": version, "saved_at": saved_at, "changes": diff, "rules": rules})
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_suffix(".tmp")
    tmp.write_text(json.dumps(body, indent=1), encoding="utf-8")
    tmp.replace(path)
    return {"version": version, "saved_at": saved_at, "changes": diff}


def for_market(rules: dict, market: str) -> dict:
    """The rules as they apply to one instrument: its wallet row (else Default), allowed engines, group, exit plans."""
    w = rules["wallets"].get(market) or rules["wallets"]["default"]
    group = next((g for g, mks in rules["groups"].items() if market in mks), None)
    plans = {k.split("|")[0]: v for k, v in rules["exit_plan"].items() if k.endswith(f"|{market}")}
    return {"wallet": w["wallet"], "risk_pct": w["risk_pct"], "allowed": rules["allowed"].get(market, []), "group": group,
            "exit_plan": plans, "default_plan": rules["default_plan"], "limits": rules["limits"], "brakes": rules["brakes"],
            "counter_trend": rules["counter_trend"], "atr_band": rules["atr_band"], "day_start_ist": rules["day_start_ist"]}
