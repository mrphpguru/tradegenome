"""Builds data.js for drawing 140 from stored real prices. Prices never go in git."""
import json, os, datetime, sys
R = sys.argv[1] if len(sys.argv) > 1 else '/mnt/project-files/trade-view-140/'
f = lambda ms, p: datetime.datetime.fromtimestamp(ms / 1000 + 19800, datetime.timezone.utc).strftime(p)
hm = lambda ms: f(ms, '%I:%M %p').lstrip('0')
rs = lambda v: ('−' if v < 0 else '+') + '₹' + f'{abs(round(v)):,}'
D = {}
def last(rows, t):
    r = rows[0]
    for x in rows:
        if x[0] <= t: r = x
    return r
# --- his RSI 52/32 v0.1
S = json.load(open(R + 'story.json')); S = S.get('story', S); P = S['position']; N = json.load(open(R + 'now.json')); V = N['versions'][0]
C = json.load(open(R + 'candles.json')); C = C if isinstance(C, list) else C.get('candles') or C.get('bars') or C['rows']
def ms(x): return x if isinstance(x, (int, float)) and x > 1e11 else x * 1000 if isinstance(x, (int, float)) else int(datetime.datetime.fromisoformat(x.replace('Z', '+00:00')).timestamp() * 1000)
C = [[ms(c[0]), *map(float, c[1:5])] if isinstance(c, list) else [ms(c.get('t') or c.get('time')), *(float(c.get(k) or c.get(k[0])) for k in ('open', 'high', 'low', 'close'))] for c in C]
C = [c for c in C if c[0] >= P['start_ms'] - 4 * 3600_000][-42:]
now = C[-1][0] + 3600_000; sold, hed = V['legs'][0], V['legs'][1]
if sold['role'] != 'sold': sold, hed = hed, sold
spot0 = last(P['nifty'], P['start_ms'])[1]; spot = C[-1][4]
rsi = [[r[1], r[2]] for r in N['rsi']]; net = V['net_inr']
pl = lambda l, p: (l['open_px'] - p if l['role'] == 'sold' else p - l['open_px']) * 65
def day_net():
    out, seen = [], []
    for c in C:
        d = f(c[0], '%d %b')
        if d not in seen: seen.append(d)
    for d in seen:
        t = max(c[0] for c in C if f(c[0], '%d %b') == d) + 900_000
        if t < P['start_ms']: continue
        out.append([d, sum(pl(l, last(l['prices'], t)[1]) for l in P['legs'])])
    out[-1][1] = net
    return out
K = lambda x: f'{x:,.0f}'
diff = spot - spot0; R0 = last(rsi, P['start_ms'])[1]; R1 = rsi[-1][1]
print('rsi', f(P['start_ms'], '%d %b %H:%M'), spot0, spot, net, R0, R1)
D['rsi'] = dict(pick=1, name='RSI 52/32, version 0.1', sub=f"2 legs open · paper · since {f(P['start_ms'], '%d %b')}", kind='dir', up=1, pnl=net, live='LIVE', tf=3600000, tfn='1H', tfs=['5M', '15M', '1H', '4H'],
    say=(f"Losing now. NIFTY is {K(abs(diff))} points {'below' if diff < 0 else 'above'} where the trade began" + (', so the put you sold costs more.' if diff < 0 else ', but the put you sold still costs more than you got for it.')),
    start=P['start_ms'], now=now, spot0=spot0, spot=spot, candles=C, strikes=[dict(strike=sold['strike'], main=1, say=f"Sold put {K(sold['strike'])}")], levels=[], below=1,
    marks=[dict(n=1, ms=P['start_ms'], k='', tip='open')], tips=dict(open=f"{f(P['start_ms'], '%d %b')}, {hm(P['start_ms'])}: the trade began. Sold the {K(sold['strike'])} put at ₹{sold['open_px']:.2f}, bought the {K(hed['strike'])} put at ₹{hed['open_px']:.2f} as insurance.", strike=f"The put you sold. NIFTY ending under {K(sold['strike'])} would make it cost much more."),
    end=dict(title=f"Ends the trade: RSI below 32 at an hour's close. Now {R1:.1f}", lo=24, hi=62, step=1, rows=rsi, lines=[[32, '32 ends', 'k']]),
    legs=[dict(name=f"Sold {K(sold['strike'])} put", what='cheaper is good', px=f"₹{sold['open_px']:.1f} → ₹{sold['price']:.1f}", pnl=pl(sold, sold['price'])), dict(name=f"Bought {K(hed['strike'])} put", what='your insurance', px=f"₹{hed['open_px']:.1f} → ₹{hed['price']:.1f}", pnl=pl(hed, hed['price']))],
    peek='how it began, where it is, what comes next', 
    story=[dict(when=f(P['start_ms'], '%d %b, ') + hm(P['start_ms']), t='RSI closed above 52', p='The rule reads this as strength: it expects NIFTY not to fall much.'),
           dict(when='Same time', t='Two options, one trade', p=f"Sold the {K(sold['strike'])} put for ₹{sold['open_px'] * 65:,.0f}. Bought the {K(hed['strike'])} put for ₹{hed['open_px'] * 65:,.0f}, which pays back a part if NIFTY falls hard."),
           dict(when='Now', k='now', t=f'{rs(net)} after charges', p=f"NIFTY is {K(abs(diff))} points {'lower' if diff < 0 else 'higher'} than at the start. The sold put lost {rs(pl(sold, sold['price']))[1:]}, the insurance gave back {rs(pl(hed, hed['price']))[1:]}."),
           dict(when='Next', k='next', t="The rule looks again at every hour's close", p=f'RSI under 32: both legs close together. RSI is {R1:.1f}. Until then there is nothing for you to do.')])
v2 = N['versions'][1] if len(N['versions']) > 1 else None
# --- the straddle of 28 Dec at 10:03, stored real prices
d = json.load(open('/home/user/t116/nifty.json')); Q = [v for k, v in d['stories'].items() if 'v69' in k][0]['position']; T = Q['start_ms'] + 23 * 60_000
m1 = [c for c in d['m1'] if Q['start_ms'] - 15 * 60_000 <= c[0] < T]; at = lambda t: last(m1, t)
def qpl(l, t):
    if t < l['open_ms']: return 0
    p = l['close_px'] if l['close_ms'] <= t else last(l['prices'], t)[1]
    return (l['open_px'] - p) * 65
ser = [[t, sum(qpl(l, t) for l in Q['legs'])] for t in range(Q['start_ms'], T + 1, 60_000)]; a, b, c = Q['legs']; pn = ser[-1][1]; s0 = at(Q['start_ms'] - 60_000)[4]
print('straddle', ser[-1], s0, m1[-1][4])
D['straddle'] = dict(name='Straddle, version 5', kind='mid', pnl=pn, live='28 Dec, 10:03', tf=60000, tfn='1M', tfs=['1M', '3M', '5M', '15M'],
    say=f"{'Losing' if pn < 0 else 'Winning'} now. The call hit its stop at {hm(a['close_ms'])} and was sold again at {hm(b['open_ms'])}.", start=Q['start_ms'], now=T, spot0=s0, spot=m1[-1][4], candles=m1, strikes=[dict(strike=25250, main=1, say='Sold call and put 25,250')], levels=[],
    marks=[dict(n=1, ms=Q['start_ms'], k='', tip='open'), dict(n=2, ms=a['close_ms'], k='bad', tip='stop'), dict(n=3, ms=b['open_ms'], k='', tip='again')],
    tips=dict(open=f"{hm(Q['start_ms'])}: sold the call at ₹{a['open_px']:.2f} and the put at ₹{c['open_px']:.2f}.", stop=f"{hm(a['close_ms'])}: the call hit its stop at ₹{a['close_px']:.2f} and closed. The put stayed open, so the trade went on.", again=f"{hm(b['open_ms'])}: the call came back to its first price and was sold again at ₹{b['open_px']:.2f}.", strike='Both options were sold at this strike.'),
    end=dict(title='Ends the trade: 3:15, or one of these two money lines', lo=-2500, hi=3500, rows=ser, lines=[[3000, '+₹3,000', 'g'], [-2000, '−₹2,000', 'lo'], [0, '₹0', '']]),
    legs=[dict(name='Sold 25,250 call', what=f'1 stop, sold again', px=f"₹{b['open_px']:.1f} → ₹{last(b['prices'], T)[1]:.1f}", pnl=qpl(a, T) + qpl(b, T)), dict(name='Sold 25,250 put', what='open since the start', px=f"₹{c['open_px']:.1f} → ₹{last(c['prices'], T)[1]:.1f}", pnl=qpl(c, T))],
    peek='3 steps so far, what comes next',
    story=[dict(when=hm(Q['start_ms']), t='Sold a call and a put at 25,250', p='The trade earns when NIFTY stays near this price.'), dict(when=hm(a['close_ms']), k='bad', t=f'The call hit its stop, {rs(qpl(a, T))}', p='Only the call closed. The put was still open, so the trade went on.'), dict(when=hm(b['open_ms']), t='The call was sold again', p=f"Its price came back to ₹{a['open_px']:.2f}, the first one."), dict(when='Now', k='now', t=f'{rs(pn)} before charges', p='Two legs open.'), dict(when='Next', k='next', t='What can end it', p='The clock at 3:15, a loss of ₹2,000 or a profit of ₹3,000 on all legs together.')])
json.dump(D, open('/tmp/m140.json', 'w')); open('data.js', 'w').write('window.DATA = ' + json.dumps(D, ensure_ascii=False) + ';\n')
