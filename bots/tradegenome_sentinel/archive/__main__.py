"""python -m bots.tradegenome_sentinel.archive [gold] [natgas] [silver] [crude] [eth] [btc] — run the daily archive once per named market (default:
gold only, as before): append-only files first (see daily.py), then load every not-yet-ingested manifest entry into
MySQL (store/ingest.py; idempotent, catches up after a missed day). The files remain the original record: a MySQL
failure never affects them and is retried by the next run.

Only the primary machine archives (owner decision 2026-10-24: the home machine is the main one and owns the data; the
office machine is for development only). The primary is marked by SENTINEL_ARCHIVE_PRIMARY=1 in its gitignored
bots/tradegenome_sentinel/.env; anywhere else the command writes nothing and exits 4, so a leftover task on another
machine cannot create day files that differ from the primary's.

Exit codes: 0 ok · 1 a CoinDCX fetch failed · 3 the MySQL step failed (files were still written) · 4 not the primary.
"""
from __future__ import annotations

import json
import sys
import time
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[3]))

from bots.tradegenome_sentinel.archive import daily  # noqa: E402

MYSQL_WAIT_SECONDS, MYSQL_WAIT_STEP = 20 * 60, 30


def sync_to_mysql(connect=None, market: daily.Market = daily.MARKETS["gold"]) -> dict:
    from bots.tradegenome_sentinel.store import ingest
    from bots.tradegenome_sentinel.store.db import connect as default_connect

    conn = (connect or default_connect)()
    try:
        store = ingest.MySQLStore(conn)
        pending = ingest.pending_paths(store, market.root, market.prefix)
        if not pending:
            return {"pending_files": 0, "inserted": 0, "conflicts": 0}
        s = ingest.run(store, market.root, only=pending, pair=market.pair, prefix=market.prefix)
        return {"pending_files": len(pending),
                "inserted": sum(v.get("inserted", 0) for v in s["by_resolution"].values()),
                "conflicts": s["conflicts_this_run"], "files_rejected": s["state"]["files_rejected"],
                "raw_candles": s["state"]["raw_candles"], "dataset_key": s["dataset_key"]}
    finally:
        conn.close()


def wait_for_mysql(connect=None, seconds: int | None = None, sleep=time.sleep) -> bool:
    """After a boot the task can run before MySQL is up. Waiting here loads today's files today instead of tomorrow."""
    from bots.tradegenome_sentinel.store.db import connect as default_connect

    seconds = MYSQL_WAIT_SECONDS if seconds is None else seconds
    for waited in range(0, seconds + 1, MYSQL_WAIT_STEP):
        try:
            (connect or default_connect)().close()
            return True
        except Exception:
            if waited < seconds:
                sleep(MYSQL_WAIT_STEP)
    return False


def is_primary() -> bool:
    import os

    from bots.tradegenome_sentinel.store.db import SENTINEL_ENV, _read_env
    return (os.environ.get("SENTINEL_ARCHIVE_PRIMARY") or _read_env(SENTINEL_ENV).get("SENTINEL_ARCHIVE_PRIMARY")) == "1"


def main(names: list[str], primary: bool | None = None) -> int:
    unknown = [n for n in names if n not in daily.MARKETS]
    if unknown:
        print(f"unknown market(s) {unknown}; known: {sorted(daily.MARKETS)}")
        return 2
    if not (is_primary() if primary is None else primary):
        print("not the primary machine (SENTINEL_ARCHIVE_PRIMARY=1 is not set in bots/tradegenome_sentinel/.env): "
              "nothing archived. The primary machine owns the archive.")
        return 4
    code = 0
    wait_for_mysql()
    for name in names or ["gold"]:
        m = daily.MARKETS[name]
        s = daily.run(m.root, first=m.first, pair=m.pair, always_open=m.always_open)
        print(json.dumps({"market": name, "counts": s["counts"], "open_market_gaps": s["open_market_gaps"]}, indent=1))
        if any(r["action"] == "fetch_failed" for r in s["results"]):
            code = max(code, 1)
        try:
            print(json.dumps({"market": name, "mysql": sync_to_mysql(market=m)}, indent=1, default=str))
        except Exception as e:  # the files are already safe; report and let the next run catch up
            print(json.dumps({"market": name, "mysql": {"error": f"{type(e).__name__}: {e}"}}))
            code = 3
    return code


if __name__ == "__main__":
    raise SystemExit(main(sys.argv[1:]))
