"""P0 probe (36_COINDCX_ACCOUNT_SYNC.md): read your CoinDCX futures fills, positions and open orders and compare the
fills with the journal. READ-ONLY on both sides; writes only a local report under storage/bot-sentinel/logs/
(gitignored: it holds account data).

  python -m bots.tradegenome_sentinel.account probe [days=7]
"""
from __future__ import annotations

import json
import sys
from collections import Counter
from datetime import UTC, datetime, timedelta
from decimal import Decimal
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[3]))

from bots.tradegenome_sentinel.account import client  # noqa: E402
from bots.tradegenome_sentinel.data import native  # noqa: E402

PAIRS = {"xau": "B-XAU_USDT", "natgas": "B-NATGAS_USDT"}
IST = timedelta(hours=5, minutes=30)


def ist(ms) -> str:
    return (datetime.fromtimestamp(int(float(ms)) / 1000, UTC) + IST).strftime("%m-%d %H:%M:%S")


def fill_key(t: dict) -> tuple:
    """The candidate identity of a fill (the trade history has no fill id): order, time, price, quantity."""
    return (t.get("order_id"), t.get("timestamp"), str(t.get("price")), str(t.get("quantity")))


def probe(days: int) -> int:
    now = datetime.now(UTC)
    frm, to = (now - timedelta(days=days)).strftime("%Y-%m-%d"), (now + timedelta(days=1)).strftime("%Y-%m-%d")
    report, ok = {"run_utc": now.isoformat(timespec="seconds"), "from": frm, "to": to}, True
    for name, fn in (("positions", lambda: client.positions()), ("open_orders", lambda: client.orders())):
        try:
            report[name] = fn()
        except client.AccountError as e:
            report[name] = {"error": str(e)}
            ok = False
    report["trades"] = {}
    for mk, pair in PAIRS.items():
        try:
            report["trades"][mk] = client.trades(pair, frm, to)
        except client.AccountError as e:
            report["trades"][mk] = {"error": str(e)}
            ok = False
    out = native.STORAGE / "logs" / f"coindcx_probe_{now:%Y%m%d_%H%M%S}.json"
    out.parent.mkdir(parents=True, exist_ok=True)
    out.write_text(json.dumps(report, indent=1, default=str), encoding="utf-8")

    print(f"CoinDCX futures account · {frm} → {to} · raw report: {out}")
    for name in ("positions", "open_orders"):
        rows = report[name]
        if isinstance(rows, dict):
            print(f"\n{name}: {rows['error']}")
            continue
        live = [r for r in rows if name != "positions" or Decimal(str(r.get("active_pos") or 0)) != 0]
        print(f"\n{name}: {len(rows)} rows ({len(live)} {'open' if name == 'positions' else 'listed'}); fields: "
              f"{sorted(rows[0]) if rows else '-'}")
        for r in live[:10]:
            print("  ", {k: r.get(k) for k in ("pair", "active_pos", "avg_price", "take_profit_trigger", "stop_loss_trigger",
                                                "liquidation_price", "side", "order_type", "status", "price", "stop_price",
                                                "total_quantity", "remaining_quantity") if k in r})
    for mk, rows in report["trades"].items():
        if isinstance(rows, dict):
            print(f"\ntrades {mk}: {rows['error']}")
            continue
        keys = Counter(fill_key(t) for t in rows)
        dup = sum(n for n in keys.values() if n > 1)
        print(f"\ntrades {mk}: {len(rows)} fills · fields {sorted(rows[0]) if rows else '-'} · "
              f"identity (order, time, price, qty) unique: {'yes' if not dup else f'NO, {dup} rows share a key'}")
        for t in sorted(rows, key=lambda t: float(t.get("timestamp") or 0)):
            print(f"   {ist(t.get('timestamp', 0))} IST  {str(t.get('side')).upper():4} {t.get('quantity'):>8} @ {t.get('price'):<10}"
                  f" fee {t.get('fee_amount')}  maker {t.get('is_maker')}  order {str(t.get('order_id'))[:8]}…")
    try:
        from bots.tradegenome_sentinel.viewer import journal
        print("\njournal (carol, verified UTC) in the same window:")
        for mk in PAIRS:
            for j in journal.trades_between(mk, now - timedelta(days=days), now):
                print(f"   #{j['id']} {mk} {j['direction']} {j['status']}: " + "; ".join(
                    f"{l['kind']} {l['side']} {l['quantity']} @ {l['price']} {ist(l['at_ms'])} IST"
                    f"{' fee pending' if l['fees_pending'] else ''}" for l in j["legs"]))
    except Exception as e:  # the comparison is a convenience; the probe stands without it
        print(f"\njournal not read: {type(e).__name__}: {e}")
    return 0 if ok else 1


def main(argv: list[str]) -> int:
    try:  # the Windows console's code page cannot print → / …
        sys.stdout.reconfigure(encoding="utf-8")
    except (AttributeError, ValueError):
        pass
    if argv and argv[0] == "probe":
        return probe(int(argv[1]) if len(argv) > 1 else 7)
    print(__doc__)
    return 2


if __name__ == "__main__":
    raise SystemExit(main(sys.argv[1:]))
