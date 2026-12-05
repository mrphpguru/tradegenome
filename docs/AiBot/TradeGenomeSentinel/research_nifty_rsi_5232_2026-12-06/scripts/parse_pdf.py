"""Turn the developer's trade list (data/developer_trades.pdf, 'RSI 52,32 Data') into results/dev_legs.csv.

Each PDF row: a SOLD leg (quarterly 'LEAPS': entry time/date, strike, type, Buy = buy-back, Sell = sold, MTM, exit
time/date, expiry), then a HEDGE leg (monthly, bought: optional own open time/date, strike, type, Buy = paid,
Sell = sold back, MTM, optional own close time/date, expiry) and the row Net. Rows with only one strike group are
hedge rolls (the hedge re-bought after the 18th). Empty cells are dropped by pdftotext, so a row is split on its
strike/type groups. Times are written on a 12-hour clock (01:15 = 13:15).
"""
import csv
import re
import subprocess
import sys
from pathlib import Path

BASE = Path(__file__).resolve().parents[1]
T = re.compile(r"^\d\d:\d\d$")
D = re.compile(r"^\d\d-\d\d-\d{4}$")
TYP = {"ce", "pe"}


def hhmm(t):
    h, m = map(int, t.split(":"))
    return f"{h + 12 if h < 9 else h:02d}:{m:02d}"


def iso(d):
    dd, mm, yy = d.split("-")
    return f"{yy}-{mm}-{dd}"


def num(x):
    return float(x)


def groups(tok):
    """Split tokens into strike groups: (pre_tokens, strike, type, post_tokens)."""
    idx = [i for i in range(len(tok) - 1) if re.fullmatch(r"\d{5}", tok[i]) and tok[i + 1].lower() in TYP]
    out = []
    for j, i in enumerate(idx):
        start = idx[j - 1] + 2 if j else 0
        end = idx[j + 1] if j + 1 < len(idx) else len(tok)
        post = [t for t in tok[i + 2:end] if t.lower() not in TYP]
        out.append((tok[start:i] if j == 0 else [], int(tok[i]), tok[i + 1].upper(), post))
    # the 'pre' of a later group is the tail of the previous group's post (after its expiry)
    return out


def parse_leg(pre, k, typ, post, role):
    pre = [t for t in pre if T.match(t) or D.match(t)]
    nums, dates, times, i = [], [], [], 0
    while i < len(post) and len(nums) < 3:
        nums.append(num(post[i]))
        i += 1
    rest = post[i:]
    leg = dict(role=role, strike=k, typ=typ, open_time=None, open_date=None, close_time=None, close_date=None,
               expiry=None, net=None, flag="")
    if len(pre) >= 2:
        leg["open_time"], leg["open_date"] = hhmm(pre[-2]), iso(pre[-1])
    a, b, mtm = nums
    if role == "sold":
        leg.update(exit_px=a, entry_px=b, mtm=mtm)
    else:
        leg.update(entry_px=a, exit_px=b, mtm=mtm)
    return leg, rest


def main():
    txt = subprocess.run(["pdftotext", "-raw", str(BASE / "data/developer_trades.pdf"), "-"],
                         capture_output=True, text=True).stdout
    legs, n = [], 0
    for line_no, line in enumerate(txt.splitlines(), 1):
        tok = line.split()
        g = groups(tok)
        if not g:
            continue
        if len(g) == 2:
            n += 1
            # sold leg: pre = [T, D]; post = buy sell mtm T D EXP [R] [T D] (hedge open)
            s, rest = parse_leg(g[0][0], g[0][1], g[0][2], g[0][3], "sold")
            ts = [x for x in rest if T.match(x)]
            ds = [x for x in rest if D.match(x)]
            s["flag"] = "R" if "R" in rest else ""
            s["close_time"], s["close_date"], s["expiry"] = hhmm(ts[0]), iso(ds[0]), iso(ds[1])
            hpre = []
            if len(ts) > 1 and len(ds) > 2:
                hpre = [ts[1], ds[2]]
            h, hrest = parse_leg(hpre, g[1][1], g[1][2], g[1][3], "hedge")
        else:
            h, hrest = parse_leg(g[0][0], g[0][1], g[0][2], g[0][3], "hedge_roll")
            s = None
        ts = [x for x in hrest if T.match(x)]
        ds = [x for x in hrest if D.match(x)]
        nums = [x for x in hrest if re.fullmatch(r"-?\d+(\.\d+)?", x)]
        if ts:
            h["close_time"], h["close_date"] = hhmm(ts[0]), iso(ds[0])
        h["expiry"] = iso(ds[-1])
        h["flag"] = "R" if "R" in hrest else ""
        net = num(nums[-1]) if nums else None
        for leg in ([s] if s else []) + [h]:
            leg.update(n=n, line=line_no, row_net=net)
            legs.append(leg)
    # fill hedge open/close from the trade when not written
    by_n = {}
    for L in legs:
        by_n.setdefault(L["n"], []).append(L)
    for n, ls in by_n.items():
        s = next((x for x in ls if x["role"] == "sold"), None)
        for L in ls:
            if L["role"] == "hedge" and s:
                L["open_time"] = L["open_time"] or s["open_time"]
                L["open_date"] = L["open_date"] or s["open_date"]
                if not L["close_date"]:
                    L["close_time"], L["close_date"] = s["close_time"], s["close_date"]
    cols = ["n", "line", "role", "strike", "typ", "expiry", "open_date", "open_time", "close_date", "close_time",
            "entry_px", "exit_px", "mtm", "row_net", "flag"]
    with open(BASE / "results/dev_legs.csv", "w", newline="") as f:
        w = csv.DictWriter(f, fieldnames=cols, extrasaction="ignore")
        w.writeheader()
        w.writerows(legs)
    print("trades", n, "legs", len(legs), "hedge rolls", sum(L["role"] == "hedge_roll" for L in legs))


if __name__ == "__main__":
    sys.exit(main())
