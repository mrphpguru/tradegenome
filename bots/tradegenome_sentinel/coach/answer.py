"""One market's coach answer, everything the cockpit card shows (82_DECISION_COACH_C1_PLAN.md §1, §6). Pure: the
caller (the viewer's /api/coach, later Telegram) gathers the inputs; nothing here reads, writes or orders.

  {"market", "rules_version", "day": [...], "self": [...], "half_risk", "cards": [card per setup], "none": verdict | None}
  card = {"setup", "verdict", "beats", "plan", "size"}

Only setups from the strategies the trader allows on this market are shown. A ready setup is sized; a forming one
shows what would make it ready; an open one shows its plan steps.
"""
from __future__ import annotations

from bots.tradegenome_sentinel.coach import beats as cb
from bots.tradegenome_sentinel.coach import plan as cp
from bots.tradegenome_sentinel.coach import rules as cr
from bots.tradegenome_sentinel.coach import size as cs


def build(*, market: str, rules_doc: dict, setups: list, ctx: dict, replay: dict | None = None, sizing: dict | None = None) -> dict:
    """rules_doc: coach.rules.load(); setups: coach.setups.current(...); ctx: the beats' facts (see beats.py);
    sizing: {wallets, rate, exchange, positions} for coach.size (None: no size, e.g. the balances are not read yet)."""
    rules = cr.for_market(rules_doc["rules"], market)
    day = cb.day_beat(ctx, rules)
    risk_money = None
    if sizing and sizing.get("wallets", {}).get(rules["wallet"]):
        from decimal import Decimal
        risk_money = Decimal(sizing["wallets"][rules["wallet"]]["balance"]) * Decimal(rules["risk_pct"]) / 100
    me, half = cb.self_beat(ctx | {"risk_money": risk_money}, rules)
    allowed = [s for s in setups if s.engine in rules["allowed"]]
    cards = []
    for s in allowed:
        plan = cp.plan_for(s, rules, replay)
        size = None
        if s.stage == "ready" and sizing and s.entry and s.stop:
            size = cs.size(market=market, side=s.side, entry=s.entry, stop=s.stop, rules=rules, wallets=sizing.get("wallets") or {},
                           rate=sizing.get("rate"), exchange=sizing.get("exchange") or {}, positions=sizing.get("positions") or [],
                           groups=rules_doc["rules"]["groups"], plan_kind=plan["kind"], half_risk=half).to_json()
        bts = cb.setup_beats(ctx, rules, s, plan, size)
        cards.append({"setup": s.to_json(), "verdict": cb.verdict(s, day + me + bts), "beats": bts, "plan": plan, "size": size})
    hidden = sorted({s.engine for s in setups if s.engine not in rules["allowed"]})
    return {"market": market, "rules_version": rules_doc["version"], "now_ms": ctx.get("now_ms"), "day": day, "self": me,
            "half_risk": half, "cards": cards, "none": None if cards else cb.verdict(None, day + me),
            "not_allowed": hidden, "wallet": rules["wallet"], "risk_pct": rules["risk_pct"],
            "risk_money": None if risk_money is None else str(round(risk_money, 2))}
