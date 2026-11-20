"""The five beats and the verdict (79_TRADING_VIEW_DECISION_COACH_PLAN.md §3, 82_DECISION_COACH_C1_PLAN.md §6). Pure.

DAY and SELF describe the day and the trader and are the same for every setup on the market; FOCUS, TRUST and
TRIGGER are per setup. Each check is ok, amber (a soft check, or information) or stop (a hard limit the trader switched
on). The verdict, per setup:
  STAND ASIDE  a hard limit fails (the first one, in beat order)
  WAIT         the setup is forming: what is missing and the exact "ready if …"
  READY        the setup is ready and no hard limit fails
  OPEN         the trade is open: its plan steps (no verdict to take)
Words describe the trader's rules and the strategy's steps only; never buy / sell / should / will.
"""
from __future__ import annotations

from decimal import Decimal

OK, AMBER, STOP, WAIT = "ok", "amber", "stop", "wait"
VOTE_WORD = {"bull": "up", "bear": "down", None: "not trending"}


def _lim(rules: dict, key: str) -> dict:
    return rules["limits"].get(key) or {"on": False, "hard": False}


RANK = {OK: 0, WAIT: 1, AMBER: 2, STOP: 3}


def _worst(*sts: str) -> str:
    return max(sts, key=RANK.get)


def _check(rules: dict, key: str, failed: bool) -> str:
    """ok when the check passes or is off; stop when it fails and is hard; amber when it fails and is soft."""
    L = _lim(rules, key)
    if not failed or not L.get("on"):
        return OK
    return STOP if L.get("hard") else AMBER


def day_beat(ctx: dict, rules: dict) -> list[dict]:
    """ctx: bias {"15M": vote, "1H": vote}; session {name, left_s}; atr_ratio; news {name, at_ms} | None; feed_stale;
    now_ms."""
    out = []
    b = ctx.get("bias") or {}
    out.append({"beat": "DAY", "status": OK, "text": f"15M {VOTE_WORD.get(b.get('15M'))} · 1H {VOTE_WORD.get(b.get('1H'))}", "source": "bias panel (regime-0.3)"})
    s = ctx.get("session")
    if s:
        out.append({"beat": "DAY", "status": OK, "text": f"{s['name']}" + (f" · {s['left_s'] // 3600}h{(s['left_s'] % 3600) // 60:02d} left" if s.get("left_s") else ""), "source": "session catalog"})
    ratio = ctx.get("atr_ratio")
    band = rules["atr_band"]
    if ratio is not None:
        out_of = ratio < Decimal(band["low"]) or ratio > Decimal(band["high"])
        out.append({"beat": "DAY", "status": AMBER if out_of else OK,
                    "text": f"ATR(15M) {ratio:.1f}× its 20-day median" + (" (outside your normal band)" if out_of else " (normal)"), "source": "15M candles"})
    n = ctx.get("news")
    L = _lim(rules, "news_min")
    if n and L.get("on"):
        mins = (n["at_ms"] - ctx["now_ms"]) / 60_000
        inside = abs(mins) <= float(L["value"])
        st = _check(rules, "news_min", inside)
        span = lambda m: f"{round(m)} min" if m < 120 else f"{int(m // 60)}h{int(m % 60):02d}"
        when = f"in {span(mins)}" if mins >= 0 else f"{span(-mins)} ago"
        out.append({"beat": "DAY", "status": st, "text": f"{n['name']} {when}" + (f" (your news rule: ±{L['value']} min)" if inside else ""),
                    "source": "news calendar", "limit": "news_min" if inside else None})
    else:
        out.append({"beat": "DAY", "status": OK, "text": "no high-impact news within your window", "source": "news calendar"})
    if ctx.get("feed_stale"):
        out.append({"beat": "DAY", "status": STOP, "text": "the price feed is behind: levels may be out of date", "source": "recorder", "limit": "feed"})
    return out


def self_beat(ctx: dict, rules: dict) -> tuple[list[dict], bool]:
    """ctx["day"]: {trades, r, money, losses_in_row, last_loss_ms}; ctx["week_r"], ctx["month_pct"]; ctx["risk_money"]
    (the per-trade risk in money, for the money daily stop). Returns (checks, half_risk)."""
    d = ctx.get("day") or {}
    out, half = [], False
    trades = d.get("trades", 0)
    L = _lim(rules, "max_trades")
    full = L.get("on") and trades >= int(Decimal(L["value"]))
    out.append({"beat": "SELF", "status": _check(rules, "max_trades", bool(full)),
                "text": f"today {trades} trade{'' if trades == 1 else 's'}" + (f" of {L['value']}" if L.get("on") else ""), "source": "journal", "limit": "max_trades" if full else None})
    r, money = d.get("r"), d.get("money")
    Ls, Lm = _lim(rules, "daily_stop_r"), _lim(rules, "daily_stop_money_x")
    stop_r = Ls.get("on") and r is not None and Decimal(str(r)) <= Decimal(Ls["value"])
    cap_money = (Decimal(str(ctx["risk_money"])) * Decimal(Lm["value"])) if Lm.get("on") and ctx.get("risk_money") else None
    stop_m = cap_money is not None and money is not None and Decimal(str(money)) <= -cap_money
    txt = "today " + (f"{Decimal(str(r)):+.1f}R" if r is not None else "R not known") + (f" · {Decimal(str(money)):+,.0f}" if money is not None else "")
    st = _worst(_check(rules, "daily_stop_r", bool(stop_r)), _check(rules, "daily_stop_money_x", bool(stop_m)))
    out.append({"beat": "SELF", "status": st, "text": txt + (" (your daily stop is reached)" if stop_r or stop_m else ""), "source": "journal",
                "limit": "daily_stop" if stop_r or stop_m else None})
    lr = d.get("losses_in_row", 0)
    Lc, Lmin = _lim(rules, "cooloff_losses"), _lim(rules, "cooloff_min")
    cool = (Lc.get("on") and lr >= int(Decimal(Lc["value"])) and d.get("last_loss_ms")
            and ctx["now_ms"] - d["last_loss_ms"] < float(Lmin.get("value", "15")) * 60_000)
    if cool:
        left = round((d["last_loss_ms"] + float(Lmin["value"]) * 60_000 - ctx["now_ms"]) / 60_000)
        out.append({"beat": "SELF", "status": _check(rules, "cooloff_losses", True), "text": f"{lr} losses in a row: cool-off, {left} min left",
                    "source": "journal", "limit": "cooloff"})
    else:
        out.append({"beat": "SELF", "status": OK, "text": f"{lr} loss{'' if lr == 1 else 'es'} in a row", "source": "journal"})
    br = rules["brakes"]
    if br["losses_in_row"]["on"] and lr >= int(Decimal(br["losses_in_row"]["count"])):
        half = True
        out.append({"beat": "SELF", "status": AMBER, "text": f"brake: {lr} losses in a row, the next {br['losses_in_row']['half_next']} trades at half risk", "source": "your brakes"})
    if br["week_r"]["on"] and ctx.get("week_r") is not None and Decimal(str(ctx["week_r"])) <= Decimal(br["week_r"]["value"]):
        half = True
        out.append({"beat": "SELF", "status": AMBER, "text": f"brake: the week is at {Decimal(str(ctx['week_r'])):+.1f}R, half risk this week", "source": "your brakes"})
    if br["month_pct"]["on"] and ctx.get("month_pct") is not None and Decimal(str(ctx["month_pct"])) <= Decimal(br["month_pct"]["value"]):
        mb = ctx.get("month_base")
        of = (f"of the month's capital ₹{Decimal(mb['base']):,.0f} (the 1st + brought in)" if mb else "of the account")
        out.append({"beat": "SELF", "status": STOP, "text": f"brake: the month is at {Decimal(str(ctx['month_pct'])):+.1f} % {of}: stand aside, review first",
                    "source": "your brakes", "limit": "month_brake"})
    return out, half


def setup_beats(ctx: dict, rules: dict, setup, plan: dict, size: dict | None) -> list[dict]:
    """FOCUS, TRUST and TRIGGER for one setup. ctx: bias, liquidity {"above": [...], "below": [...]} each {price, name},
    atr15, price (the newest price)."""
    out = []
    vote = (ctx.get("bias") or {}).get("15M")
    against = (setup.side == "long" and vote == "bear") or (setup.side == "short" and vote == "bull")
    if against:
        st = AMBER if rules["counter_trend"] == "warn" else _check(rules, "against_15m", True)
        out.append({"beat": "FOCUS", "status": st, "text": f"{'buy' if setup.side == 'long' else 'sell'} side against the 15M ({VOTE_WORD[vote]})",
                    "source": "bias panel", "limit": "against_15m"})
    else:
        out.append({"beat": "FOCUS", "status": OK, "text": f"{'buy' if setup.side == 'long' else 'sell'} side · 15M {VOTE_WORD.get(vote)}", "source": "bias panel"})
    liq = (ctx.get("liquidity") or {}).get("above" if setup.side == "long" else "below") or []
    atr = ctx.get("atr15")
    ref = Decimal(setup.entry) if setup.entry else (Decimal(str(ctx["price"])) if ctx.get("price") is not None else None)
    if liq and ref is not None:
        nxt = liq[0]
        room = abs(Decimal(str(nxt["price"])) - ref)
        in_atr = room / Decimal(str(atr)) if atr else None
        short_room = in_atr is not None and in_atr < Decimal("1.5")
        out.append({"beat": "FOCUS", "status": AMBER if short_room else OK,
                    "text": f"next liquidity {'above' if setup.side == 'long' else 'below'}: {nxt['name']} {nxt['price']}" + (f" ({in_atr:.1f} ATR)" if in_atr is not None else ""),
                    "source": "liquidity facts"})
    steps = " · ".join(("✓ " if s["done"] else "… ") + s["text"] for s in setup.steps)
    out.append({"beat": "TRUST", "status": OK if setup.stage != "forming" else WAIT, "text": steps, "source": f"{setup.to_json()['name']}'s own steps"})
    if setup.stage == "open":
        out.append({"beat": "TRIGGER", "status": OK, "text": f"in the trade · {plan['name']}", "source": plan["source"]})
        return out
    if setup.stage == "forming":
        out.append({"beat": "TRIGGER", "status": WAIT, "text": f"ready if {setup.ready_if}" if setup.ready_if else "not ready yet", "source": "strategy"})
        return out
    if plan.get("rr") is not None and plan["rr_kind"] == "liquidity":
        L = _lim(rules, "rr_min")
        low = Decimal(plan["rr"]) < Decimal(L.get("value", "0"))
        out.append({"beat": "TRIGGER", "status": _check(rules, "rr_min", low), "text": f"R:R {plan['rr']}" + (f" (under your {L['value']})" if low else ""),
                    "source": "strategy levels", "limit": "rr_min" if low else None})
    elif plan.get("rr") is not None:
        out.append({"beat": "TRIGGER", "status": AMBER if Decimal(plan["rr"]) < Decimal("1.5") else OK,
                    "text": f"R:R {plan['rr']} · {plan['rr_kind']} (the strategy's tested exit)", "source": "strategy levels"})
    if plan.get("risk_pts") and atr:
        wide = Decimal(plan["risk_pts"]) / Decimal(str(atr))
        L = _lim(rules, "stop_wide_atr")
        is_wide = L.get("on") and wide > Decimal(L["value"])
        out.append({"beat": "TRIGGER", "status": _check(rules, "stop_wide_atr", bool(is_wide)), "text": f"stop {wide:.1f} ATR from the entry" + (f" (wider than your {L['value']})" if is_wide else ""),
                    "source": "strategy levels", "limit": "stop_wide_atr" if is_wide else None})
    if setup.entry and ctx.get("price") is not None and plan.get("risk_pts"):
        past = (Decimal(setup.entry) - Decimal(str(ctx["price"]))) if setup.side == "long" else (Decimal(str(ctx["price"])) - Decimal(setup.entry))
        past_r = -past / Decimal(plan["risk_pts"])  # how far price already moved past the entry in the trade direction
        L = _lim(rules, "chase_r")
        chase = L.get("on") and past_r > Decimal(L["value"])
        if chase:
            out.append({"beat": "TRIGGER", "status": _check(rules, "chase_r", True), "text": f"price already {past_r:.2f}R past the entry", "source": "newest price", "limit": "chase_r"})
    if size is not None:
        if size.get("blocked"):
            out.append({"beat": "TRIGGER", "status": STOP, "text": f"size: {size['blocked']}", "source": "your risk rules", "limit": "size"})
        else:
            out.append({"beat": "TRIGGER", "status": AMBER if size.get("warnings") else OK,
                        "text": f"size {size['qty']} · decided by {size['decided_by']}" + ("" if not size.get("warnings") else " · " + "; ".join(size["warnings"])),
                        "source": "your risk rules"})
    return out


def verdict(setup, checks: list[dict]) -> dict:
    """checks: DAY + SELF + this setup's beats, in beat order."""
    if setup is None:
        stop = next((c for c in checks if c["status"] == STOP), None)
        return {"state": "NONE", "title": "No setup from your allowed strategies",
                "reason": stop["text"] if stop else "the day's facts and your record are below"}
    if setup.stage == "open":
        return {"state": "OPEN", "title": "In the trade", "reason": "the plan's steps are below"}
    stop = next((c for c in checks if c["status"] == STOP), None)
    if stop:
        return {"state": "STAND_ASIDE", "title": "STAND ASIDE: your rule", "reason": stop["text"]}
    if setup.stage == "forming":
        return {"state": "WAIT", "title": f"WAIT: {setup.to_json()['name']} is forming", "reason": f"ready if {setup.ready_if}" if setup.ready_if else "not ready yet"}
    return {"state": "READY", "title": "READY: your rules are met", "reason": "the setup is ready and every hard rule passes. The decision is yours."}
