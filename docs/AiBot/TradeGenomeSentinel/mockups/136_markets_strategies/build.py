"""Build drawing 136 from Sentinel's own tg.css and tgshell.js:
python3 build.py <answer of /api/today> <answer of /api/strategies> <MCX + NIFTY minutes> <out.html>.
The answers hold prices, so neither they nor the built page go to git. The set "many" is made up."""
import json, pathlib, random, sys
from datetime import datetime, timedelta, timezone

HERE = pathlib.Path(__file__).parent
STATIC = HERE.parents[4] / "bots/tradegenome_sentinel/home/static"
IST = timezone(timedelta(hours=5, minutes=30))
today, over, mins = (json.load(open(p)) for p in sys.argv[1:4])
rate = mins["inr_per_usdt"]["value"]
NAMES = {"nifty": "NIFTY", "mcx_crude": "Crude oil", "mcx_natgas": "Natural gas", "mcx_gold": "Gold", "mcx_silver": "Silver", "xau": "Gold", "xag": "Silver", "cl": "Crude oil", "natgas": "Natural gas"}
VENUE = lambda k: "NSE" if k == "nifty" else "MCX" if k.startswith("mcx") else "Crypto"
DP = {"nifty": 2, "mcx_crude": 0, "mcx_natgas": 1, "mcx_gold": 0, "mcx_silver": 0}
ID = {("EMA5", None): "ema5-snapback", ("RSI 52/32, version 0.1", None): "rsi-5232-nifty", ("RSI 52/32, version 0.2", None): "rsi-5232-nifty-02", ("News bracket", None): "news-bracket", ("Asia box breakout", None): "asia-box-breakout",
      ("Asia sweep FVG 5M", None): "asia-sweep-fvg", ("EMA buy 15M", None): "ema-buy-15m", ("EMA200 trendline F1", None): "ema200-trendline", ("FVG after CHoCH", None): "ng-fvg-choch"}
cards = {(c["id"], c["market"]["key"]): c for c in over["cards"]}
OK = "In line with its test"
JUDGE = {("ema5-snapback", "xau"): ["hold", "Weak lately: 8 of its last 20 trades won"], ("ema5-snapback", "xag"): ["go", OK], ("ema5-snapback", "cl"): ["go", OK], ("ema-buy-15m", "xau"): ["go", OK],
         ("ema200-trendline", "xau"): ["hold", "Won 4 of 17, its test won 45%"], ("ng-fvg-choch", "natgas"): ["stop", "Fell deeper than its test ever did"], ("ng-fvg-choch", "cl"): ["go", OK]}
# what the builder's own pages say of rules that were tested and are not running
TESTED = {"nifty": [["NIFTY 09:20 straddle", None, None, None], ["NIFTY 50 options 15M", None, None, None]],
          "mcx_natgas": [["Sell ₹4 call and put, version 2", 7, 4373, 3478], ["Sell ₹4 call and put, version 1", 3, 6352, None], ["Straddle, version 3", 8, -1241, 4049]],
          "mcx_crude": [["Sell ₹200 call and put, held for days", 13, 3992, 3343], ["Straddle, intraday", 55, 65, None]]}


def strategy(t, key):
    c = cards.get((ID.get((t["name"], None)), key)) or {}
    k = 1 if key == "nifty" else rate
    p, b = c.get("paper") or {}, c.get("backtest") or {}
    out = {"name": t["name"].replace("NIFTY 50 straddel intraday", "Straddle intraday").replace("Natural gas mini, sell ₹4 call and put to expiry", "Sell call and put, held for days"),
           "state": t["state"], "say": " ".join(x for x in (t["say"], t["ends"]) if x), "inr": t["inr"] if t["state"] == "open" else None, "day": t["today"]["inr"], "dayn": t["today"]["n"]}
    if p:
        since = datetime.fromisoformat(c["since"]).strftime("%-d %b")
        out |= {"since": since, "n": p["trades"], "won": p["wins"], "net": p["net_usd"] * k, "test": [b["win_pct"], b["net_usd"] * k / b["trades"], b["trades"]]}
        out["judge"] = JUDGE.get((c["id"], key)) or ["", f"Too early to judge, {p['trades']} trade{'s' if p['trades'] > 1 else ''}"]
    else:
        s, first = t["score"], {"v69": (None, 196, 75), "v78": (None, 1507, 10)}[t["id"].split("|")[0]]
        out |= {"since": "28 Dec", "n": s["trades"], "won": s["won"], "net": s["net"], "test": first, "judge": ["", "Too early to judge, 1 trade" if s["trades"] else "No paper trade yet"]}
    return out


def market(key):
    m = next((x for x in today["markets"] if x["key"] == key), None)
    q = mins["markets"].get(key)
    row = {"key": key, "name": NAMES[key], "x": VENUE(key), "running": [strategy(t, key) for t in (m or {}).get("trades", [])], "tested": TESTED.get(key, [])}
    if q:
        last = q["today"]["last"]
        row |= {"price": last, "dp": DP[key], "change": (last / q["prev_close"] - 1) * 100, "spark": [v for _, v in q["points"]][::2]}
        if key != "nifty":
            row["sub"] = datetime.fromisoformat(q["front"]["expiry"]).strftime("%B future")
    else:
        row |= {"price": m["price"], "dp": m["dp"], "change": m["change_pct"], "spark": m["spark"][::3], "sub": "CoinDCX"}
    row["chart"] = VENUE(key) != "MCX"
    return row


def many(real):
    """The same pages when NIFTY alone has 20 running strategies (made up)."""
    r, out = random.Random(3), json.loads(json.dumps(real))
    n = next(m for m in out if m["key"] == "nifty")
    kinds = ["Iron condor, weekly", "Opening range", "Strangle to expiry", "Call spread, monthly", "Put spread, weekly", "Trend line break", "EMA 9/21 cross", "VWAP bounce", "Straddle 11:00", "Straddle, expiry day",
             "Gap fill", "Iron fly, weekly", "Supertrend flip", "Bollinger return", "Calendar spread", "MACD cross 1H", "Ratio spread"]
    for i, k in enumerate(kinds):
        op, t, w = i < 4, r.randint(4, 60), None
        w = r.randint(t // 3, max(t // 2, 2)); net = r.randint(-9000, 16000)
        n["running"].append({"name": k, "state": "open" if op else "waiting", "say": "Open, follows its own rule." if op else "Waits for its signal.", "inr": r.randint(-1500, 2500) if op else None, "day": None, "dayn": 0,
                             "since": f"{r.randint(1, 20)} Dec", "n": t, "won": w, "net": net, "test": [r.randint(40, 62), r.randint(60, 600), r.randint(50, 200)], "judge": ["go", OK] if t >= 10 and i % 4 else ["", f"Too early to judge, {t} trades"] if t < 10 else ["hold", "Weak lately: 7 of its last 20 trades won"]})
    n["tested"] += [[k + ", version 1", r.randint(20, 90), r.randint(-8000, 9000), r.randint(2000, 9000)] for k in kinds[:12]]
    return out


real = [market(k) for k in ("nifty", "mcx_crude", "mcx_natgas", "mcx_gold", "mcx_silver", "xau", "xag", "cl", "natgas")]
data = {"real": real, "many": many(real)}
read = lambda p: p.read_text(encoding="utf-8")
pathlib.Path(sys.argv[4]).write_text(f"""<!doctype html><html lang="en" data-theme="light"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>Markets and the Strategies page</title><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Geist:wght@400;500;600;700&family=Geist+Mono:wght@400;500;600&family=Instrument+Serif:ital@0;1&display=swap">
<style>{read(STATIC / 'tg.css')}{read(HERE / 'pages.css')}</style></head><body><script>{read(STATIC / 'tgshell.js')}</script>
<script>const MOCK = {json.dumps(data, ensure_ascii=False).replace('</', '<\\/')};</script><script>{read(HERE / 'pages.js')}</script></body></html>""", encoding="utf-8")
