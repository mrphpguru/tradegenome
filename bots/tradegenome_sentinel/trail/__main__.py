"""Trailing SL (64_TRAILING_SL.md).

    python -m bots.tradegenome_sentinel.trail replay     # replay styles B, C, D against each rule's own record
    python -m bots.tradegenome_sentinel.trail run        # the live trail job (the supervisor runs it)
"""
from __future__ import annotations

import sys


def table(data: dict) -> str:
    lines = []
    for key, r in data.get("rules", {}).items():
        lines.append(f"\n{key} ({r['label']}), qty {r['qty']:g}")
        lines.append(f"{'variant':<20}{'n':>5}{'win%':>7}{'avgR':>8}{'USD':>10}{'maxDD':>10}{'PF':>6} | {'USD h1':>9}{'USD h2':>9}")
        for name, v in r["results"].items():
            a, h1, h2 = v["all"], v["h1"], v["h2"]
            lines.append(f"{name:<20}{a['n']:>5}{a['win_pct']:>7}{a['avg_r']:>8}{a['usd']:>10}{a['max_dd_usd']:>10}"
                         f"{str(a['pf']):>6} | {h1.get('usd', 0):>9}{h2.get('usd', 0):>9}")
    return "\n".join(lines)


def main(argv: list[str]) -> int:
    cmd = argv[0] if argv else ""
    if cmd == "replay":
        from bots.tradegenome_sentinel.trail import replay
        data = replay.run()
        replay.save(data)
        print(table(data))
        return 0
    if cmd == "run":
        from bots.tradegenome_sentinel.trail import live
        return live.main()
    print(__doc__)
    return 1


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
