"""Mockup 134 v3: Sentinel's own chart page (its files, unchanged apart from location.search) on a stand-in for the server."""
import sys, json, re, shutil
from pathlib import Path
R = Path('/home/user/tg-margin'); sys.path.insert(0, str(R))
O = Path('/home/user/m134s/out'); O.mkdir(exist_ok=True)
from bots.tradegenome_sentinel import session_catalog, appmap
S, H = R / 'bots/tradegenome_sentinel/viewer/static', R / 'bots/tradegenome_sentinel/home/static'
fix = lambda s: s.replace('location.search', '(window.__Q||"")')
for f in S.glob('*.js'):
    if f.name != 'strategies.js': (O / f.name).write_text(fix(f.read_text()))
(O / 'tgshell.js').write_text(fix((H / 'tgshell.js').read_text()))
al = fix(appmap.js()); a = 'return { inApp, base, at'; assert a in al
al = al.replace(a, 'if (!inApp && !window.TODAY) document.addEventListener("DOMContentLoaded", bar);\n  ' + a).replace('markets: onMarket,', 'markets: true,')
(O / 'applinks.js').write_text(al)
(O / 'session-catalog.js').write_text('const SESSION_CATALOG = ' + json.dumps(session_catalog.catalog(), ensure_ascii=False) + ';')
for f in ('story.css', 'sentinel-logo.svg'): shutil.copy(S / f, O / f)
h = fix((S / 'index.html').read_text())
theme = fix((H / 'tgtheme.js').read_text())
h = h.replace('<head>', '<head><script src="standin.js"></script><script>' + theme + '</script>', 1)
h = h.replace('<script src="story.js"></script>', '<link rel="stylesheet" href="added.css"><script src="added.js"></script><script src="story.js"></script>', 1)
h = h.replace('</body>', '</body>', 1)
(O / 'chart.html').write_text(h)
st = (O / 'story.js').read_text()
for a, c in [('    if (!P) return "";\n    const lp = livePaper();', '    if (!P) return "";\n    if (s.multi) return MULTI.html(s);\n    const lp = livePaper();'),
             ('(cur ? `<div class="stnowline', '(cur && !s.multi ? `<div class="stnowline'),
             ('S.paper ? 1 : 0}', 'S.paper ? 1 : 0}${MULTI.k}')]:
    assert a in st, a; st = st.replace(a, c)
a = 'if (v != null) label('; assert a in st
st = st.replace(a, 'if (s.multi && t * 1000 >= P.start_ms) label(`${ended ? "Result" : "P&L now"} ${inr(ended && P.net_inr != null ? P.net_inr : (MULTI.net(s) ?? MULTI.sum(P, Math.min(S.asOf * 1000, Date.now())).t))}${ended || MULTI.net(s) != null ? " after charges" : ""}`, 8, 14 + floatH(), PAL.k("ink"), false);\n        else if (v != null) label(')
(O / 'story.js').write_text(st)
ap = (O / 'app.js').read_text(); q = '</b>${pos}</span>'; assert q in ap
ap = ap.replace(q, '</b>${pos}${m.strat ? `<small class="mtr">● ${esc(m.strat)}</small>` : ""}</span>').replace('href="${AppLinks.at(m.port, "/")}"><span class="mkname">', 'href="${m.story ? "?story=" + m.story : AppLinks.at(m.port, "/")}"><span class="mkname">')
(O / 'app.js').write_text(ap)
t = fix((H / 'today.html').read_text()).replace('<head>', '<head><script>window.TODAY = 1</script><script src="standin.js"></script><script>' + theme + '</script>', 1).replace('<script src="tgshell.js">', '<script src="applinks.js"></script><script src="tgshell.js">', 1)
a = '${e(m.error ? "coach not read" : m.line)}'; assert a in t
t = t.replace(a, '${LINES(m.trades)}').replace('href="${e(at(m.port, "/?mode=live&view=trading"))}"', 'href="${m.story ? "?story=" + m.story : e(at(m.port, "/?mode=live&view=trading"))}"')
t = t.replace('</head>', '<link rel="stylesheet" href="added.css"><script src="added.js"></script></head>', 1)
t = t.replace('<title>Today · TradeGenome</title>', '<title>Sentinel coach with every trade</title><meta name="claude:search" content="A clickable drawing of the Sentinel Today page and chart page. The coach speaks about every open strategy trade; a tap switches to its chart or story, where each option leg and the total money move with the candles.">'); (O / 'index.html').write_text(t); shutil.copy(H / 'tg.css', O / 'tg.css'); shutil.copy(H / 'app-icon-192.png', O / 'app-icon-192.png')
for f in ('standin.js', 'added.js', 'added.css'):
    p = Path('/home/user/m134s') / f
    (O / f).write_text(p.read_text() if p.exists() else '')
