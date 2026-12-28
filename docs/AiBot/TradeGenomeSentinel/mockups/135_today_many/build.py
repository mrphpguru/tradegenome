"""Build drawing 135 from Sentinel's own tg.css and tgshell.js: python3 build.py <answer of /api/today.json> <out.html>.
The answer holds prices, so neither it nor the built page goes to git. The 40-strategy set below is made up."""
import json, pathlib, random, sys
from datetime import datetime, timedelta, timezone

HERE = pathlib.Path(__file__).parent
STATIC = HERE.parents[4] / "bots/tradegenome_sentinel/home/static"
hm = lambda ms: datetime.fromtimestamp(ms / 1000, timezone(timedelta(hours=5, minutes=30))).strftime("%H:%M")
venue = lambda k: "NSE" if k == "nifty" else "MCX" if k.startswith("mcx") else "Crypto"


def real(d):
    ms = []
    for m in d["markets"]:
        ts = [{"name": t["name"], "state": t["state"], "inr": t["inr"], "say": " ".join(x for x in (t["say"], t["ends"]) if x),
               "next": "Tue " + hm(t["next"]) if t.get("next") else None, "order": t.get("next") or 0} for t in m["trades"]]
        if "trade is open" in m["line"]:
            ts.append({"name": "EMA5", "state": "open", "inr": None, "side": "SELL", "say": "The strategy's trade is open."})
        own = {x["name"] for x in ts}
        for r in json.load(open(STATIC.parents[1] / "strategies/registry.json"))["strategies"]:  # the older strategies, each one live on this market
            if r["markets"].get(m["key"], {}).get("status") != "live" or m["key"] == "nifty":
                continue
            name = "EMA5" if r["engine"] == "ema5" else r["name"]
            done = next((f for f in d["feed"] if f["label"] == m["label"] and name in f["title"] and f["outcome"] in ("won", "lost")), None)
            if name not in own:
                ts.append({"name": name, "state": "over" if done else "waiting", "inr": None, "side": done and {"won": "target", "lost": "stop"}[done["outcome"]],
                           "say": done["text"].split(": ", 1)[-1] if done else "Waits for its signal."})
        ms.append({"label": m["label"], "x": venue(m["key"]), "price": m["price"], "dp": m["dp"], "change": m["change_pct"], "spark": m["spark"][::4], "genome": m["genome"], "trades": ts})
    lab = {m["label"]: m["x"] for m in ms}
    feed = [{"t": hm(f["at_ms"]), "x": lab.get(f["label"], "Crypto"), "title": f["title"], "money": f["money"], "text": f["text"],
             "tone": {"won": "go", "lost": "stop"}.get(f["outcome"], ""), "steps": [[hm(s["at_ms"]), s["text"]] for s in f["steps"]]} for f in d["feed"]]
    return {"time": hm(d["now_ms"]) + " IST", "verdict": d["verdict"], "spine": d["spine"], "markets": ms, "feed": feed}


def many():
    r = random.Random(4)
    kinds = {"RSI 52/32": "2 legs open. Ends when RSI closes above 52, now 47.8.", "Straddle, version 5": "2 legs open. Ends at 15:15 at the latest.", "EMA5 sell": "SELL, halfway to its target.",
             "Asia box breakout": "BUY, ends at 16:00 London time (21:30 IST).", "EMA buy 15M": "BUY, its stop follows the price.", "FVG after CHoCH": "SELL, halfway to its target.", "Trend line break": "BUY, its stop is at cost.",
             "Iron condor, weekly": "4 legs open. Held to the day before expiry.", "Strangle to expiry": "2 legs open. Held to the day before expiry.", "Call spread, monthly": "2 legs open. Held to the day before expiry.",
             "Opening range": "BUY, ends at 15:15 at the latest.", "Sweep and shift": "SELL, its stop is at cost.", "EMA200 trend line": "BUY, halfway to its target.", "Put spread, weekly": "2 legs open. Held to the day before expiry."}
    option = {k for k, v in kinds.items() if "legs" in v}
    clock = {"NSE": [("Tue 09:20", 3), ("Tue 09:40", 4)], "MCX": [("Today 17:00", 1), ("Tue 10:00", 5)], "Crypto": [("Today 18:30", 2), ("Tue 05:30", 2.5)]}
    book = [("NIFTY", "NSE", 25210.4, 2, -.31, "ooofwwwww"), ("BANK NIFTY", "NSE", 58120.0, 2, .12, "ofww"), ("MCX Natural gas", "MCX", 268.4, 2, -2.9, "ocw"),
            ("MCX Crude oil", "MCX", 7241.0, 0, 1.1, "ooww"), ("MCX Gold", "MCX", 128450.0, 0, -.4, "ow"), ("MCX Silver", "MCX", 151200.0, 0, -1.2, "ww"),
            ("GOLD", "Crypto", 3603.5, 2, -.68, "oofwww"), ("SILVER", "Crypto", 41.79, 2, -1.79, "ofww"), ("CRUDE", "Crypto", 81.33, 2, 1.19, "ww"),
            ("NATGAS", "Crypto", 2.891, 3, -3.38, "ww"), ("BTC", "Crypto", 97210.0, 0, .8, "w"), ("ETH", "Crypto", 3480.0, 0, .5, "w")]
    looks = {("NIFTY", 1): "₹310 from its loss limit", ("MCX Natural gas", 1): "Cannot run: no option price since 14:05"}
    ms, feed, order = [], [], 0
    for label, x, px, dp, ch, plan in book:
        ts, pick = [], r.sample([k for k in kinds if x != "Crypto" or k not in option], len(plan))
        if label == "NIFTY":
            pick[1], pick[0] = "Straddle, version 5", next(k for k in pick if k != "Straddle, version 5")
            pick = pick[:2] + [k for k in kinds if k not in pick[:2]][:len(plan) - 2]
        if "c" in plan:
            pick = ["EMA5 sell", "Strangle to expiry", "Opening range"]
        for i, c in enumerate(plan):
            t = {"name": pick[i], "state": {"o": "open", "f": "over", "w": "waiting", "c": "cant"}[c], "inr": None, "look": looks.get((label, i))}
            if c == "o":
                t["inr"] = -1690 if t["look"] else r.randint(-1400, 2600)
                t["say"] = kinds[t["name"]]
            elif c == "f":
                t["inr"] = r.randint(-2200, 2400); t["say"] = "Every leg closed. The trade is over." if t["name"] in option else "The trade is over."
                feed.append({"t": f"{r.randint(10, 13)}:{r.randint(10, 59)}", "x": x, "title": f"{label} {t['name']}", "money": ("−" if t["inr"] < 0 else "+") + f"₹{abs(t['inr']):,}", "text": "Every leg closed" if t["name"] in option else "The trade is over",
                             "tone": "stop" if t["inr"] < 0 else "go", "steps": [["09:40", "Trade started, 2 legs"], ["10:02", "Call leg stopped"], ["10:15", "Every leg closed"]] if t["name"] in option else [["09:40", "Trade started"]]})
            elif c == "c":
                t["say"] = "It starts again by itself when prices are back."
                feed.append({"t": "14:10", "x": x, "title": f"{label} {t['name']} cannot run", "money": None, "text": "No option price since 14:05", "tone": "stop", "steps": []})
            else:
                timed = r.random() < .5; t["say"] = "Waits for its start time." if timed else "Waits for its signal."
                if timed:
                    h, order = r.choice(clock[x]); t |= {"next": h, "order": order}
            if c == "o" and i == 0:
                feed.append({"t": f"{r.randint(9, 13):02d}:{r.randint(20, 59)}", "x": x, "title": f"{label} {t['name']} started", "money": None, "text": "The trade is open", "tone": "", "steps": []})
            ts.append(t)
        on = any(t["state"] == "open" for t in ts)
        ms.append({"label": label, "x": x, "price": px, "dp": dp, "change": ch, "spark": [px * (1 + r.uniform(-.004, .004)) for _ in range(30)], "genome": ["go"] * 5 if on else ["go", "", "", "", "go"], "trades": ts})
    feed.sort(key=lambda f: f["t"], reverse=True)
    n = sum(t["state"] == "open" for m in ms for t in m["trades"])
    total = sum(len(m["trades"]) for m in ms)
    assert total == 40, total
    word = {10: "Ten", 11: "Eleven", 12: "Twelve"}[n]
    look = ms[0]["trades"][1]["name"]; cant = ms[2]["trades"][1]["name"]
    return {"time": "14:32 IST", "verdict": {"tone": "hold", "lead": f"{word} strategy trades are open.", "emph": "Two need a look.",
            "sub": f"NIFTY {look} is ₹310 from its loss limit. MCX Natural gas {cant} cannot run: no option price since 14:05. The others follow their own rules."},
            "spine": [{"q": "Day", "a": "Normal", "w": "London", "tone": "go"}, {"q": "Focus", "a": f"{n} trades open", "w": "NSE 4 · MCX 4 · Crypto 3", "tone": "go"},
                      {"q": "Trust", "a": "Tested", "w": "all on paper", "tone": "go"}, {"q": "Trigger", "a": "One is near its end", "w": f"NIFTY {look}: ₹310 from its loss limit", "tone": "hold"},
                      {"q": "Self", "a": "Clear", "w": "nothing waits for your PIN", "tone": "go"}], "markets": ms, "feed": feed}


data = {"real": real(json.load(open(sys.argv[1]))), "many": many()}
f = data["many"]; print({x: sum(t["state"] == "open" for m in f["markets"] if m["x"] == x for t in m["trades"]) for x in ("NSE", "MCX", "Crypto")})
read = lambda p: p.read_text(encoding="utf-8")
pathlib.Path(sys.argv[2]).write_text(f"""<!doctype html><html lang="en" data-theme="light"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>Today with many strategies</title><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Geist:wght@400;500;600;700&family=Geist+Mono:wght@400;500;600&family=Instrument+Serif:ital@0;1&display=swap">
<style>{read(STATIC / 'tg.css')}{read(HERE / 'today_many.css')}</style></head><body><script>{read(STATIC / 'tgshell.js')}</script>
<script>const MOCK = {json.dumps(data, ensure_ascii=False).replace('</', '<\\/')};</script><script>{read(HERE / 'today_many.js')}</script></body></html>""", encoding="utf-8")
