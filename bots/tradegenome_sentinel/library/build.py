"""Check the strategy library files and (re)write fingerprints, measures and like-for-like keys (doc 48 §6).

    bots/.venv/Scripts/python.exe -I bots/tradegenome_sentinel/library/build.py
"""
from __future__ import annotations

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[3]))

from bots.tradegenome_sentinel.library import store  # noqa: E402


def main():
    sys.stdout.reconfigure(encoding="utf-8")
    errs, warns, n = store.build()
    for w in warns:
        print("warning:", w)
    for e in errs:
        print("ERROR:", e)
    if errs:
        print(f"{len(errs)} error(s); nothing written")
        return 1
    print(f"ok: {n} run(s) measured in {store.ROOT}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
