"""Exports every gold trade of rules 0.1 and 0.2 (19 Feb - 10 Nov 2026) for results/replay/ (candle-by-candle player).
Per trade: 1M candles from 19:00 NY to 20 minutes after the exit, and the bar index of each numbered step."""
import json
from datetime import date, timedelta
from pathlib import Path

from engine import Cfg, Session, _swing, trade
from load import COSTS, minutes

OUT = Path(__file__).resolve().parents[1] / "results" / "replay"
RULES = {"0.1": Cfg(), "0.2": Cfg("middle", 5, False)}
bars = minutes("xau")
from bias_test import B, regimes  # noqa: E402
REG = regimes("xau")


def bias_of(t_ms):
    d = B.at(B.DEFAULT, REG, t_ms)
    return {"dir": d["direction"], "votes": " · ".join(f'{v["tf"]} {(v["label"] or "none").replace("_", " ")}' for v in d["votes"])}



def path(s, t):
    b, k, sg, e, risk = s.b, t["fill_i"], (1 if t["side"] == "buy" else -1), t["entry"], t["risk"]
    sl, tp = e - sg * risk, e + sg * 3 * risk
    mfe, stop_i = 0.0, None
    for m in range(k, len(b)):
        if b[m][0] >= s.t_exit:
            break
        if m > k:
            mfe = max(mfe, (b[m][2] - e) / risk if sg > 0 else (e - b[m][3]) / risk)
        if (sg > 0 and b[m][3] <= sl) or (sg < 0 and b[m][2] >= sl):
            stop_i = m
            break
        if (sg > 0 and b[m][2] >= tp) or (sg < 0 and b[m][3] <= tp):
            break
    later = None
    if stop_i is not None:
        for m in range(stop_i + 1, len(b)):
            if b[m][0] >= s.t_exit:
                break
            if (sg > 0 and b[m][2] >= tp) or (sg < 0 and b[m][3] <= tp):
                later = "target"
                break
            if later is None and ((sg > 0 and b[m][2] >= e + risk) or (sg < 0 and b[m][3] <= e - risk)):
                later = "1R"
    kind = None
    if t["r"] <= 0:
        kind = ("Break-even after +1R" if t["why"] == "be" else "Wrong from the start" if mfe < 0.3
                else "Went +%.1fR, then stop" % mfe if t["why"] == "sl" else "Time exit at a loss")
    return {"mfe": round(mfe, 2), "kind": kind, "after_stop": later}


out = {"market": "Gold (CoinDCX XAU/USDT, 1M)", "rules": {}}
for name, cfg in RULES.items():
    rows = []
    d = date(2026, 2, 19)
    while d < date(2026, 11, 11):
        if d.weekday() in (6, 0, 1, 2, 3):
            s = Session(bars, d)
            t = trade(s, cfg, *COSTS["xau"])
            if t:
                b, side, sh, ext_i = s.b, t["side"], t["shift_i"], t["sweep_i"]
                sw = next(i for i in range(s.w0, s.w1) if (b[i][2] > s.hi if side == "sell" else b[i][3] < s.lo))
                j = next(k for k in range(min(ext_i, sh - 2), 1, -1) if _swing(b, k, side))
                g0, g1 = t["fvg"]
                fa = next(a for a in range(min(sh + 1, len(b) - 1) - 2, ext_i - 1, -1)
                          if (side == "sell" and b[a][3] > b[a + 2][2] and abs(b[a + 2][2] - g0) < 1e-9)
                          or (side == "buy" and b[a][2] < b[a + 2][3] and abs(b[a + 2][3] - g1) < 1e-9))
                a0 = next(i for i, x in enumerate(b) if x[0] >= s.t_win - 3_600_000)
                a1 = min(len(b), t["exit_i"] + 21)
                sl = t["ext"] + 0.1 if side == "sell" else t["ext"] - 0.1
                sg = -1 if side == "sell" else 1
                one_r = t["entry"] + sg * t["risk"]
                be_i = next((m for m in range(t["fill_i"] + 1, t["exit_i"])
                             if (b[m][2] >= one_r if sg > 0 else b[m][3] <= one_r)), None) if cfg.be else None
                rows.append({
                    "day": t["day"], "side": side, "r": round(t["r"], 2), "why": t["why"],
                    "t0": b[a0][0] // 60000, "bars": [[x[0] // 60000 - b[a0][0] // 60000, x[1], x[2], x[3], x[4]] for x in b[a0:a1]],
                    "box": [s.hi, s.lo], "sweep": sw - a0, "ext": round(t["ext"], 2), "swing": [j - a0, b[j][3] if side == "sell" else b[j][2]],
                    "shift": sh - a0, "fvg": [fa - a0, round(g0, 2), round(g1, 2)], "fill": t["fill_i"] - a0,
                    "entry": round(t["entry"], 2), "sl": round(sl, 2), "tp": round(t["entry"] + sg * 3 * t["risk"], 2),
                    "be_at": round(one_r, 2) if cfg.be else None, "be_i": None if be_i is None else be_i - a0,
                    "r1": round(one_r, 2), "r2": round(t["entry"] + sg * 2 * t["risk"], 2),
                    "exit": t["exit_i"] - a0, "bias": bias_of(b[t["fill_i"]][0]), "path": path(s, t), "exit_px": round(t["exit"], 2), "risk": round(t["risk"], 2)})
        d += timedelta(1)
    out["rules"][name] = {"label": {"0.1": "Rule 0.1 as written (FVG edge, 5 min, BE at 1R)",
                                    "0.2": "Rule 0.2 (FVG middle, 5 min, no BE)"}[name], "trades": rows}
OUT.mkdir(parents=True, exist_ok=True)
(OUT / "trades.json").write_text(json.dumps(out, separators=(",", ":")), encoding="utf-8")
print({k: len(v["trades"]) for k, v in out["rules"].items()}, (OUT / "trades.json").stat().st_size)
