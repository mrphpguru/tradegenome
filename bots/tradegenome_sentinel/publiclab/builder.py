"""The strategy builder's helper job (SB-3 §4f; owner 16 Dec 2026: "visualise the strategy in the chart while building
it", "enter a new video link so that I start building from it directly").

Job `sentinel@builder` (ops/linux/sentinel_job.py). Laravel pushes jobs to the Redis list `builder:jobs` (with Laravel's
key prefix) and reads the answer from `builder:result:<id>` (kept 15 minutes). Two kinds:

* preview {id, user, ir}: the rule on screen (saved or not) over the last 30 days of the market's 1-minute candles: up
  to three examples (newest win, newest loss, newest trade), each Sentinel's own Story with its candles, as the lab's
  trade page draws it (resources/js/lab-story.js); "N setups in 30 days"; with no setup, the step no day got past.
  Only each person's newest preview is run (the others answer "superseded").
* story {id, user, version, conf_ms, market, words}: one tested or paper trade's Story with its candles (owner 24 Dec 2026: the
  rule's own indicators in each trade story; speed rule: no strategy maths in the chart viewers). The minutes are read
  from the store over the rule's warm-up, so every library line is warm. Answered first, before previews, and kept a
  day under `builder:story:<version>:<conf>:<market>:<engine>.<story version>` so it opens at once the next time.
* video {id, user, url}: publiclab.draft.own(url) (Gemini, timed transcript, lab:draft-import, the daily cap, the
  Telegram card) in its own process, so previews never wait for a video; the answer carries the new draft id.

Sentinel never writes Laravel tables here: the draft import stays `php artisan lab:draft-import`.
"""
from __future__ import annotations

import json
import re
import subprocess
import sys
import time
from datetime import datetime, timedelta
from zoneinfo import ZoneInfo

JOBS = "builder:jobs"
RESULT = "builder:result:"
KEEP_S = 900
DAYS = 30
DAY_MS = 86_400_000
LEAD_MS = 2 * 3600_000  # candles before a story starts, as the lab's replay files (publiclab LEAD_MS)
TAIL_MS = 3600_000  # and after its end
MAX_SPAN_MS = 10 * DAY_MS  # a preview story's candles at most (a longer trade is cut at its end side)
VIDEOS: dict[str, subprocess.Popen] = {}


# ---- Redis (Laravel's connection and key prefix) -----------------------------------------------------------------------

def prefix(env: dict) -> str:
    """Laravel's Redis key prefix (config/database.php): REDIS_PREFIX, else slug(APP_NAME) + '-database-'."""
    if env.get("REDIS_PREFIX") is not None:
        return env["REDIS_PREFIX"]
    slug = re.sub(r"[^a-z0-9]+", "-", (env.get("APP_NAME") or "laravel").lower()).strip("-")
    return f"{slug}-database-"


def connect():
    import redis
    from bots.tradegenome_sentinel.store import db
    e = db._read_env(db.LARAVEL_ENV)
    r = redis.Redis(host=e.get("REDIS_HOST") or "127.0.0.1", port=int(e.get("REDIS_PORT") or 6379),
                    password=e.get("REDIS_PASSWORD") or None, db=int(e.get("REDIS_DB") or 0), decode_responses=True,
                    socket_timeout=30)
    return r, prefix(e)


# ---- preview -----------------------------------------------------------------------------------------------------------

def furthest(ir: dict, minutes: dict, since_ms: int) -> dict:
    """With no setup: how far each day got. {"stuck_at": step index (0 = step 1), "days": n}."""
    from bots.tradegenome_sentinel.strategies import ir_eval
    tz = ZoneInfo(ir["tz"])
    days = {ir_eval.DAYS[x] for x in ir["days"]}
    f = {int(t): tuple(float(x) for x in v) for t, v in minutes.items()}
    if not f:
        return {"stuck_at": 0, "days": 0}
    d = datetime.fromtimestamp(max(min(f), since_ms) / 1000, tz).date()
    last = datetime.fromtimestamp(max(f) / 1000, tz).date() + timedelta(days=1)  # the trading day that began this evening
    best, n = -1, 0
    while d <= last:
        if d.weekday() in days:
            n += 1
            D = ir_eval.Day(f, d, ir)
            got = 0
            for s in ir["setup"]:
                if not ir_eval.SETUP[s["block"]](D, s):
                    break
                got += 1
            best = max(best, got)
        d += timedelta(days=1)
    return {"stuck_at": max(best, 0), "days": n}


def pick(trades: list[dict]) -> list[dict]:
    """Newest win, newest loss, newest trade (no repeats), newest first."""
    out = []
    for want in ("win", "loss", None):
        x = next((t for t in reversed(trades) if (want is None or t["status"] == want) and t not in out), None)
        if x is not None:
            out.append(x)
    return sorted(out, key=lambda t: t["entry_ms"], reverse=True)


def story_bars(ir: dict, minutes: dict, keys: list[int], frm: int, to: int, conf_ms: int) -> list[list]:
    """The 1M candles a story is drawn on: before the start only the hours the rule reads (owner rule: market hours, no
    weekend or daily break, unless the rule trades them), so its lines and candles sit as in the test. From the start on
    every candle stays: a stop can be hit on a weekend."""
    from bots.tradegenome_sentinel.marks import indicators
    from bots.tradegenome_sentinel.strategies import ir_eval
    hours = ir_eval.hours_of(ir)
    return [[t, *(float(v) for v in minutes[t])] for t in keys if frm <= t <= to and (t >= conf_ms or indicators.candle_kept(t, 1, hours))]


def preview_legs(ir: dict, rows: list[dict], minutes: dict, mk: str, chain=None) -> dict:
    """A rule with option legs (multi-leg plan M3): the chart's moments priced on the stored chain, money in rupees after
    charges; examples carry their legs beside the chart story."""
    from bots.tradegenome_sentinel.options import position
    from bots.tradegenome_sentinel.strategies import ir_eval
    priced = position.price_rows(ir, rows, chain or position.chain_for(ir))
    s = position.summary(priced)
    out = {"ok": True, "market": mk, "days": DAYS, "setups": len(priced), "wins": s["wins"], "net_r": None, "money": s,
           "examples": []}
    if not priced:
        return out
    listed = getattr(chain, "expiries", None)
    done = [x for x in priced if x["position"].get("status") in ("win", "loss")]
    keys = sorted(minutes)
    for x in pick([{**x, "status": x["position"]["status"]} for x in done]) if done else priced[-1:]:
        st = ir_eval.story(ir, minutes, int(x["conf_ms"]), kind="builder", key=ir.get("key", ""), expiries=listed)
        if st is None:
            continue
        frm = int(st["frame"]["from_ms"]) - LEAD_MS
        to = min(int(st["frame"]["to_ms"]) + TAIL_MS, frm + MAX_SPAN_MS)
        p = x["position"]
        out["examples"].append({"label": {"win": "Winner", "loss": "Loser"}.get(p.get("status"), "Example"), "side": x["side"],
                                "net_inr": p.get("net_inr"), "legs": p.get("legs"), "why": p.get("why") or None,
                                "entry_ms": x["entry_ms"], "exit_kind": p.get("exit_kind"), "tf_ms": st.get("tf_ms"), "story": st,
                                "bars": story_bars(ir, minutes, keys, frm, to, int(x["conf_ms"]))})
    return out


def preview(ir: dict, now_ms: int | None = None, minutes_of=None, chain=None) -> dict:
    """The builder's look at a rule: setups and examples of the DAYS before the sealed exam days (split-rule-1, the owner's
    standing rule of 1 Jan 2027: the out-of-sample days stay unseen while a rule is built). Option-leg rules keep the newest
    days: their chain prices only exist for recent weeks."""
    from bots.tradegenome_sentinel.strategies import bench, exam_guard, ir_eval
    opts = (ir.get("position") or {}).get("instrument") == "options"
    if now_ms is None:
        now_ms = int(time.time() * 1000) if opts else exam_guard.window()[0]
    bad = ir_eval.coverage(ir, positions=opts)
    if bad:
        return {"ok": False, "why": "This rule uses a piece the chart can't run yet: " + "; ".join(bad)}
    mk = ir_eval.market_of(ir)
    since = now_ms - DAYS * DAY_MS
    minutes = (minutes_of or bench.load_minutes)(mk, since - (ir_eval.warm_days(ir) + 1) * DAY_MS, now_ms)
    if not minutes:
        return {"ok": False, "why": f"No {mk} candles in the last {DAYS} days."}
    if opts:
        from bots.tradegenome_sentinel.options import position
        chain = chain or position.chain_for(ir)
    rows = ir_eval.past_ir(ir, minutes, since_ms=since, positions=opts, expiries=getattr(chain, "expiries", None) if opts else None)["setups"]
    if opts:
        return preview_legs(ir, rows, minutes, mk, chain)
    trades = bench.priced(rows, mk, minutes=minutes, ir=ir)
    out = {"ok": True, "market": mk, "days": DAYS, "before_exam": not opts, "setups": len(trades), "wins": sum(t["status"] == "win" for t in trades),
           "net_r": round(sum(t["r"] for t in trades), 2), "examples": []}
    if not trades:
        out.update(furthest(ir, minutes, since))
        return out
    keys = sorted(minutes)
    for x in pick(trades):
        st = ir_eval.story(ir, minutes, int(x["conf_ms"]), kind="builder", key=ir.get("key", ""))
        if st is None:
            continue
        frm = int(st["frame"]["from_ms"]) - LEAD_MS
        to = min(int(st["frame"]["to_ms"]) + TAIL_MS, frm + MAX_SPAN_MS)
        bars = story_bars(ir, minutes, keys, frm, to, int(x["conf_ms"]))
        out["examples"].append({"label": "Winner" if x["status"] == "win" else "Loser", "side": x["side"], "r": x["r"],
                                "entry_ms": x["entry_ms"], "exit_kind": x.get("exit_kind"), "tf_ms": st.get("tf_ms"),
                                "story": st, "bars": bars})
    return out


MARGINS_KEEP_S = 30 * 86_400
STORY = "builder:story:"
STORY_KEEP_S = 86_400
STORY_MAX_DAYS = 45  # a story reads at most this far past its signal (an options trade held to a far expiry), or as long as the rule may stay open


def why_of(st: dict, minutes: dict) -> dict | None:
    """Why an ended trade of a chart rule hit its SL or TP, for its Story: the chart's own helper (viewer/story_why.py) on the
    minutes already read here, and what price did after a stop. Never fails the story."""
    from bots.tradegenome_sentinel.alerts import newsbr
    from bots.tradegenome_sentinel.viewer import story_why
    try:
        p = story_why.parts(st)
        if p is None or st.get("play"):
            return None
        last = max(minutes)
        m1 = {ms: {"h": float(v[1]), "l": float(v[2])} for ms, v in minutes.items() if p["t0"] - 60_000 <= ms <= p["t1"] + story_why.AFTER_MS}
        tp = next((float(x["price"]) for x in st["levels"] if x["kind"] == "tp"), None)
        return story_why.why_end(st, m1, newsbr.events(), newsbr.TYPES, after=story_why.after_line(p, m1, tp, last))
    except Exception as e:  # noqa: BLE001 - told without its "why" rather than not at all
        print(f"story why: {type(e).__name__}: {e}", flush=True)
        return None


def story(version: int, conf_ms: int, market: str | None = None, now_ms: int | None = None, minutes_of=None, load=None,
          words: dict | None = None, front=None, record: dict | None = None) -> dict:
    """One trade of a saved rule version, told as the Story view tells it, with its candles (the lab trade page's shape).
    record: Sentinel's paper record of this trade, once closed: its own fills and result are told (legs_play.adopt)."""
    from bots.tradegenome_sentinel.strategies import bench, ir_eval
    now_ms = now_ms or int(time.time() * 1000)
    try:
        ir = (load or ir_eval.load)(version)["ir"]
    except SystemExit:
        return {"ok": False, "why": "That rule version is not on this machine yet."}
    if market:
        ir = {**ir, "market": market}
    mk = ir_eval.market_of(ir)
    lo = conf_ms - (ir_eval.warm_days(ir) + 2) * DAY_MS
    clock = time.perf_counter()
    took = {"minutes_s": 0.0, "story_s": 0.0, "contract_s": 0.0}  # speed rule: measure before changing (T40 cold open 12.8 s)
    most = max(STORY_MAX_DAYS, -(-(ir_eval.open_minutes(ir) or 0) // 1440) + 5)
    hi = min(conf_ms + (STORY_MAX_DAYS if ir_eval.long_trade(ir) else 4) * DAY_MS, now_ms)  # most trades end inside 4 days; a held one is read once, to its end
    minutes = (minutes_of or bench.load_minutes)(mk, lo, hi)
    took["minutes_s"] += time.perf_counter() - clock
    if not minutes:
        return {"ok": False, "why": f"No {mk} candles stored around that trade."}
    price = expiries = None
    if (ir.get("position") or {}).get("instrument") == "options":
        from bots.tradegenome_sentinel.options import position

        from bots.tradegenome_sentinel.strategies import legs_play

        def price(x, ir=ir):
            ch = position.chain_for(ir)
            try:
                return legs_play.adopt(position.thin(position.run(ir.get("position") or {}, x, ch, path=True)),
                                       record if record and int(record.get("conf_ms") or 0) == int(x.get("conf_ms") or -1) else None)
            finally:
                ch.conn.close()

        def expiries(day, ir=ir):
            ch = position.chain_for(ir)
            try:
                return ch.expiries(day)
            finally:
                ch.conn.close()
    while True:  # a trade held past the read (over a weekend, days on end): read on to its exit
        clock = time.perf_counter()
        st = ir_eval.story(ir, minutes, int(conf_ms), kind="builder", key=f"v{version}|{conf_ms}", price=price, words=words, expiries=expiries)
        took["story_s"] += time.perf_counter() - clock
        if st is None:
            return {"ok": False, "why": "No trade of this rule has its signal candle there."}
        ended = any(x.get("step") == "Result" for x in st["steps"])
        if ended and int(st["frame"]["to_ms"]) + TAIL_MS <= max(minutes) or hi >= now_ms or hi - conf_ms >= most * DAY_MS:
            break
        hi = min(max(hi, int(st["frame"]["to_ms"]) + TAIL_MS) + 7 * DAY_MS, now_ms, conf_ms + most * DAY_MS)
        clock = time.perf_counter()
        minutes = (minutes_of or bench.load_minutes)(mk, lo, hi)
        took["minutes_s"] += time.perf_counter() - clock
    why = why_of(st, minutes)
    if why:
        st["why_end"] = why
    frm = int(st["frame"]["from_ms"]) - LEAD_MS
    to = int(st["frame"]["to_ms"]) + TAIL_MS  # the whole trade to a little after its exit, weekends included
    out = {"ok": True, "market": mk, "tf_ms": st.get("tf_ms"), "story": st, "engine": ir_eval.ENGINE_VERSION,
           "bars": story_bars(ir, minutes, sorted(minutes), frm, to, int(conf_ms))}
    if price is not None:  # a legs trade is a day's story (mockup 121): the chart opens on the rule's own timeframe, not the 1M start candle
        own = ir_eval.TF_MIN.get(str(ir.get("tf") or "").lower())
        if own:
            st["tf_ms"] = out["tf_ms"] = own * 60_000
            st["tf"] = ir_eval._tf_name(own)
            for x in st.get("steps") or []:
                x["tf"] = st["tf"]
    und = bench.front_future(mk)
    if und is not None:  # mockup 121: the chart is a contract; a roll inside the trade is said in words, never drawn
        clock = time.perf_counter()
        out.update(contract_of(und, int(st["frame"]["from_ms"]), int(st["frame"]["to_ms"]), front))
        took["contract_s"] += time.perf_counter() - clock
        if out.get("roll"):
            st["note"] = (st.get("note") + " " if st.get("note") else "") + out["roll"] + "."
    out["took"] = {k: round(v, 2) for k, v in took.items()}
    return out


def contract_of(und: dict, a_ms: int, b_ms: int, front=None) -> dict:
    """{"contract": "CRUDEOIL Oct future", "roll": "Chart moves to the Nov future on 13 Oct" or None} for an MCX story:
    the front-month future the chart shows at the trade's start, and the roll if a later contract takes over before its
    end (options/series.windows: 00:00 IST of expiry − roll_days)."""
    from datetime import timedelta

    from bots.tradegenome_sentinel.options import series
    if front is None:
        from bots.tradegenome_sentinel.store import db
        conn = db.connect()
        try:
            return contract_of(und, a_ms, b_ms, lambda ms: series.front_at(conn, und, ms))
        finally:
            conn.close()
    x, y = front(a_ms), front(b_ms)
    if x is None:
        return {"contract": f"{und['chain']} front future", "roll": None}
    out = {"contract": f"{und['chain']} {x[1]:%b} future", "roll": None}
    if y is not None and y[0] != x[0]:
        day = x[1] - timedelta(days=int(und.get("roll_days_before_expiry") or 0))
        out["roll"] = f"Chart moves to the {y[1]:%b} future on {day:%-d %b}"
    return out


def story_key(version, conf_ms, market) -> str:
    from bots.tradegenome_sentinel.strategies import ir_eval
    return f"{STORY}{int(version)}:{int(conf_ms)}:{market or ''}:{ir_eval.ENGINE_VERSION}.{ir_eval.STORY_VERSION}"


def _est(q: dict | None, f: float, k: float, t: float, call: bool) -> dict | None:
    """A chain quote with its estimated volatility and delta (owner 20 Dec 2026: "show delta iv" in the chain pop-up),
    from THE one calculator (options/pricing.py); None when the quote has no price."""
    from bots.tradegenome_sentinel.options import pricing
    if not q:
        return q
    m = pricing.mid(q)
    iv = pricing.implied(f, k, t, m, call) if m else None
    return {**q, "iv": round(iv, 4) if iv else None, "delta": round(pricing.delta(f, k, t, iv, call), 3) if iv else None}


def legs(ir: dict, now_ms: int | None = None, chain=None) -> dict:
    """The rule's option legs on the newest stored chain (multi-leg plan M2, mockup 119 cockpit): each leg's strike,
    expiry, premium and estimated volatility as the libraries pick them now (for an up signal, and a down one when a
    leg follows the signal), the chain around ATM for the pick-a-price pop-up, and the open + close charges. The page
    draws the payoff and the what-if sliders from this with resources/js/option-payoff.js (no maths in Laravel)."""
    from datetime import date
    from bots.tradegenome_sentinel.options import catalog, history, margin, pricing, position
    now_ms = now_ms or int(time.time() * 1000)
    pos = ir.get("position") or {}
    bad = catalog.errors(pos, ir.get("market"))
    if bad:
        return {"ok": False, "why": "; ".join(bad)}
    und = catalog.underlying(pos["underlying"])
    src = chain or position.chain_for({**ir, "position": {**pos, "prices": "intraday"}})
    at = src.latest_ms(now_ms)
    if at is None:
        return {"ok": False, "why": f"No stored {und['name']} chain yet."}
    venue = und.get("venue", "nse")
    z = catalog.size(und, pos.get("size"))
    out = {"ok": True, "at_ms": at, "underlying": und["name"], "step": und["strike_step"], "lot": catalog.per_point(und, pos.get("size")),
           "size": z["id"], "size_name": z["name"], "lot_words": z.get("lot_words") or "", "price_unit": und.get("price_unit")}
    follows = any(lg.get("kind") in ("signal", "signal_opposite") for lg in pos.get("legs") or [])
    for name, sg in (("up", 1), ("down", -1)) if follows else (("up", 1),):
        got, why = position.open_legs(pos, at, sg, src, ref="expiry_future")
        if got is None:
            return {"ok": False, "why": why}
        for lg in got:
            lg["days"] = round(max(history.expiry_ms(date.fromisoformat(lg["expiry"]), venue) - at, 0) / 86_400_000, 3)
            lg["charges_inr"] = round(position._charges({**lg, "exit": lg["entry"]}, und, None), 2)
        out[name] = got
    first = out["up"][0]
    snap = src.snapshot(at, date.fromisoformat(first["expiry"]))
    # the page is drawn around the price these options settle on (owner 25 Dec 2026, MCX natgas: the stored future is
    # the front month, 28 points from the January future the January options settle on)
    spot, spot_from = position.expiry_price(und, snap, date.fromisoformat(first["expiry"]), max(first["days"], 0.01) / 365, src)
    spot = spot or snap.future
    step = catalog.step(und, snap.chain, spot)
    out["step"] = step
    atm = round(spot / step) * step
    ks = sorted(k for k in snap.chain if abs(k - atm) <= 12 * step)
    t_atm = max(first["days"], 0.01) / 365
    q_atm = (snap.chain.get(atm) or {}).get("CE")
    m_atm = pricing.mid(q_atm) if q_atm else None
    out["future"] = snap.future  # the market views' price strip (owner 20 Dec 2026)
    out["atm_iv"] = pricing.implied(spot, atm, t_atm, m_atm, True) if m_atm else None
    # each option leg's volatility read at the price the page draws around (spot), from its own mid quote, so "Today"
    # passes through about ₹0 at today's price (owner 25 Dec 2026, MCX natgas: legs read at the chain's parity forward
    # drew Today at about +₹13,000 there); the ATM estimate where a quote gives none
    for name in ("up", "down"):
        for lg in out.get(name) or []:
            if lg["kind"] == "FUT":
                continue
            sn = snap if lg["expiry"] == first["expiry"] else src.snapshot(at, date.fromisoformat(lg["expiry"]))
            q = ((sn.chain if sn else {}).get(lg["strike"]) or {}).get(lg["kind"])
            m = (pricing.mid(q) if q else None) or lg["entry"]
            lg["iv"] = pricing.implied(spot, lg["strike"], max(lg["days"], 0.01) / 365, m, lg["kind"] == "CE") or out["atm_iv"] or lg.get("iv")
    out.update({"spot": spot, "spot_from": spot_from, "atm": atm, "chain_expiry": first["expiry"], "chain_expiry_rule": (pos["legs"][0].get("expiry") or {}),
                "chain": [{"k": k, "n": int(round((k - atm) / step)), "CE": _est(snap.chain[k].get("CE"), spot, k, t_atm, True),
                           "PE": _est(snap.chain[k].get("PE"), spot, k, t_atm, False)} for k in ks]})
    out["chains"] = _chains(und, src, at)
    out["margin"] = {name: margin.of(out[name], spot, und["id"], pos.get("size"), getattr(src, "conn", None))
                     for name in ("up", "down") if out.get(name)}
    return out


def _chains(und: dict, src, at: int) -> list[dict]:
    """The chain of every expiry a leg's rule can pick today (owner 21 Dec 2026: "bring expiry selection on option chain,
    buy / sell from multiple expiry"): one tab each, labelled by its rule (this week, next month …), rows around that
    expiry's own ATM with IV, delta and OI. Each B / S becomes a leg with that expiry RULE, so it works on any day."""
    from datetime import date
    from bots.tradegenome_sentinel.options import catalog, expiries, history, position
    day = history.ist_day(at)
    listed = src.expiries(day)
    seen, out = set(), []
    for er in catalog.rules()["expiries"]:
        if er.get("status") != "built" or er["id"] not in und.get("expiry_kinds", []):
            continue
        for n in range(len(er.get("words") or [])):
            exp = expiries.resolve({"rule": er["id"], "n": n}, listed, day)
            if exp is None or exp in seen:
                continue
            snap = src.snapshot(at, exp)
            if snap is None or not snap.chain:
                continue
            seen.add(exp)
            t = max(history.expiry_ms(exp, und.get("venue", "nse")) - at, 60_000) / (365 * 86_400_000)
            f = position._atm_price(und, snap, t, exp, src, "expiry_future")
            if not f:
                continue
            step = catalog.step(und, snap.chain, f)
            atm = round(f / step) * step
            ks = sorted(k for k in snap.chain if abs(k - atm) <= 12 * step)
            out.append({"rule": {"rule": er["id"], "n": n}, "words": catalog.expiry_words({"rule": er["id"], "n": n}), "expiry": exp.isoformat(),
                        "days": round(t * 365, 3), "future": snap.future, "atm": atm,
                        "rows": [{"k": k, "n": int(round((k - atm) / step)), "CE": _est(snap.chain[k].get("CE"), f, k, t, True),
                                  "PE": _est(snap.chain[k].get("PE"), f, k, t, False)} for k in ks]})
    return sorted(out, key=lambda c: c["expiry"])[:8]


# ---- the loop ----------------------------------------------------------------------------------------------------------

def answer(r, pfx: str, job_id: str, body: dict) -> None:
    r.set(pfx + RESULT + job_id, json.dumps(body, ensure_ascii=False, default=str), ex=KEEP_S)


def take(r, pfx: str, first: dict) -> list[dict]:
    """The waiting jobs, with each person's older previews answered 'superseded' (the newest wins)."""
    jobs = [first]
    while (raw := r.lpop(pfx + JOBS)) is not None:
        try:
            jobs.append(json.loads(raw))
        except ValueError:
            continue
    newest: dict = {}
    for j in jobs:
        if j.get("kind") in ("preview", "legs"):
            newest[(j.get("kind"), j.get("user"))] = j
    keep = []
    for j in jobs:
        if j.get("kind") in ("preview", "legs") and newest.get((j.get("kind"), j.get("user"))) is not j:
            answer(r, pfx, str(j.get("id")), {"ok": False, "superseded": True})
        else:
            keep.append(j)
    return sorted(keep, key=lambda j: j.get("kind") != "story")  # a trade story is one trade: it never waits behind a preview


def video_start(r, pfx: str, j: dict) -> None:
    url = str(j.get("url") or "")
    from bots.tradegenome_sentinel.publiclab import publish
    p = subprocess.Popen([sys.executable, "-m", "bots.tradegenome_sentinel.publiclab", "draft", url], cwd=str(publish.REPO),
                         stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, text=True)
    VIDEOS[str(j["id"])] = p
    answer(r, pfx, str(j["id"]), {"ok": None, "status": "reading"})


def video_check(r, pfx: str) -> None:
    for jid, p in list(VIDEOS.items()):
        if p.poll() is None:
            continue
        del VIDEOS[jid]
        try:
            res = json.loads(p.stdout.read() or "{}")
        except ValueError:
            res = {"ok": False, "why": "the drafting stopped without an answer"}
        answer(r, pfx, jid, {"ok": bool(res.get("ok") and res.get("draft_id")), "draft_id": res.get("draft_id"),
                             "status": res.get("status"), "why": res.get("why") or res.get("error")})


def handle(r, pfx: str, j: dict) -> None:
    jid = str(j.get("id"))
    if j.get("kind") == "video":
        video_start(r, pfx, j)
        return
    if j.get("kind") == "factory":  # SB-4 P3: test a draft's reading set again (its own low-priority process)
        from bots.tradegenome_sentinel.publiclab import factory
        factory.start(int(j.get("draft_id") or 0))
        answer(r, pfx, jid, {"ok": True, "status": "testing"})
        return
    if j.get("kind") == "margins":  # a test made before trades carried their margin: each trade's legs → ₹ needed (options/margin.py)
        from bots.tradegenome_sentinel.options import margin
        try:
            body = {"ok": True, "margins": [margin.at_entry(x or [], str(j.get("underlying") or "")) for x in j.get("trades") or []]}
            if j.get("keep"):
                r.set(pfx + str(j["keep"]), json.dumps(body), ex=MARGINS_KEEP_S)
        except Exception as e:  # noqa: BLE001 - the page says why, the job goes on
            body = {"ok": False, "why": f"{type(e).__name__}: {e}"[:300]}
        answer(r, pfx, jid, body)
        return
    t0 = time.time()
    if j.get("kind") == "story":
        try:
            body = story(int(j["version"]), int(j["conf_ms"]), j.get("market") or None, words=j.get("words") or None)
        except Exception as e:  # noqa: BLE001 - the page says why, the job goes on
            body = {"ok": False, "why": f"{type(e).__name__}: {e}"[:300]}
        if body.get("ok"):
            r.set(pfx + story_key(j["version"], j["conf_ms"], j.get("market")), json.dumps(body, separators=(",", ":"), default=str), ex=STORY_KEEP_S)
        body["ms"] = int((time.time() - t0) * 1000)
        answer(r, pfx, jid, body)
        print(time.strftime("%H:%M:%S"), f"story v{j.get('version')} {j.get('conf_ms')}: {'ok' if body.get('ok') else body.get('why')} in {body['ms']} ms {body.get('took') or ''}", flush=True)
        return
    try:
        body = legs(j["ir"]) if j.get("kind") == "legs" else preview(j["ir"])
    except Exception as e:  # noqa: BLE001 - the page says why, the job goes on
        body = {"ok": False, "why": f"{type(e).__name__}: {e}"[:300]}
    body["ms"] = int((time.time() - t0) * 1000)
    answer(r, pfx, jid, body)
    print(time.strftime("%H:%M:%S"), f"preview {jid}: {body.get('setups')} setups in {body['ms']} ms", flush=True)


def run() -> None:
    import os
    os.nice(10)  # below the charts and the alerts (speed rule)
    r, pfx = connect()
    print(time.strftime("%H:%M:%S"), f"builder job listening on {pfx}{JOBS}", flush=True)
    while True:
        try:
            got = r.blpop(pfx + JOBS, timeout=2)
            video_check(r, pfx)
            if got is None:
                continue
            for j in take(r, pfx, json.loads(got[1])):
                handle(r, pfx, j)
        except Exception as e:  # noqa: BLE001 - Redis away for a moment: wait and go on
            print(f"builder: {type(e).__name__}: {e}"[:300], file=sys.stderr, flush=True)
            time.sleep(5)


if __name__ == "__main__":
    run()
