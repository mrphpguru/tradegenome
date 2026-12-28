"""THE strike rules library (SC-1 R19; config/option_rules.json › strikes): which strike a leg's rule picks from a
chain snapshot. Never a fixed number in a rule, so the same legs work on any day (replay, test, paper).

`chain`: strike → {"CE": quote, "PE": quote} (quote: bid / ask / ltp); `atm_price`: the underlying's price the
underlying library names (future or spot); `step`: its strike step; `t`: years to the leg's expiry; `kind`: the leg's
resolved CE / PE; `follow`: True for legs whose kind follows the signal (n then counts out of the money);
`done`: strikes already picked for earlier legs (for 'from_leg'). Returns the strike, or None when the chain cannot
answer (no price → no trade, never a guessed strike).
"""
from __future__ import annotations

from bots.tradegenome_sentinel.options import pricing


def atm(price: float, step: int) -> float:
    return float(round(price / step) * step)


def _priced(chain: dict, k: float, kind: str) -> bool:
    return pricing.mid((chain.get(k) or {}).get(kind)) is not None


def _quoted(q: dict | None) -> bool:
    return bool(q) and (q.get("bid") or 0) > 0 and (q.get("ask") or 0) > 0


def resolve(rule: dict, chain: dict, atm_price: float, step: int, t: float, kind: str,
            follow: bool = False, done: list[float | None] | None = None, kinds: list[str] | None = None) -> float | None:
    r = rule.get("rule")
    if r == "atm":
        n = int(rule.get("n", 0))
        if follow and kind == "PE":
            n = -n
        k = atm(atm_price, step) + n * step
        return k if _priced(chain, k, kind) else None
    if r == "pct":
        k = atm(atm_price * (1 + float(rule.get("pct", 2)) / 100), step)
        return k if _priced(chain, k, kind) else None
    if r == "premium":
        target = float(rule.get("inr", 50))
        best = None
        quoted = {k for k in chain if _quoted((chain[k] or {}).get(kind))}  # a strike nobody quotes keeps an old last price
        for k in sorted(quoted or chain):
            px = pricing.mid((chain[k] or {}).get(kind))
            if px is not None and (best is None or abs(px - target) < best[0]):
                best = (abs(px - target), k)
        return best[1] if best else None
    if r == "delta":
        target, mult = float(rule.get("delta", 0.3)), int(rule.get("multiple", 0))
        f = pricing.forward(chain, t)
        if f is None:
            return None
        best = None
        for k in sorted(chain):
            if (mult and k % mult) or (kind == "CE" and k <= atm_price) or (kind == "PE" and k >= atm_price):
                continue
            px = pricing.mid((chain[k] or {}).get(kind))
            iv = pricing.implied(f, k, t, px, kind == "CE") if px else None
            if not iv:
                continue
            d = abs(pricing.delta(f, k, t, iv, kind == "CE"))
            if best is None or abs(d - target) < best[0]:
                best = (abs(d - target), k)
        return best[1] if best else None
    if r == "from_leg":
        i = int(rule.get("leg", 1)) - 1
        base = (done or [])[i] if done and i < len(done) else None
        if base is None:
            return None
        ref_kind = (kinds or [kind])[i] if kinds and i < len(kinds) else kind
        pts = float(rule.get("points", 500))
        k = base + pts if ref_kind == "CE" else base - pts
        return k if _priced(chain, k, kind) else None
    return None
