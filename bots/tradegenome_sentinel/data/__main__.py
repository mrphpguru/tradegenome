"""python -m bots.tradegenome_sentinel.data fetch|report — see gate.py."""
from __future__ import annotations

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[3]))

from bots.tradegenome_sentinel.data import gate  # noqa: E402


def main(argv: list[str]) -> int:
    if argv[:1] == ["fetch"]:
        print(f"native reference data saved; manifest: {gate.fetch_all()}")
        return 0
    if argv[:1] == ["report"]:
        print(f"report written to {gate.write_report()}")
        return 0
    if argv[:1] == ["resolve"]:
        from bots.tradegenome_sentinel.data import resolution

        print(f"resolution written to {resolution.write()}")
        return 0
    if argv[:1] == ["gate-lq02"]:
        from bots.tradegenome_sentinel.data import gate_lq02

        print(f"lq-0.2 gate written to {gate_lq02.write()}")
        return 0
    print("usage: python -m bots.tradegenome_sentinel.data fetch|report|resolve|gate-lq02")
    return 2


if __name__ == "__main__":
    raise SystemExit(main(sys.argv[1:]))
