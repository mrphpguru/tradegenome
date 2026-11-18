import json, sys, glob
from decimal import Decimal as D
from datetime import datetime, timezone, timedelta
IST = timezone(timedelta(hours=5, minutes=30))
def load(days):
    rows = {}
    for d in days:
        for line in open(f"D:/laragon/www/tradegenome/storage/bot-sentinel/live/1m/{d}.jsonl"):
            r = json.loads(line); rows[r["t"]] = r
    b = {}
    for t in sorted(rows):
        r = rows[t]; k = t - t % 180000
        o,h,l,c = (D(r[x]) for x in "ohlc")
        if k not in b: b[k] = [k,o,h,l,c,1]
        else:
            x=b[k]; x[2]=max(x[2],h); x[3]=min(x[3],l); x[4]=c; x[5]+=1
    m3 = [b[k] for k in sorted(b)]
    a = D(2)/D(6); e=None; em=[]
    for x in m3:
        e = x[4] if e is None else e + a*(x[4]-e); em.append(e)
    return m3, em
def ist(t): return datetime.fromtimestamp(t/1000, IST).strftime("%m-%d %H:%M")
