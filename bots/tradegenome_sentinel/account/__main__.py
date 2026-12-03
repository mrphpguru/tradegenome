"""P0 probe (36_COINDCX_ACCOUNT_SYNC.md): read your CoinDCX futures fills, positions and open orders and compare the
fills with the journal. READ-ONLY on both sides; writes only a local report under storage/bot-sentinel/logs/
(gitignored: it holds account data).

  python -m bots.tradegenome_sentinel.account probe [days=7]
  python -m bots.tradegenome_sentinel.account sync [--dry-run]   one pass: CoinDCX fills → journal trades (P2)
  python -m bots.tradegenome_sentinel.account sync --loop        the supervisor job: every 15 s
  python -m bots.tradegenome_sentinel.account ledger              one send of the wallet entries to TradeGenome now
"""
from __future__ import annotations

import json
import os
import sys
from collections import Counter
from datetime import UTC, datetime, timedelta
from decimal import Decimal
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[3]))

from bots.tradegenome_sentinel import markets as registry  # noqa: E402
from bots.tradegenome_sentinel.account import client  # noqa: E402
from bots.tradegenome_sentinel.data import native  # noqa: E402

PAIRS = {m.key: m.pair for m in registry.all() if m.account_strategy}  # config/markets.json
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


SYNC_STATE = native.STORAGE / "logs" / "account_sync_state.json"  # gitignored; losing it only means re-sending (idempotent)
BACKFILL_FROM = "2026-04-01"  # owner, 2026-10-24
# no orders on these since 2026-03-31 (checked 2026-11-03), so a market with no trades does not rescan seven empty months every pass
WALLET_FROM = "2026-11-09"  # the first USDT futures trade (65_TWO_WALLETS.md): other wallets start here
BACKFILL_FROM_MARKET = {m.key: m.account_backfill_from for m in registry.all() if m.account_backfill_from}
STRATEGY_NAMES = {m.key: m.account_strategy for m in registry.all() if m.account_strategy}  # the journal's names
LOOP_SECONDS = 15
from bots.tradegenome_sentinel.account.lots import LOT_LEVELS, LOTS_VIEW  # noqa: E402


def _read_json(path: Path, default):
    try:
        return json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return default


def _write_json(path: Path, obj) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_suffix(".tmp")
    with open(tmp, "w", encoding="utf-8") as f:
        f.write(json.dumps(obj, indent=1))
        f.flush()
        os.fsync(f.fileno())  # or a power cut can leave the renamed file full of NUL bytes
    tmp.replace(path)


def _lot_levels(row: dict | None, manual: dict) -> tuple[str | None, str | None]:
    """A lot's stop and target: its CoinDCX orders first, else what was typed on the page."""
    m = manual.get(row["key"], {}) if row else {}
    sl = (row or {}).get("sl") or {}
    tp = (row or {}).get("tp") or {}
    return sl.get("level") or m.get("stop"), tp.get("level") or m.get("target")


def _strategies() -> dict[str, int]:
    from bots.tradegenome_sentinel.viewer import journal
    code, out = journal.ticket("GET", "strategies")
    if code != 200:
        raise client.AccountError(f"journal strategies: HTTP {code} {out.get('message', '')}")
    found = {}
    for mk, name in STRATEGY_NAMES.items():
        ids = [s["version_id"] for s in out.get("strategies") or [] if str(s.get("name", "")).startswith(name)]
        if ids:  # a market without one only keeps its own trades out of the journal (sync_once), never another market's
            found[mk] = max(ids)
    return found


def sync_once(state: dict, dry: bool, log=print) -> bool:
    """One pass over every market. Returns False when anything was refused or did not add up (nothing after that
    point is sent for that market; the next pass tries again)."""
    from bots.tradegenome_sentinel.account import lots, sync
    from bots.tradegenome_sentinel.viewer import journal
    now = datetime.now(UTC)
    now_ms = int(now.timestamp() * 1000)
    positions = client.positions(list(PAIRS.values()))
    open_orders = client.orders()
    open_ids = {o.get("id") for o in open_orders}
    versions = _strategies()
    split_ms = int(datetime.fromisoformat(lots.LOTS_FROM.replace("Z", "+00:00")).timestamp() * 1000)
    manual = _read_json(LOT_LEVELS, {})
    from bots.tradegenome_sentinel.decisions import setup_tag
    tagged = setup_tag.tags()  # lot key → the setup the trader tapped on Telegram (66_TRADE_SETUP_TAG.md)
    from bots.tradegenome_sentinel.trail import live as trail_live
    trailing = trail_live.active()  # the books (pair + wallet) a Sentinel trail / booking manages
    from bots.tradegenome_sentinel.account import wallets
    lot_views = {}
    ok = True
    prev_views = (_read_json(LOTS_VIEW, {}) or {}).get("markets") or {}
    failing = state.setdefault("failing", {})   # market -> {"error", "since_ms"}: CoinDCX could not give its fills
    for mk, pair in PAIRS.items():
        # one position per wallet (65_TWO_WALLETS.md): each wallet's fills make their own lots and journal trades
        books = {}
        for w in wallets.WALLETS:
            bk = mk if w == wallets.DEFAULT else f"{mk}@{w}"
            first = BACKFILL_FROM_MARKET.get(mk, BACKFILL_FROM) if w == wallets.DEFAULT else WALLET_FROM
            books[w] = (bk, state.setdefault(bk, {"anchor_ms": int(datetime.fromisoformat(first).replace(tzinfo=UTC).timestamp() * 1000) - 1,
                                                  "sent": {}}))
        since_all = datetime.fromtimestamp(min(s["anchor_ms"] for _, s in books.values()) / 1000, UTC)
        fetched = []
        try:
            for a, b in sync.date_chunks(since_all, now + timedelta(days=1)):
                fetched += client.trades(pair, a, b)
        except client.AccountError as e:
            # one market's fills not served (3 Dec 2026: CoinDCX HTTP 500 for 36 min) must not blank every market:
            # this one keeps its last good view, marked with the error; the others carry on
            err = f"{e}"[:300]
            was = failing.get(mk) or {}
            failing[mk] = {"error": err, "since_ms": was.get("since_ms") or now_ms}
            if was.get("error") != err:
                log(f"{mk}: fills not read — {err}; its last good view is kept")
            for bk, v in prev_views.items():
                if bk == mk or bk.startswith(mk + "@"):
                    lot_views[bk] = {**v, "stale": failing[mk]}
            ok = False
            continue
        if failing.pop(mk, None):
            log(f"{mk}: fills read again")
        for w, (bk, st) in books.items():
            since = datetime.fromtimestamp(st["anchor_ms"] / 1000, UTC)
            orders = [o for o in sync.merge(fetched, pair, w) if o.first_ms > st["anchor_ms"]]
            live = sync.live_position(positions, pair, w)
            if w != wallets.DEFAULT and not orders and not live:
                continue  # this wallet holds nothing here: no empty book on the pages
            total = sum((o.qty if o.side == "buy" else -o.qty for o in orders), Decimal(0))
            # the lots as they stand (every order, settled or not) → links for the open orders → the page's view
            every, _, _, _ = lots.build(orders, pair, set(), 10 ** 15, st.get("links", {}), split_ms)
            st["links"] = {o: k for o, k in lots.link(every, wallets.orders_of(open_orders, pair, w), pair, st.get("links", {})).items()
                           if any(x.key == k for x in every)}  # links of lots before the last flat moment are of no use
            lv = lots.view(every, wallets.orders_of(open_orders, pair, w), pair, st["links"], live, now_ms,
                           sync.tpsl(positions, pair, w), managed=wallets.book(pair, w) in trailing)
            for r in lv["lots"]:
                r["manual"] = manual.get(r["key"])
            lv.update(wallet=w, book=wallets.book(pair, w))
            lot_views[bk] = lv
            if total != live:
                log(f"{bk}: the fills since {since:%Y-%m-%d %H:%M} add up to {total}, CoinDCX shows {live}: nothing written "
                    f"(a fill still arriving, or the start was not flat)")
                ok = False
                continue
            trades, pos, flat_ms, waiting = lots.build(orders, pair, open_ids, now_ms, st["links"], split_ms)
            rows = {r["key"]: r for r in lv["lots"]}
            stop, target = sync.tpsl(positions, pair, w)
            summary = (f"{bk}: {len(orders)} orders since {since:%Y-%m-%d} → {len(trades)} trades"
                       f"{f' · waiting on order {waiting.order_id[:8]}…' if waiting else ''} · position {pos}")
            if summary != st.get("summary"):  # the loop logs a market only when something changed
                log(summary)
            st["summary"] = summary
            if mk not in versions:
                if trades:
                    note = f"{mk}: no active journal strategy named '{STRATEGY_NAMES[mk]} …': its trades are not written"
                    if note != st.get("no_strategy"):
                        log(note)
                    st["no_strategy"] = note
                    ok = False
                continue
            all_sent = True
            for t in trades:
                ids = [f"{f['order_id']}:{f['kind']}" for f in t.fills]
                setup, setup_key, opened_by = tagged.get(t.key, (None, None, None))
                ids.append(f"tag:{w}:{setup}:{setup_key}" + (f":{opened_by}" if opened_by else ""))  # the wallet, and a tag given or changed later, reach the journal
                if not t.closed and t.split:  # a lot whose stop / target appears later is sent again so the journal gets it
                    ids.append("levels:" + "|".join(str(x) for x in _lot_levels(rows.get(t.key), manual)))
                if st["sent"].get(t.key) == ids:
                    continue
                if t.closed:
                    levels = {}
                elif t.split:  # a lot: its own orders (or what was typed for it)
                    ls, lt = _lot_levels(rows.get(t.key), manual)
                    levels = {k: v for k, v in (("stop", ls), ("target", lt)) if v}
                else:  # a cycle kept whole (before LOTS_FROM): the position's TP / SL, as in P2
                    levels = {"stop": stop, "target": target} if t is trades[-1] else {}
                body = {"key": t.key, "strategy_version_id": versions[mk], "symbol": journal.SYMBOLS[mk][0], "side": t.direction,
                        "fills": t.fills, **levels, "wallet": w,
                        **({"setup": setup, **({"setup_key": setup_key} if setup_key else {})} if setup else {}),
                        **({"opened_by": opened_by} if opened_by else {})}
                if dry:
                    log(f"   would send {t.key[-12:]} {t.direction:5} {'closed' if t.closed else 'OPEN  '} " + " · ".join(
                        f"{f['kind']} {f['quantity']}@{f['price']}" for f in t.fills))
                    continue
                code, out = journal.ticket("POST", "trades/sync", body)
                if code != 200:
                    log(f"   refused {t.key}: HTTP {code} {out.get('message', '')} {out.get('errors') or ''}")
                    ok = all_sent = False
                    break
                st["sent"][t.key] = ids
                tr = out["trade"]
                if tr["added"]:
                    log(f"   #{tr['id']} {t.direction} {tr['status']} +{tr['added']} fills · realized {tr.get('realized_pnl')}")
            if not dry and all_sent and flat_ms is not None:  # everything up to the last flat moment is in the journal
                st["anchor_ms"] = flat_ms
                st["sent"] = {k: v for k, v in st["sent"].items() if any(t.key == k and not t.closed for t in trades)}
    state["last_utc"] = now.isoformat(timespec="seconds")
    if not dry:
        _write_json(LOTS_VIEW, {"updated_ms": now_ms, "lots_from": lots.LOTS_FROM, "markets": lot_views,
                                "failing": dict(failing)})
    return ok


def sync_main(argv: list[str]) -> int:
    dry, loop = "--dry-run" in argv, "--loop" in argv
    state = {} if dry else _read_json(SYNC_STATE, {})

    def save():
        if not dry:
            _write_json(SYNC_STATE, state)

    def log(*a):
        print(datetime.now(UTC).isoformat(timespec="seconds"), *a, flush=True)
    if not loop:
        try:
            ok = sync_once(state, dry, log)
        except client.AccountError as e:
            log(f"stopped: {e}")
            return 1
        save()
        return 0 if ok else 1
    import time
    log(f"account sync up: every {LOOP_SECONDS} s, all markets")
    last_err = None
    from bots.tradegenome_sentinel.account import balances
    while True:
        try:  # the wallet balances for the coach's sizing (doc 82 §8.1): once a minute, never stops the sync
            balances.refresh(state, log=log)
        except Exception as e:  # noqa: BLE001
            log("wallet balances:", f"{type(e).__name__}: {e}"[:200])
        try:  # the trading-account ledger in TradeGenome (docs/ACC-1_ACCOUNT_LEDGER.md): hourly, never stops the sync
            from bots.tradegenome_sentinel.account import capital
            if capital.send(state, log=log):
                save()
        except Exception as e:  # noqa: BLE001
            log("account ledger:", f"{type(e).__name__}: {e}"[:200])
        try:
            sync_once(state, False, log)
            state.pop("last_error", None)
            save()
            last_err = None
        except Exception as e:  # CoinDCX or the journal unreachable: say it once, keep trying
            msg = f"{type(e).__name__}: {e}"[:300]
            if msg != last_err:
                log("sync failed:", msg)
            last_err = msg
            # the Feed Guard reads this: a sync that FAILS (CoinDCX's side) is not a sync job that STOPPED (ours)
            was = state.get("last_error") or {}
            state["last_error"] = {"error": msg, "utc": datetime.now(UTC).isoformat(timespec="seconds"),
                                   "since_utc": was.get("since_utc") or datetime.now(UTC).isoformat(timespec="seconds")}
            save()
        time.sleep(LOOP_SECONDS)


def main(argv: list[str]) -> int:
    if argv and argv[0] == "sync":
        try:
            sys.stdout.reconfigure(encoding="utf-8")
        except (AttributeError, ValueError):
            pass
        return sync_main(argv[1:])
    try:  # the Windows console's code page cannot print → / …
        sys.stdout.reconfigure(encoding="utf-8")
    except (AttributeError, ValueError):
        pass
    if argv and argv[0] == "ledger":  # a full send with its own state: the running loop's state file is left alone
        from bots.tradegenome_sentinel.account import capital
        return 0 if capital.send({}) else 1
    if argv and argv[0] == "probe":
        return probe(int(argv[1]) if len(argv) > 1 else 7)
    print(__doc__)
    return 2


if __name__ == "__main__":
    raise SystemExit(main(sys.argv[1:]))
