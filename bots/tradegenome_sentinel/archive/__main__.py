"""python -m bots.tradegenome_sentinel.archive — run the daily archive once: append-only files first (see daily.py),
then load every not-yet-ingested manifest entry into MySQL (store/ingest.py; idempotent, catches up after a missed
day). The files remain the original record: a MySQL failure never affects them and is retried by the next run.

Exit codes: 0 ok · 1 a CoinDCX fetch failed · 3 the MySQL step failed (files were still written).
"""
from __future__ import annotations

import json
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[3]))

from bots.tradegenome_sentinel.archive import daily  # noqa: E402


def sync_to_mysql(connect=None) -> dict:
    from bots.tradegenome_sentinel.store import ingest
    from bots.tradegenome_sentinel.store.db import connect as default_connect

    conn = (connect or default_connect)()
    try:
        store = ingest.MySQLStore(conn)
        pending = ingest.pending_paths(store)
        if not pending:
            return {"pending_files": 0, "inserted": 0, "conflicts": 0}
        s = ingest.run(store, only=pending)
        return {"pending_files": len(pending),
                "inserted": sum(v.get("inserted", 0) for v in s["by_resolution"].values()),
                "conflicts": s["conflicts_this_run"], "files_rejected": s["state"]["files_rejected"],
                "raw_candles": s["state"]["raw_candles"], "dataset_key": s["dataset_key"]}
    finally:
        conn.close()


if __name__ == "__main__":
    s = daily.run()
    print(json.dumps({"counts": s["counts"], "open_market_gaps": s["open_market_gaps"]}, indent=1))
    fetch_failed = any(r["action"] == "fetch_failed" for r in s["results"])
    try:
        print(json.dumps({"mysql": sync_to_mysql()}, indent=1, default=str))
        mysql_failed = False
    except Exception as e:  # the files are already safe; report and let the next run catch up
        print(json.dumps({"mysql": {"error": f"{type(e).__name__}: {e}"}}))
        mysql_failed = True
    raise SystemExit(3 if mysql_failed else 1 if fetch_failed else 0)
