"""The auto job's answer on the strategy's own "↪ Setup ready" message (owner 30 Nov 2026: "I want it this card only").

No second card (doc 99 §7 planned a separate 🤖 READY card; the owner replaced it). The ready message the trade bot
already sent is edited in place: its text as sent, then one block with what Sentinel decided for each One-click wallet
(DRY: the order it would send; nothing is sent). The Left / Took it and Show on chart buttons are rebuilt exactly as
alerts/__main__.fire() built them, so the edit never removes them. When the ready step is the card itself (no earlier
step), the block is stored for the card (alerts/cards.auto_block) and the card is edited: the alert loop's render()
shows it at every later step too.
One-click (owner 30 Nov 2026): each wallet that would trade gets a "▶ Place … (PIN)" button under the block while its
offer is open (auto/offers.py); after your PIN the line says what happened (placed with the SL seen on CoinDCX,
resting, refused and why, expired, cancelled).
"""
from __future__ import annotations

from decimal import Decimal

from bots.tradegenome_sentinel.alerts import cards, notify, store

SIDE = {"long": "BUY", "short": "SELL"}
CCY = {"INR": "₹", "USDT": "$"}


def _num(x) -> str:
    try:
        return format(Decimal(str(x)).normalize(), "f")
    except Exception:  # noqa: BLE001
        return str(x)


def _oid(row: dict) -> str:
    return str(row.get("hash", ""))[:12]


def label(row: dict) -> str:
    o = (row.get("order") or {}).get("order") or {}
    return f"{row['wallet']} · {SIDE.get(row['signal'].get('side'), '?')} {o.get('total_quantity')}"


def line(row: dict, offer: dict | None = None) -> str:
    """One wallet's decision in one line; with an offer, what happened to it. A late decision (doc 109) says so first,
    and its money is from the live price it was sized at."""
    lt = row.get("late")
    if lt:
        try:
            e, p = Decimal(str(row["signal"]["entry"])), Decimal(str(lt["price"]))
            mv = (p - e) if row["signal"].get("side") == "long" else (e - p)
            moved = f"{'+' if mv >= 0 else ''}{_num(mv)} pts ({lt.get('r')} R) from the entry {_num(e)}"
        except Exception:  # noqa: BLE001
            moved = f"{lt.get('r') or '?'} R from the entry"
        head = f"↻ LATE {lt.get('min')} min · price {lt.get('price')} is {moved} · "
        sig = {**row["signal"], **({"entry": lt["price"]} if lt.get("price") else {})}
        return head + _line({**row, "signal": sig}, offer)
    return _line(row, offer)


def late_note(row: dict) -> str:
    """One line for the PIN prompt of a late offer (owner 10 Dec 2026: "just give what we lose and profit now, how much
    the market moved from the entry point")."""
    lt, sig, c = row.get("late") or {}, row["signal"], CCY.get(row["wallet"], "")
    try:
        p, e, sl = Decimal(str(lt["price"])), Decimal(str(sig["entry"])), Decimal(str(sig["stop"]))
        moved = (p - e) if sig.get("side") == "long" else (e - p)
        out = [f"Late {lt.get('min')} min: price {_num(p)} is {_num(moved) if moved < 0 else '+' + _num(moved)} from the entry {_num(e)} ({lt.get('r')} R)"]
        risk = (row.get("size") or {}).get("risk_wallet")
        if risk:
            risk = Decimal(str(risk))
            out.append(f"SL {_num(sl)} hit → −{c}{risk:.2f}")
            tp = sig.get("target")
            out.append(f"TP {_num(tp)} hit → +{c}{risk * abs(Decimal(str(tp)) - p) / abs(p - sl):.2f}" if tp and not sig.get("trail") and p != sl
                       else "TP: none, the strategy's own exit")
        return " · ".join(out)
    except Exception:  # noqa: BLE001
        return f"Late {lt.get('min')} min"


def _line(row: dict, offer: dict | None = None) -> str:
    w = row["wallet"]
    if offer and offer.get("state") not in ("offered",):
        st, note = offer["state"], offer.get("note") or ""
        o = (row.get("order") or {}).get("order") or {}
        side = SIDE.get(row["signal"].get("side"), "?")
        if st == "placed":
            return f"🟢 {w}: PLACED {side} {offer.get('qty')} @ {offer.get('avg')} · {note}"
        if st == "resting":
            return f"⏳ {w}: LIMIT {side} {o.get('total_quantity')} @ {o.get('price')} resting on CoinDCX · cancelled 05:30 IST if not filled"
        if st == "closed":
            return f"⚪ {w}: trade closed · {note}"
        if st == "expired":
            mins = max(1, round((int(offer.get("expires_ms") or 0) - int(offer.get("created_ms") or 0)) / 60_000)) \
                if offer.get("created_ms") else 2
            return f"⌛ {w}: not placed, no right PIN within the {mins} min to Place"
        if st == "cancelled":
            return f"✖ {w}: limit {note}"
        return f"⛔ {w}: NOT placed: {note}"
    if row["outcome"] in ("would_send", "not_sent", "sent"):
        o = (row.get("order") or {}).get("order") or {}
        size = row.get("size") or {}
        if o.get("time_in_force") == "good_till_cancel":
            how = f"LIMIT @ {o.get('price')}, cancelled 05:30 IST if not filled"
        elif o.get("order_type") == "market_order":
            how = "at market"
        else:
            how = f"limit ≤ {o.get('price')} (IOC)"
        return money(row, o, size, how)
    return f"⛔ {w}: skipped, {row['why'].removeprefix('failed: ')}"


def money(row: dict, o: dict, size: dict, how: str) -> str:
    """What the trade means in the wallet's money (owner 9 Dec 2026: "SL how many points (−120 rs or $) … what happens
    if executed"): the SL's loss and the TP's gain at this size, from the sizing the ▶ Take it button sends."""
    w, sig, c = row["wallet"], row["signal"], CCY.get(row["wallet"], "")
    head = f"💰 {w} · {SIDE.get(sig.get('side'), '?')} {o.get('total_quantity')} lot · {how}"
    if not size.get("risk_wallet"):
        return head
    risk = Decimal(str(size["risk_wallet"]))
    hr = Decimal(str(size["half_risk_wallet"])) if size.get("half_risk_wallet") else None
    pct = f" ({_num(size['risk_pct_used'])} % of the wallet)" if size.get("risk_pct_used") else ""
    both = lambda v, k: f"{c}{v:.2f}" + (f" full · {c}{v * k:.2f} half" if hr is not None else "")  # noqa: E731
    k = (hr / risk) if hr is not None and risk else Decimal(0)
    out = [head + (f" · half {size['half_qty']}" if hr is not None else ""), f"   🔻 SL hit → −{both(risk, k)}{pct}"]
    try:
        e, sl, tp = (Decimal(str(sig[x])) if sig.get(x) is not None else None for x in ("entry", "stop", "target"))
        if tp is not None and e is not None and sl is not None and e != sl:
            out.append(f"   🔺 TP hit → +{both(risk * abs(tp - e) / abs(e - sl), k)}")
        else:
            out.append("   🔺 TP: none, the strategy's own exit decides")
    except Exception:  # noqa: BLE001
        pass
    return "\n".join(out)


def block(rows: list[dict], offers: dict | None = None) -> str:
    """The block under the ready message, for one signal (one line per One-click wallet)."""
    offers = offers or {}
    master = rows[0]["master"]
    mine = [r for r in rows if _oid(r) in offers]
    if master == "dry":
        head = "🧪 Auto · DRY RUN: only your ▶ Full / ▶ Half sends" if mine else "🧪 Auto · DRY RUN: nothing sent"
    else:
        head = "🤖 Auto · LIVE"
    def acted(r):  # Full or Half: the one you took tells the story
        h = offers.get(_oid(r) + "h")
        return h if h and h.get("state") not in ("offered", "cancelled") else offers.get(_oid(r))
    out = [cards.RULE, head, *[line(r, acted(r)) for r in rows]]
    nw = sorted({n for r in rows for n in (r.get("not_wired") or [])})
    if nw:
        out.append(f"Not checked yet ({len(nw)}): {', '.join(nw)}")
    warn = sorted({n for r in rows for n in (r.get("warnings") or [])})
    if warn:
        out.append(f"⚠ {', '.join(warn)}")
    return "\n".join(out)


def ready_row(market: str, engine: str, key: str, root=store.ROOT) -> dict | None:
    """The fired "ready" row of this setup (its message id, text and buttons as sent)."""
    m = store.MARKETS[market]
    field = {"ema5": "ema5_key", "emabuy": "emabuy_key", "trend200": "trend200_key", "ngfvg": "ngfvg_key", "asiabo": "asiabo_key", "newsbr": "newsbr_key"}.get(engine)
    for r in reversed(store.fired(m, root)):
        if r.get("kind") == engine and str(r.get(field)) == str(key) and r.get("event") in ("ready", "setup", "place"):
            return r
    return None


def _show(r: dict) -> str | None:
    """The Show on chart link as fire() gave it: only for a step sent with `where`, opening the trade's story."""
    if "tf" not in r:
        return None
    return cards.story_url(r["card"], r.get("url")) if r.get("card") else r.get("url")


def _buttons(r: dict) -> dict | None:
    from bots.tradegenome_sentinel.decisions import core as decisions  # noqa: PLC0415
    b = decisions.keyboard(r["id"], decisions.chosen(r["id"])) if decisions.asks(r) else None  # keeps a ✓ already tapped
    show = _show(r)
    return notify.with_show(b, notify.phone_url(show)) if show else b


def place_rows(rows: list[dict], offers: dict, grade: str | None = None, market: str | None = None) -> list[list[dict]]:
    """▶ Full and ▶ Half per wallet while its offers are open (owner 9 Dec 2026); ⭐ marks the grade's suggestion from
    config/setup_grades.json (`suggest`, per recipe or the default), never from code."""
    from bots.tradegenome_sentinel.context import setup_grade  # noqa: PLC0415
    engine = (rows[0].get("signal") or {}).get("engine") if rows else None
    star = setup_grade.suggested_size(engine, market or (rows[0].get("market") if rows else None), grade)
    out = []
    for r in rows:
        row = []
        for oid_, word in ((_oid(r), "Full"), (_oid(r) + "h", "Half")):
            o = offers.get(oid_)
            if o and o.get("state") == "offered":
                q = o["order"].get("total_quantity")
                late = "late " if r.get("late") else ""
                row.append({"text": f"▶ {word} {late}{r['wallet']} {q}{' ⭐' if word.lower() == star else ''} (PIN)", "callback_data": f"ap|{o['id']}"})
        if row:
            out.append(row)
    return out


def late_button(rows: list[dict], offers: dict, ready_id: str | None) -> list[list[dict]]:
    """↻ Take it late (doc 109, owner 10 Dec 2026): on a card whose market-entry ▶ Place expired unused and that has
    had no late try yet. A tap only asks: the auto job checks the setup is still live, then offers ▶ Place (PIN)."""
    if not ready_id or any(r.get("late") for r in rows):
        return []
    missed = [r for r in rows if (offers.get(_oid(r)) or {}).get("state") == "expired"
              and ((r.get("order") or {}).get("order") or {}).get("time_in_force") != "good_till_cancel"
              and (offers.get(_oid(r) + "h") or {}).get("state") in (None, "expired", "cancelled")]
    return [[{"text": "↻ Take it late (checks, then PIN)", "callback_data": f"lt|{ready_id}"}]] if missed else []


def _with(kb: dict | None, extra: list[list[dict]]) -> dict | None:
    if not extra:
        return kb
    return {"inline_keyboard": extra + list((kb or {}).get("inline_keyboard") or [])}


def post(market: str, rows: list[dict], root=store.ROOT, offers: dict | None = None) -> tuple[str, int | None, dict | None]:
    """Put the block on the setup's ready message: (what happened for the log, the message id, its buttons)."""
    offers = offers or {}
    sig = rows[0]["signal"]
    r = ready_row(market, sig["engine"], sig["key"], root)
    mid = ((r or {}).get("notified") or {}).get("message_id")
    if r is None or not mid:
        return "no ready message to add to", None, None
    extra = place_rows(rows, offers, ((r or {}).get("grade") or {}).get("grade"), market) + late_button(rows, offers, r.get("id"))
    card = cards.load(market, root).get(r.get("card") or "") or {}
    if card.get("msg") == mid:  # the ready step IS the card: the block joins the card, so every later re-render keeps it
        cards.set_auto_block(card["id"], block(rows, offers), extra)
        kb = cards.keyboard(card, _show(r), notify)
        return f"card {notify.telegram_edit(mid, cards.render(card), kb)}", mid, kb
    step = (r.get("step") or {}).get("name") or "Setup ready"
    text = f"↪ {step}\n{r.get('text') or ''}\n{block(rows, offers)}"[:4000]
    kb = _with(_buttons(r), extra)
    return f"edit {notify.telegram_edit(mid, text, kb)}", mid, kb
