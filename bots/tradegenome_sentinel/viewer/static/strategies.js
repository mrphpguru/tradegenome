// Sentinel · Strategies (49_STRATEGY_TRACKING.md): every tracked strategy per market, measured three times —
// backtest (the live engine's code on the stored history), paper (the same code on the live recorder's candles after
// the backtest data ends) and real (your journal trades linked to the paper trade they follow). Read-only.
"use strict";
const $app = document.getElementById("app");
const q = new URLSearchParams(location.search);
const esc = (s) => String(s ?? "").replace(/[&<>"]/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;" }[c]));
const IST = 5.5 * 3600e3;
const day = (ms) => new Date(ms + IST).toISOString().slice(0, 10);
const dt = (ms) => { const s = new Date(ms + IST).toISOString(); return `${s.slice(8, 10)}-${s.slice(5, 7)} ${s.slice(11, 16)}`; };
const usd = (v, cur) => (v == null ? "—" : `<span class="${+v > 0 ? "pos" : +v < 0 ? "neg" : ""}">${+v < 0 ? "−" : "+"}${cur || UNITS.cur || "$"}${Math.abs(+v).toFixed(2)}</span>`);
let UNITS = { dp: 2, size: "0.40 lots", fee: "0.01 %" };
const pts = (v) => (v == null ? "—" : `<span class="${+v > 0 ? "pos" : +v < 0 ? "neg" : ""}">${+v > 0 ? "+" : +v < 0 ? "−" : ""}${Math.abs(+v).toFixed(UNITS.dp)}</span>`);
const pct = (v) => (v == null ? "—" : `${(+v).toFixed(1)} %`);
const STATUS = { live: "live", shadow: "shadow", testing: "testing", "not tested": "nt" };
const pill = (s) => `<span class="pill ${STATUS[s] || "nt"}">${esc(s)}</span>`;
const light = (h) => (h ? `<span class="light l-${h.level}" title="${esc(h.text)}"></span>` : "");

async function get(url) {
  const r = await fetch(url);
  const d = await r.json();
  if (!r.ok || d.error) throw new Error(d.error || `HTTP ${r.status}`);
  return d;
}

// ---- report period (owner 5 Dec 2026): Since live (default) · Today · Yesterday · This week · Last week · This month ·
// Last month · a day range. The market's own trading day (CoinDCX 05:30 → 05:30 IST, NSE to 15:30); the page remembers
// the last choice on this device. Every card below follows it; the backtest stays the yardstick.
const PERIODS = [["since-live", "Since live"], ["today", "Today"], ["yesterday", "Yesterday"], ["this-week", "This week"],
  ["last-week", "Last week"], ["this-month", "This month"], ["last-month", "Last month"]];
const PKEY = "tg.strategies.period";
const PER = (() => {
  let p = { period: q.get("period") || "", from: q.get("from") || "", to: q.get("to") || "" };
  if (!p.period) { try { p = JSON.parse(localStorage.getItem(PKEY) || "null") || { period: "since-live" }; } catch (e) { p = { period: "since-live" }; } }
  if (!PERIODS.some(([k]) => k === p.period) && p.period !== "custom") p = { period: "since-live" };
  try { localStorage.setItem(PKEY, JSON.stringify(p)); } catch (e) { /* private mode */ }
  return p;
})();
const perQuery = (p = PER) => (p.period === "since-live" ? "" : `period=${p.period}` + (p.period === "custom" ? `&from=${p.from}&to=${p.to || p.from}` : ""));
const withPer = (url, p = PER) => { const x = perQuery(p); return x ? `${url}${url.includes("?") ? "&" : "?"}${x}` : url; };
if (perQuery() && !q.get("period")) history.replaceState(null, "", withPer(location.pathname + location.search));

function periodBar(dayEnd) {
  const here = "strategies?" + [...q.entries()].filter(([k]) => !["period", "from", "to", "mf", ...FK].includes(k)).map(([k, v]) => `${k}=${encodeURIComponent(v)}`).join("&");
  const go = (p) => withPer(here, p);
  const btn = ([k, label]) => `<a class="${PER.period === k ? "on" : ""}" href="${esc(go({ period: k }))}" data-per="${k}">${label}</a>`;
  return `<div class="tabs" style="align-items:center">${PERIODS.map(btn).join("")}` +
    `<span style="display:inline-flex;gap:4px;align-items:center;font-size:13px">From <input type="date" id="perFrom" value="${esc(PER.from)}"> to <input type="date" id="perTo" value="${esc(PER.to)}">` +
    ` <a class="${PER.period === "custom" ? "on" : ""}" href="#" id="perGo">Show</a></span>` +
    `${dayEnd ? `<small class="mute">a day = ${esc(dayEnd)} → ${esc(dayEnd)} IST</small>` : ""}</div>`;
}

function wirePeriodBar() {
  document.querySelectorAll("[data-per]").forEach((a) => (a.onclick = () => { try { localStorage.setItem(PKEY, JSON.stringify({ period: a.dataset.per })); } catch (e) { /* */ } }));
  const goBtn = document.getElementById("perGo");
  if (!goBtn) return;
  goBtn.onclick = (ev) => {
    ev.preventDefault();
    const f = document.getElementById("perFrom").value, t = document.getElementById("perTo").value || f;
    if (!f) return;
    const p = { period: "custom", from: f, to: t };
    try { localStorage.setItem(PKEY, JSON.stringify(p)); } catch (e) { /* */ }
    const keep = [...q.entries()].filter(([k]) => !["period", "from", "to"].includes(k)).map(([k, v]) => `${k}=${encodeURIComponent(v)}`).join("&");
    location.href = withPer("strategies?" + keep, p);
  };
}

const Rv = (v) => (v == null ? "—" : `<span class="${v > 0 ? "pos" : v < 0 ? "neg" : ""}">${v > 0 ? "+" : v < 0 ? "−" : ""}${Math.abs(+v).toFixed(2)}R</span>`);
const wday = (iso) => new Date(iso + "T12:00:00Z").toUTCString().slice(0, 11);

// ---- list ----------------------------------------------------------------------------------------------------------

async function list() {
  const d = await get(withPer("/api/strategies"));
  document.title = "Sentinel · Strategies";
  // ?grid=1: the table by date range; without it the address leads to the one Strategies page on the home server (mockup 136)
  const only = d.markets.find((m) => m.key === q.get("only")), mk = only ? [only] : d.markets;
  if (only) {
    d.cards = d.cards.filter((c) => c.market.key === only.key);
    d.strategies = d.strategies.filter((s) => d.cards.some((c) => c.id === s.id && c.status && c.status !== "not tested"));
  }
  const head = `<tr><th style="width:220px">Strategy</th>${mk.map((m) => `<th>${esc(m.label)} <span class="pill ${m.state === "connected" ? "live" : m.state}">${m.state === "connected" ? "connected" : m.state === "branch" ? "on branch" : "planned"}</span><div class="tag">${esc(m.note)}</div></th>`).join("")}</tr>`;
  const rows = d.strategies.map((s) => {
    const cells = mk.map((m) => {
      const c = d.cards.find((x) => x.id === s.id && x.market.key === m.key) || {};
      const href = withPer(`strategies?id=${encodeURIComponent(s.id)}&market=${m.key}`);
      if (c.error) return `<td data-m="${esc(m.label)}"><a class="cell" href="${href}">${pill(c.status)}<div class="n neg">${esc(c.error)}</div></a></td>`;
      if (!c.backtest && !(c.paper && c.word)) return `<td data-m="${esc(m.label)}" class="${c.status && c.status !== "not tested" ? "" : "untested"}"><a class="cell" href="${href}">${pill(c.status || "not tested")}<div class="n">no backtest on this market yet</div></a></td>`;
      const p = c.paper || {}, b = c.backtest || {}, r = c.real || {};
      return `<td data-m="${esc(m.label)}"><a class="cell" href="${href}">${light(c.health)}${pill(c.status)} <small class="mute">${c.since ? `since ${esc(c.since)}` : ""}</small>` +
        `<div class="n">${esc(c.health ? c.health.text : "")}</div>` +
        `<div class="n">Backtest <b>${b.trades ?? "—"}</b> · ${pct(b.win_pct)} · ${c.word ? usd(b.avg_pts, c.cur) : `${pts(b.avg_pts)} pts`}/trade</div>` +
        `<div class="n">Paper live <b>${p.trades || 0}</b> · ${pct(p.win_pct)} · ${usd(p.net_usd, c.cur)}</div>` +
        (c.period ? `<div class="n"><b>${esc(c.period.label)}</b>: ${c.period.error ? esc(c.period.error) : `<b>${c.period.stats.trades}</b> · ${pct(c.period.stats.win_pct)} · ${Rv(c.period.stats.total_r)} · ${usd(c.period.stats.net_usd, c.cur)}`}</div>` : "") +
        `<div class="n">Real ${r.error ? `<span class="neg">${esc(r.error)}</span>` : r.trades != null ? `<b>${r.linked}</b> linked of ${r.trades} journal trades` : "—"}</div></a></td>`;
    }).join("");
    const home = (d.cards.find((x) => x.id === s.id && x.status === "live") || d.cards.find((x) => x.id === s.id && x.status !== "not tested") || { market: { key: "xau" } }).market.key;
    return `<tr><td><a href="${withPer(`strategies?id=${encodeURIComponent(s.id)}&market=${home}`)}"><b>${esc(s.name)}</b></a> <span class="pill">${esc(ver(s))}</span> <small class="mute">${esc(s.timeframe)}</small>` +
      `<div class="tag" style="margin-top:6px">${esc(s.idea)}</div></td>${cells}</tr>`;
  }).join("");
  $app.innerHTML = periodBar((d.cards.find((c) => c.period) || { period: {} }).period.day_end) + periodSummary(d) + `<div class="card"><h2>Strategies tracked in Sentinel${only ? `: ${esc(only.label)} <small><a href="${withPer("strategies?grid=1")}">show every market</a></small>` : ""}</h2><table class="matrix">${head}${rows}</table>` +
    `<p class="mute"><small>New strategies are added to <code>bots/tradegenome_sentinel/strategies/registry.json</code> when they get a live engine; ideas and backtests live in the strategy library.</small></p></div>` +
    `<div class="card"><h2>How a strategy is tracked</h2><div class="tracks">` +
    `<div><b>1 · Backtest</b> <span class="mute">(expected)</span><br><small class="mute">The live engine's own code run over the stored history: win %, average points, stop size, trades a week, worst drawdown and losing run.</small></div>` +
    `<div><b>2 · Paper live</b> <span class="mute">(the rule on today's market)</span><br><small class="mute">The same code on the live recorder's candles after the backtest data ends. Gap 1 → 2 = <b>the market changed</b>.</small></div>` +
    `<div><b>3 · Real</b> <span class="mute">(what you did)</span><br><small class="mute">Your journal trades, linked to the signal they follow (same side, within 6 minutes). Gap 2 → 3 = <b>execution</b>: skipped signals, slippage, early exits.</small></div>` +
    `</div><p class="mute"><small><span class="light l-ok"></span>in line · <span class="light l-early"></span>too early (fewer than 10 trades) · <span class="light l-watch"></span>watch: something differs · <span class="light l-alert"></span>outside the backtest range: stop and review</small></p></div>`;
  wirePeriodBar();
}

// The period over every live strategy × market: the rule's trades (paper, after fees) and your journal trades.
const WHERE = { within: "within the backtest's range", below: '<span class="neg">below the backtest\'s range</span>', above: '<span class="pos">above the backtest\'s range</span>' };
function periodSummary(d) {
  const cs = d.cards.filter((c) => c.period && !c.period.error);
  if (!cs.length) return "";
  const p0 = cs[0].period, tot = { n: 0, w: 0, r: 0, u: {} };
  const rows = cs.map((c) => {
    const s = c.period.stats, e = c.period.expected;
    tot.n += s.trades; tot.w += s.wins || 0; tot.r += s.total_r || 0; tot.u[c.cur || "$"] = (tot.u[c.cur || "$"] || 0) + (s.net_usd || 0);
    return `<tr><td style="text-align:left"><a href="${withPer(`strategies?id=${encodeURIComponent(c.id)}&market=${c.market.key}`)}">${esc(c.name)}</a><small class="mute onphone">${esc(c.market.label)}</small></td><td class="offphone" style="text-align:left">${esc(c.market.label)}</td>` +
      `<td>${s.trades ? `<a class="mtap" href="${withPer(`strategies?id=${encodeURIComponent(c.id)}&market=${c.market.key}&list=paper&res=done`)}">${s.trades} ›</a>` : s.open ? "" : 0}${s.open ? `<b class="pos">${s.trades ? " + " : ""}${s.open} open</b>` : ""}</td><td class="offphone">${s.trades ? `${s.wins} · ${pct(s.win_pct)}` : "—"}</td><td class="offphone">${Rv(s.total_r)}</td><td>${usd(s.net_usd, c.cur)}</td>` +
      `<td style="text-align:left">${!s.trades ? `<span class="mute">${s.open ? "the trade is open" : "no trade"}</span>` : c.period.early ? `<span class="mute">too few to judge</span>${e ? ` · ${WHERE[e.where]}` : ""}` : e ? WHERE[e.where] : ""}</td>` +
      `<td>${c.period.real && c.period.real.trades ? `${c.period.real.linked} of ${c.period.real.trades}` : '<span class="mute">—</span>'}</td></tr>`;
  }).join("");
  const range = p0.first === p0.last ? wday(p0.first) : `${wday(p0.first)} → ${wday(p0.last)}`;
  return `<div class="card"><h2>${esc(p0.label)} <small class="mute">${esc(range)} · trading days ${esc(p0.day_end)} → ${esc(p0.day_end)} IST</small></h2><div class="scroll"><table>` +
    `<tr><th style="text-align:left">Strategy</th><th class="offphone" style="text-align:left">Market</th><th>Trades</th><th class="offphone">Won</th><th class="offphone">R</th><th>Net</th><th style="text-align:left">Against the backtest</th><th>Your trades linked</th></tr>${rows}` +
    `<tr><th style="text-align:right">All</th><th class="offphone"></th><th>${tot.n}</th><th class="offphone">${tot.n ? `${tot.w} · ${pct((100 * tot.w) / tot.n)}` : "—"}</th><th class="offphone">${Rv(Math.round(tot.r * 100) / 100)}</th><th>${Object.entries(tot.u).map(([cur, v]) => usd(v, cur)).join(" · ") || "—"}</th><th></th><th></th></tr></table></div>` +
    `<p class="mute"><small>The rule's own trades (paper, after fees) whose entry falls in the period; a trade counts on the trading day of its entry. “Against the backtest” = where the period's total sits in the backtest's usual range for that many trades (95 %). Money is at each strategy's own size, so compare markets in R.</small></p></div>`;
}

// ---- one strategy on one market ------------------------------------------------------------------------------------

// ---- one strategy (mockup 49, owner 6 Dec 2026: "the full page is options, nothing real to see — need compact design")
// One template for every strategy: a one-line header, two small dropdowns (market, period), then the real things —
// health, position now, backtest · paper · real, versions, latest trades — and every other card folded below.
const fold = (title, hint, html, open = false, id = "") => (html ? `<details class="fold"${id ? ` id="${id}"` : ""}${open ? " open" : ""}><summary><b>${esc(title)}</b>${hint ? `<span>${esc(hint)}</span>` : ""}</summary>${html}</details>` : "");
const money = (v) => (v == null ? '<span class="mute">—</span>' : usd(v));
// first-screen figures (compact: they must fit a phone): ₹ without paise and Indian grouping; $ with cents under 1,000
const m0 = (v, neg = false) => {
  if (v == null) return '<span class="mute">—</span>';
  const cur = UNITS.cur || "$", a = Math.abs(+v), x = neg ? -a : +v;
  const n = cur === "₹" ? Math.round(a).toLocaleString("en-IN") : a < 1000 ? a.toFixed(2) : Math.round(a).toLocaleString("en-US");
  return `<span class="${x > 0 ? "pos" : x < 0 ? "neg" : ""}">${x < 0 ? "−" : x > 0 ? "+" : ""}${cur}${n}</span>`;
};
const p0 = (v) => (v == null ? '<span class="mute">—</span>' : `${Math.round(+v)}%`);
const ver = (s) => (s.number ? `version ${s.number}` : `v${s.version}`);  // a builder rule by its own version number
const unitWord = () => UNITS.word || "pts";  // option rules count rupees, not points
const sideWord = (x) => (x.side === "short" ? "▼ SELL" : x.side === "long" ? "▲ BUY" : esc(String(x.side).toUpperCase()));
const family = (n) => String(n).replace(/\s+v\d+(\.\d+)*$/, "");

function tradeLink(engine, x, market) {
  const h = storyOf(engine, x, market);
  return h ? `<a class="sty" href="${esc(h)}">story ↗</a>` : "";
}

function headerLine(s, d) {
  const market = q.get("market") || "xau";
  const info = "backtest vs live paper vs your real trades · research only, never an order" + (d.computed_ms ? ` · updated ${dt(d.computed_ms).slice(6)} IST` : "");
  return `<div class="sh"><a href="${AppLinks.home(`/strategies?market=${encodeURIComponent(market)}`)}" class="back">‹ Strategies</a><h2>${esc(family(s.name))}</h2>` +
    `<span class="pill">${esc(ver(s))}</span>${pill(d.market_status.status)}` +
    `${d.market_status.since ? `<span class="mute since">since ${esc(d.market_status.since)}</span>` : ""}` +
    `<button type="button" class="info" title="${esc(info)}" aria-label="${esc(info)}">i</button></div>`;
}

function selectors(s, d, reg, id, market) {
  const tested = reg.markets.filter((m) => ((s.markets[m.key] || {}).status || "not tested") !== "not tested");
  const untested = reg.markets.filter((m) => !tested.includes(m));
  const mk = `<details class="dd"><summary><span class="mute">Market</span> <b>${esc(d.market.label)}</b> ▾</summary><div class="menu">` +
    tested.map((m) => `<a class="${m.key === market ? "on" : ""}" href="${withPer(`strategies?id=${encodeURIComponent(id)}&market=${m.key}`)}">${esc(m.label)} · ${esc((s.markets[m.key] || {}).status)}</a>`).join("") +
    (untested.length ? `<small>Not tested on ${untested.map((m) => esc(m.label)).join(", ")}</small>` : "") + `</div></details>`;
  const here = "strategies?" + [...q.entries()].filter(([k]) => !["period", "from", "to", "mf", ...FK].includes(k)).map(([k, v]) => `${k}=${encodeURIComponent(v)}`).join("&");
  const cur = PER.period === "custom" ? `${PER.from} → ${PER.to || PER.from}` : (PERIODS.find(([k]) => k === PER.period) || PERIODS[0])[1];
  const per = `<details class="dd"><summary><span class="mute">Period</span> <b>${esc(cur)}</b> ▾</summary><div class="menu">` +
    PERIODS.map(([k, label]) => `<a class="${PER.period === k ? "on" : ""}" href="${esc(withPer(here, { period: k }))}" data-per="${k}">${label}</a>`).join("") +
    `<small>Custom range${d.period && d.period.day_end ? ` · a day = ${esc(d.period.day_end)} → ${esc(d.period.day_end)} IST` : ""}</small>` +
    `<div class="range"><input type="date" id="perFrom" value="${esc(PER.from)}" aria-label="From"><input type="date" id="perTo" value="${esc(PER.to)}" aria-label="To"><a href="#" id="perGo">Show</a></div></div></details>`;
  return `<div class="sel">${mk}${per}</div>`;
}

function healthLine(h) {
  if (!h) return "";
  return `<div class="card hl"><span class="light l-${h.level}"></span><div><b>${esc(h.text)}</b>` +
    (h.checks && h.checks.length ? `<details class="hlx"><summary>${h.checks.length} check${h.checks.length > 1 ? "s" : ""}</summary><ul class="checks">${h.checks.map((c) => `<li><span class="light l-${c.level}"></span>${esc(c.text)}</li>`).join("")}</ul><small>${tap("The paper trades these checks read ›", { list: "paper", res: "done" })}</small></details>` : "") + `</div></div>`;
}

// an open options position: its latest real prices and P&L, from the story engine (one owner: rsi5232.position_now — each
// option's newest fill / NSE close / capture / live Kotak quote, never filled in)
async function optionsNow(x) {
  try {
    const d = await get(`/api/story?id=${encodeURIComponent(`rsi5232|${x.key}`)}`);
    return d.story && d.story.position && d.story.position.now;
  } catch (e) { return null; }
}

function nowLegs(n) {
  const lot = qtyOf(), src = (l) => {
    const t = new Date(l.at_ms + IST).toISOString();
    return l.closed && l.src === "fill" ? `closed ${t.slice(8, 10)}-${t.slice(5, 7)}` : l.src === "fill" ? `opened ${t.slice(8, 10)}-${t.slice(5, 7)} ${t.slice(11, 16)}`
      : l.src === "NSE close" ? `NSE close ${t.slice(8, 10)}-${t.slice(5, 7)}` : `${String(l.src).startsWith("kotak") ? "live Kotak" : "live SmartAPI"} ${t.slice(11, 16)}`;
  };
  return n.legs.map((l) => `<div class="leg${l.closed ? " shut" : ""}"><span class="tag ${l.role === "sold" ? "sell" : "buy"}">${esc(l.tag)}</span><b>${esc(l.name)}</b>` +
    `<span class="m">in ${(+l.open_px).toFixed(2)} → ${l.closed ? "out" : "now"} <b>${(+l.price).toFixed(2)}</b> <small>${esc(src(l))}</small></span>` +
    `<span class="m">${pts(l.pnl_pts)} pts · ${m0(l.pnl_pts * lot)}</span></div>`).join("") +
    `<div class="pnl"><span>P&amp;L now <small class="mute">before charges</small></span><b>${m0(n.pnl_inr)}</b><small class="mute">${pts(n.pnl_pts)} pts × ${lot}</small></div>`;
}

async function positionCard(p, engine, market, quick) {  // quick: the stored prices, without asking for a live one
  const open = p ? p.setups.filter((x) => x.status === "open" && !x.skipped) : [];
  if (!quick && engine === "rsi5232" && open.length && open[0].key) {
    const n = await optionsNow(open[0]);
    if (n) {
      return `<div class="card"><h2>Position now</h2><div class="ph"><b>${esc(open[0].side.toUpperCase())}</b> since ${dt(open[0].entry_ms)} IST ${tradeLink(engine, open[0], market)}</div>${nowLegs(n)}</div>`;
    }
  }
  let body;
  if (!open.length) {
    const last = p && p.setups.find((x) => x.status === "win" || x.status === "loss");
    body = `<div class="flat">Flat · waiting for the next signal${last ? `<small>Last trade closed ${dt(last.exit_ms)} IST: ${UNITS.word ? m0(+last.net_pts) : `${pts(last.net_pts)} pts`}</small>` : ""}</div>`;
  } else {
    body = open.map((x) => {
      const legs = (x.legs || []).filter((l) => !l.close_ms);
      const head = `<div class="ph"><b>${esc(x.side === "short" ? "SELL" : x.side === "long" ? "BUY" : String(x.side).toUpperCase())}</b> since ${dt(x.entry_ms)} IST ${tradeLink(engine, x, market)}</div>`;
      if (legs.length) {
        return head + legs.map((l) => `<div class="leg"><span class="tag ${l.role === "sold" ? "sell" : "buy"}">${l.role === "sold" ? "SOLD" : "BOUGHT"}</span>` +
          `<b>${l.strike == null ? "" : esc(Number(l.strike).toLocaleString("en-IN"))} ${esc(l.typ)} · ${esc(l.expiry)}</b><span class="m">in ${l.open_px == null ? "—" : (+l.open_px).toFixed(2)}${l.open_how ? ` (${esc(l.open_how)})` : ""}</span></div>`).join("") +
          (x.now_inr != null ? `<div class="pnl"><span>P&amp;L now <small class="mute">after charges</small></span><b>${m0(x.now_inr)}</b></div>` : "") +
          `<p class="mute"><small>Price now and P&amp;L: open the story (its position box follows the live prices).</small></p>`;
      }
      return head + `<div class="kv"><span>Entry</span><b>${esc(x.entry ?? "—")}</b><span>Stop</span><b>${esc(x.stop ?? "—")}</b><span>Target</span><b>${esc(x.target ?? "—")}</b></div>`;
    }).join("");
  }
  return `<div class="card"><h2>Position now</h2>${body}</div>`;
}

function numbersCard(b, p, real) {
  const B = (b && b.stats) || {}, L = (p && p.since_live) || {}, cur = UNITS.cur || "$";
  const fall = (x) => (x.worst_dd_usd == null ? '<span class="mute">—</span>' : m0(x.worst_dd_usd, true));
  const row = (label, x, f) => `<tr><td>${label}</td><td>${tap(`${x.trades ?? 0} ›`, f, x.trades ?? 0)}</td><td>${x.trades ? p0(x.win_pct) : '<span class="mute">—</span>'}</td><td>${x.trades ? m0(x.net_usd) : '<span class="mute">—</span>'}</td><td>${x.trades ? fall(x) : '<span class="mute">—</span>'}</td></tr>`;
  const realRow = real && !real.error ? `<tr><td>Your real</td><td>${tap(`${real.trades ?? 0} ›`, { list: "real" }, real.trades ?? 0)}</td><td colspan="3" class="mute" style="text-align:right">${tap(`${real.linked ?? 0} follow a signal`, { list: "real", follow: "yes" }, real.linked ?? 0)}</td></tr>` : "";
  return `<div class="card"><h2>Backtest · paper · real <small class="mute">${esc(UNITS.size)}, after fees</small></h2><table class="nums">` +
    `<tr><th></th><th>Trades</th><th>Win</th><th>Net</th><th>Worst fall</th></tr>${b ? row("Backtest", B, { list: "bt", res: "done" }) : ""}${p ? row("Paper", L, { list: "paper", res: "done", since: p.since_ms ? 1 : "" }) : ""}${realRow}</table>` +
    (b ? `<p class="mute"><small>Backtest ${day(b.data.from_ms)} → ${day(b.data.to_ms)}${b.periods ? " · " + Object.entries(b.periods).map(([k, v]) => tap(`${esc(k.split(" (")[0])} ${m0(v.net_usd)}`, v.from_ms != null ? { list: "bt", res: "done", lo: v.from_ms, hi: v.to_ms, lbl: k.split(" (")[0] } : null, v.trades)).join(" · ") : ""}</small></p>` : "") + `</div>`;
}

async function versionsCard(s, market, reg) {
  const sib = reg.strategies.filter((x) => family(x.name) === family(s.name));  // the list has no markets: each detail says
  if (sib.length < 2) return "";
  const rows = await Promise.all(sib.map(async (x) => {
    try {
      const d = await get(withPer(`/api/strategies/detail?id=${encodeURIComponent(x.id)}&market=${encodeURIComponent(market)}`));
      const B = (d.baseline && d.baseline.stats) || {}, L = (d.paper && d.paper.since_live) || {};
      return `<tr class="${x.id === s.id ? "this" : ""}"><td><a href="${withPer(`strategies?id=${encodeURIComponent(x.id)}&market=${market}`)}"><b>${esc(x.version)}</b></a></td>` +
        `<td><a class="mtap" href="${withPer(`strategies?id=${encodeURIComponent(x.id)}&market=${market}&list=bt&res=done`)}" title="Its ${B.trades || 0} backtest trades">${m0(B.net_usd)} ›</a></td><td>${B.worst_dd_usd == null ? "—" : m0(B.worst_dd_usd, true)}</td>` +
        `<td>${L.trades ? `<a class="mtap" href="${withPer(`strategies?id=${encodeURIComponent(x.id)}&market=${market}&list=paper&res=done`)}">${m0(L.net_usd)} ›</a>` : '<span class="mute">none yet</span>'}</td></tr>`;
    } catch (e) { return `<tr><td>${esc(x.version)}</td><td colspan="3" class="neg">${esc(e.message)}</td></tr>`; }
  }));
  return `<div class="card"><h2>Versions <small class="mute">side by side</small></h2><table class="nums"><tr><th></th><th>Backtest</th><th>Worst fall</th><th>Paper</th></tr>${rows.join("")}</table></div>`;
}

function latestCard(p, d, engine, market) {
  const live = p ? p.setups.filter((x) => !x.skipped && (x.status === "win" || x.status === "loss")).slice(0, 3) : [];
  const bt = !live.length && d.backtest_trades ? d.backtest_trades.slice(-3).reverse() : [];
  const list = live.length ? live : bt;
  if (!list.length) return "";
  const side = (x) => (x.side === "short" ? "sell" : x.side === "long" ? "buy" : esc(String(x.side).toLowerCase()));
  const link = (x) => tradeLink(engine, x, market);
  return `<div class="card"><h2>Latest trades <small class="mute">${live.length ? "paper" : "backtest (no paper trade yet)"}</small></h2>` +
    list.map((x) => `<div class="tr"><span>${dt(x.entry_ms).slice(0, 5)} → ${x.exit_ms ? dt(x.exit_ms).slice(0, 5) : "open"} · <b>${side(x)}</b></span><span>${m0(+x.net_pts * qtyOf())}</span><span>${link(x)}</span></div>`).join("") + `</div>`;
}

// ---- every number → its trades → its story (owner 6 Dec 2026: "I want every trade or number must be analysed and open
// in story. Easy navigation."). One component for every table: tap(html, filter) makes any count a link; showTrades()
// shows the trades behind it in their list (bt = backtest, paper, real = your journal, missed) with a "Showing … · n
// trades · ✕" bar. Every trade row carries the labels the tables count by (the server's tracker.tag: month, session,
// trading day, condition), so the list and the number agree. The filter lives in the URL: a link shares it. A story
// opened from a list remembers that list: previous / next / back to the same place (story.js).
let CTX = { engine: "", market: "", P: null, byMs: new Map() };  // the strategy page in view (detail)
const mon = (ms) => new Date(ms + IST).toISOString().slice(0, 7);
const monthName = (m) => new Date(m + "-15T00:00:00Z").toUTCString().slice(8, 16);
const FK = ["list", "month", "ses", "side", "res", "lo", "hi", "tday", "cond", "since", "took", "follow", "how", "reason", "lbl"];
const LISTNAME = { bt: "backtest", paper: "paper", real: "your real trades", missed: "setups you did not trade" };
let SHOW = null;  // the filter on screen, or null

// the chart page of a market (its own viewer, through the app map): stories open there
function chartUrl(market, rest) {
  try {
    const sv = APP_MAP.services.find((x) => x.id === market && x.market);
    if (sv) return AppLinks.at(sv.port, rest);
  } catch (e) { /* no app map: this viewer */ }
  return "." + rest;
}

// A trade's story: a recent one from the live engine (its card id); an older or backtest one from the database minutes
// around it (<engine>|entry|<entry ms>, viewer/server.py _story_entry), opened in Replay on its day.
function storyOf(engine, x, market) {
  if (String(engine).startsWith("ir:")) {  // a builder rule: its Story page in the builder, made by sentinel@builder (24 Dec 2026)
    const sv = (typeof APP_MAP !== "undefined" && APP_MAP.services || []).find((v) => v.id === "journal");
    return x && x.conf_ms && sv ? AppLinks.at(sv.port, `/admin/system/strategy-builder/story/${engine.slice(3)}/${x.conf_ms}?market=${encodeURIComponent(market)}`) : null;
  }
  if (engine === "rsi5232") {
    if (x.story) return chartUrl(market, `/?mode=replay&date=${day(x.exit_ms)}&story=${encodeURIComponent(x.story)}`);
    return x.key ? chartUrl(market, `/?mode=live&story=${encodeURIComponent(`rsi5232|${x.key}`)}`) : null;
  }
  if (!x || !x.entry_ms || !STORY_DAYS[engine]) return null;
  const sid = storyId(engine, x);
  // the live engine reads whole UTC days of recorded files: a day's margin, else the edge trade 404s (7 Dec 2026)
  if (sid && Date.now() - x.entry_ms < (STORY_DAYS[engine] - 1) * 86400e3) return chartUrl(market, `/?mode=live&story=${encodeURIComponent(sid)}`);
  const utcDay = new Date(x.exit_ms || x.entry_ms).toISOString().slice(0, 10);
  return chartUrl(market, `/?mode=replay&date=${utcDay}&story=${encodeURIComponent(`${engine}|entry|${x.entry_ms}`)}`);
}
const storyA = (href, label = "story ↗") => (href ? `<a class="sty" href="${esc(href)}" title="The whole trade told on the chart: how it formed, entry, SL and every step">${label}</a>` : '<span class="mute" title="No story: the trade never entered">—</span>');

// the labels of one trade row (what showTrades matches)
function ra(x, list, o = {}) {
  const ms = o.ms ?? x.entry_ms;
  const res = o.res ?? (x.status === "win" || x.status === "loss" ? x.status : x.skipped ? "skipped" : x.status || "");
  const c = Object.entries(o.c ?? x.c ?? {}).map(([k, v]) => `${k}=${v}`).join(";");
  const net = o.net ?? (x.net_usd != null && !x.skipped ? +x.net_usd : x.net_pts != null && !x.skipped && (x.status === "win" || x.status === "loss") ? +x.net_pts * qtyOf() : "");
  return ` data-t="${list}" id="t-${list}-${ms}" data-ms="${ms}" data-month="${ms ? mon(ms) : ""}" data-ses="${esc(o.ses ?? x.ses ?? "")}" data-tday="${esc(o.tday ?? x.tday ?? "")}"` +
    ` data-side="${esc(o.side ?? x.side ?? "")}" data-res="${esc(res)}" data-net="${net}"${c ? ` data-c="${esc(c)}"` : ""}${o.since ? ' data-since="1"' : ""}` +
    `${o.real ? ' data-real="1"' : ""}${o.follow ? ` data-follow="${o.follow}"` : ""}${o.how ? ` data-how="${esc(o.how)}"` : ""}${o.reason ? ` data-reason="${esc(o.reason)}"` : ""}`;
}

// any number → a link to the trades behind it (n = the number the table shows, checked against the list)
function tap(html, f, n) {
  if (!f || (n != null && !+n)) return html;
  const fq = new URLSearchParams(Object.entries(f).filter(([, v]) => v != null && v !== ""));
  const u = new URLSearchParams(q);
  FK.concat(["mf"]).forEach((k) => u.delete(k));
  fq.forEach((v, k) => u.set(k, v));
  return `<a class="mtap" href="strategies?${esc(u.toString())}" data-show="${esc(fq.toString())}"${n != null ? ` data-n="${n}"` : ""} title="Show these trades">${html}</a>`;
}

function matches(d, f) {
  if (f.month && d.month !== f.month) return false;
  if (f.ses && d.ses !== f.ses) return false;
  if (f.tday && d.tday !== f.tday) return false;
  if (f.side && d.side !== f.side) return false;
  if (f.res === "done" ? !(d.res === "win" || d.res === "loss") : f.res && d.res !== f.res) return false;
  if (f.lo && +d.ms < +f.lo) return false;
  if (f.hi && +d.ms >= +f.hi) return false;
  if (f.cond && !(d.c || "").split(";").includes(f.cond)) return false;
  if (f.since && d.since !== "1") return false;
  if (f.took && d.real !== "1") return false;
  if (f.follow && d.follow !== f.follow) return false;
  if (f.how && d.how !== f.how) return false;
  if (f.reason && d.reason !== f.reason) return false;
  return true;
}

function describe(f) {
  const side = (v) => ({ long: "buys", short: "sells" }[v] || v);
  const parts = [f.lbl, f.month && monthName(f.month), f.tday && wday(f.tday), f.ses && `${f.ses} session`, f.side && side(f.side),
    f.res === "win" ? "wins" : f.res === "loss" ? "losses" : "", f.cond && f.cond.replace("ema200_15m=", "15M EMA200 "), f.since && "since the version went live",
    f.took && "the ones you took", f.follow === "no" ? "not from a signal" : f.follow === "yes" ? "following a signal" : "", f.how && (HOW[f.how] || f.how).toLowerCase(),
    f.reason && (REASON[f.reason] || f.reason)].filter(Boolean);
  return parts.length ? parts.join(" · ") : "all";
}

function showTrades(f, n, scroll = true) {
  clearShow(false);
  const fold = document.getElementById("f-" + f.list);
  if (!fold) {
    const where = $app.querySelector(".top") || $app;
    where.insertAdjacentHTML("afterend", `<div class="mbar">No ${esc(LISTNAME[f.list] || f.list)} list on this page for ${esc(describe(f))}. <a href="#" class="mclear">✕</a></div>`);
    $app.querySelector(".mbar .mclear").onclick = (e) => { e.preventDefault(); clearShow(); };
    return;
  }
  SHOW = f;
  let k = 0, net = 0, hasNet = false;
  fold.querySelectorAll("tr[data-t]").forEach((r) => {
    const y = matches(r.dataset, f);
    r.style.display = "";
    r.classList.toggle("mhide", !y);
    if (y) { k++; if (r.dataset.net !== "") { net += +r.dataset.net; hasNet = true; } }
  });
  fold.querySelectorAll(".ttl, tfoot").forEach((x) => x.classList.add("mhide"));  // whole-list totals: not these trades
  fold.open = true;
  fold.querySelectorAll("details").forEach((x) => (x.open = true));
  const differ = n != null && +n !== k ? ` <small class="mute">· the table counts ${n}: it reads ${f.list === "bt" ? "every session's backtest or trades this list does not hold" : "trades this list does not show"}</small>` : "";
  fold.querySelector("summary").insertAdjacentHTML("afterend", `<div class="mbar" role="status"><b>Showing ${esc(describe(f))}</b> · ${k} trade${k === 1 ? "" : "s"}` +
    `${hasNet && k ? ` · net ${m0(net)}` : ""} · ${esc(LISTNAME[f.list] || f.list)} <a href="#" class="mclear">✕ clear</a>${differ}</div>`);
  fold.querySelector(".mclear").onclick = (e) => { e.preventDefault(); clearShow(); };
  try {
    const u = new URL(location.href);
    FK.concat(["mf"]).forEach((x) => u.searchParams.delete(x));
    Object.entries(f).forEach(([x, v]) => v != null && v !== "" && u.searchParams.set(x, v));
    u.hash = "";
    history.replaceState(null, "", u);
  } catch (e) { /* fine */ }
  if (scroll) fold.scrollIntoView({ behavior: "smooth", block: "start" });
}

function clearShow(url = true) {
  SHOW = null;
  $app.querySelectorAll(".mhide").forEach((r) => r.classList.remove("mhide"));
  $app.querySelectorAll(".mbar").forEach((x) => x.remove());
  filterTrades();
  if (url) try { const u = new URL(location.href); FK.concat(["mf"]).forEach((x) => u.searchParams.delete(x)); history.replaceState(null, "", u); } catch (e) { /* fine */ }
}

// a story opened from a list remembers it: previous / next in the same (filtered) list and the way back (story.js)
function rememberList(a) {
  const fold = a.closest("details.fold");
  const row = a.closest("tr");
  if (!fold || !row) return;
  const rows = [...fold.querySelectorAll("tr[data-t]")].filter((r) => !r.classList.contains("mhide") && r.style.display !== "none");
  const items = rows.map((r) => { const l = r.querySelector("a.sty"); return l ? { href: l.href, label: dt(+r.dataset.ms) } : null; }).filter(Boolean);
  const back = new URL(location.href);
  back.hash = row.id;
  const title = `${fold.querySelector("summary b").textContent}${SHOW ? ` · ${describe(SHOW)}` : ""}`;
  try { sessionStorage.setItem("tg.storyNav", JSON.stringify({ items, back: back.href, title })); } catch (e) { /* private mode: no previous / next */ }
}

function wireShow() {
  $app.querySelectorAll("a.mtap[data-show]").forEach((a) => (a.onclick = (e) => {
    e.preventDefault();
    showTrades(Object.fromEntries(new URLSearchParams(a.dataset.show)), a.dataset.n);
  }));
  $app.addEventListener("click", (e) => { const a = e.target.closest && e.target.closest("a.sty"); if (a) rememberList(a); }, true);
  // from the URL (a shared link, or ↩ back from a story): the same trades, then the row the story was opened from
  const hash = location.hash;  // read first: showTrades rewrites the URL
  let f = Object.fromEntries(FK.filter((k) => q.get(k)).map((k) => [k, q.get(k)]));
  if (!f.list && /^\d{4}-\d{2}$/.test(q.get("month") || "")) f = { list: q.get("mf") === "paper" ? "paper" : "bt", month: q.get("month"), res: "done" };  // first links (month&mf)
  if (f.list) showTrades(f, null, !hash);
  const row = hash.length > 1 ? document.getElementById(decodeURIComponent(hash.slice(1))) : null;
  if (row) {
    const fold = row.closest("details.fold");
    if (fold) fold.open = true;
    row.classList.add("flash");
    setTimeout(() => row.scrollIntoView({ block: "center" }), 50);
  }
}
async function detail(id, market) {
  const d = await get(withPer(`/api/strategies/detail?id=${encodeURIComponent(id)}&market=${encodeURIComponent(market)}`));
  const s = d.strategy, b = d.baseline, p = d.paper, h = d.health, P = d.period && !d.period.error ? d.period : null;
  const real = P ? P.real : d.real, built = String(s.engine).startsWith("ir:");
  // this file goes live before a chart restarts: an older answer has the builder's sheet but no `rules`
  s.rules ??= ((s.sheet || {}).rules || []).map((r) => ({ step: r.title, text: r.text }));
  CTX = { engine: d.strategy.engine, market, P, byMs: new Map(((d.paper && d.paper.setups) || []).map((x) => [x.entry_ms, x])) };
  if (d.units) UNITS = d.units;
  document.title = `Sentinel · ${s.name} · ${d.market.label}`;
  const sub = document.getElementById("sub");
  if (sub) sub.hidden = true;  // its words live in the (i) of the header line
  // the list of every strategy and the live position take seconds on a busy chart: the page is drawn without them, they fill their places
  let html = headerLine(s, d) + `<div id="sel">${selectors(s, d, { markets: [d.market] }, id, market)}</div>`;
  if (d.settings && !d.settings.ok) {
    html += `<div class="warn"><b>The live engine is not running version ${esc(s.version)}.</b> Its signals and Telegram messages follow other settings, so they are not this strategy. ` +
      `Differences: ${d.settings.diffs.map(esc).join(" · ")}. Switch on the chart page (Alerts → EMA5 → “Use rule ${esc(s.version)}”).</div>`;
  }
  if (d.period && d.period.error) html += `<div class="warn">${esc(d.period.label)}: ${esc(d.period.error)}</div>`;
  if (p && p.money && p.money.trades && !p.stats) {
    html += `<div class="warn">This page is not up to date: it has ${p.money.trades} closed paper trade${p.money.trades > 1 ? "s" : ""} it cannot show yet. ` +
      `Restart the charts once from the Sentinel charts card (Market data in the admin panel).</div>`;
  }
  if (!b && !(p && built)) {
    html += `<div class="card"><h2>Not tracked on ${esc(d.market.label)} yet</h2><p class="mute">${esc(d.market.note)}. This strategy has no backtest on this market, so there is nothing to compare live results with. ` +
      `Next steps: backtest it on this market's history, then add a baseline and switch the live engine on.</p></div>`;
  }
  // the first screen: the real things
  html += healthLine(h) + researchLine(d.market_status, d.market) + gradeCard(d, h) + `<div class="top">` + `<div id="position">${await positionCard(p, s.engine, market, true)}</div>` + numbersCard(b, p, real) +
    `<div id="versions"></div>` + latestCard(p, d, s.engine, market) + `</div>`;
  if (P) html += fold(`${P.label}`, "the period in detail", periodCard(P, b), true);
  // everything else, folded (closed by default; one tap opens)
  html += `<div class="folds">` +
    fold(`Rules · ${ver(s)}`, built ? "as made in the builder" : `${s.rules.length} steps · evidence · versions`, rulesCard(s, d.market_status, d.market)) +
    fold("Expected vs live", "the full comparison", (b ? compareCard(b, p, real) : "") + (real ? gapCard(real, P) : "")) +
    (b && p ? fold("By month · by session", "tables", (P ? "" : monthCard(b, p)) + sessionsCard(P ? P.sessions : d.sessions, d.market_status, market, P) + (P && b && p ? monthCard(b, p) : "")) : "") +
    (p ? fold(P ? `Every setup · ${P.label.toLowerCase()}` : "Every paper trade", `${p.setups.length}`, tradesCard(P ? { ...p, setups: p.setups.filter((x) => x.entry_ms >= P.from_ms && x.entry_ms < P.to_ms) } : p, market, s.engine, P), false, "f-paper") : "") +
    (d.backtest_trades ? fold("Every backtest trade", `${d.backtest_trades.length} · each with its story`, s.engine === "ngfvg" ? backtestTradesCard(d.backtest_trades, market)
      : s.engine === "trend200" ? trendBacktestCard(d.backtest_trades) : s.engine === "rsi5232" ? rsi5232BacktestCard(d.backtest_trades) : plainBacktestCard(d.backtest_trades), false, "f-bt") : "") +
    (real && !real.error && p ? fold("Your real trades", "journal", realCard(p, real, P), false, "f-real") : "") +
    fold("Missed signals", "", missedCard(P ? P.missed : d.missed, P), false, "f-missed") +
    fold("📈 How it has evolved", "versions · decisions · lessons · reviews · week by week", `<div id="journal" class="card"><p class="mute">Loading…</p></div>`, false, "f-journal") + `</div>`;
  if (b) html += `<p class="mute"><small>Backtest: ${esc(b.engine)} on ${esc(b.data.file)} (sha ${esc(b.data.sha256)}), ${day(b.data.from_ms)} → ${day(b.data.to_ms)}, built ${esc(b.built_utc)}. ` +
    `Paper: recorded live candles from ${p && p.first_ms ? day(p.first_ms) : "—"}, only trades entering after the backtest data ends. Fees ${esc(UNITS.fee)} per fill, ${esc(UNITS.size)}, both levels in one minute = the stop.</small></p>`;
  $app.innerHTML = html;
  loadJournal(s.id, market);
  const fill = (el, html) => { const x = document.getElementById(el); if (x && !x.querySelector("details[open]")) x.innerHTML = html; };
  if (s.engine === "rsi5232" && p) positionCard(p, s.engine, market).then((x) => fill("position", x)).catch(() => {});
  get("/api/strategies").then(async (reg) => {
    fill("sel", selectors(s, d, reg, id, market));
    wirePeriodBar();
    fill("versions", await versionsCard(s, market, reg));
  }).catch(() => {});
  wirePeriodBar();
  $app.querySelectorAll("[data-filter]").forEach((el) => (el.onchange = () => filterTrades()));
  filterTrades();
  document.addEventListener("click", (e) => $app.querySelectorAll("details.dd[open]").forEach((x) => { if (!x.contains(e.target)) x.open = false; }));
  wireShow();
}

// The period at a glance: the rule's trades in it, where that sits in the backtest's range, day by day, by condition.
function periodCard(P, b) {
  const s = P.stats, e = P.expected, rr = P.real && P.real.result;
  const range = P.first === P.last ? wday(P.first) : `${wday(P.first)} → ${wday(P.last)}`;
  const before = P.paper_from_ms && P.from_ms < P.paper_from_ms ? `<p class="mute"><small>The live record starts ${day(P.paper_from_ms)} (the backtest covers the days before), so the period counts from there.</small></p>` : "";
  let html = `<div class="card"><h2>${esc(P.label)} <small class="mute">${esc(range)} · trading day ${esc(P.day_end)} → ${esc(P.day_end)} IST</small></h2>`;
  if (!s.trades) return html + `<p>No trade by the rule in this period${s.open ? ` (${s.open} open)` : ""}.</p>${before}</div>`;
  html += `<div class="kv"><span>The rule's trades</span><b>${tap(`${s.trades} ›`, { list: "paper", res: "done" }, s.trades)}${s.open ? ` <small class="mute">+ ${s.open} open</small>` : ""}</b>` +
    `<span>Won</span><b>${s.wins} of ${s.trades} (${pct(s.win_pct)})</b><span>Total</span><b>${Rv(s.total_r)} · ${usd(s.net_usd)} <small class="mute">at ${esc(UNITS.size)}</small></b>` +
    `<span>Per trade</span><b>${Rv(s.avg_r)} ${UNITS.word ? "" : ` · ${pts(s.avg_pts)} pts`} · ${usd(s.trades ? s.net_usd / s.trades : null)}</b><span>Worst drawdown · losing run</span><b>${UNITS.cur || "$"}${(s.worst_dd_usd || 0).toFixed(2)} ·${s.worst_streak}</b>` +
    (e ? `<span>Backtest's usual range for ${e.trades} trades <small class="mute">(at ${esc(UNITS.size)})</small></span><b>${usd(e.low_usd)} to ${usd(e.high_usd)} → ${WHERE[e.where]}</b>` : "") +
    (rr && rr.trades ? `<span>Your journal trades</span><b>${rr.trades} · ${rr.won} won · ${usd(rr.pnl)} <small class="mute">(${P.real.linked} follow a signal)</small></b>` : P.real && !P.real.error ? `<span>Your journal trades</span><b>none</b>` : "") +
    `</div><p class="mute"><small>The rule's paper trades at a fixed ${esc(UNITS.size)}, after fees (${esc(UNITS.fee)} a fill), without funding. R = result ÷ the trade's own risk (entry to stop), the same at any size.</small></p>${P.early ? `<p class="mute"><small>Fewer than 10 trades: too few to judge the rule; it describes the period only.</small></p>` : ""}`;
  const days = Object.entries(P.by_day);
  if (days.length > 1) {
    html += `<h3>Day by day</h3><div class="scroll"><table><tr><th>Trading day</th><th>Trades</th><th>Won</th><th>R</th><th>Net</th></tr>` +
      days.map(([dd, x]) => `<tr><td>${esc(wday(dd))}</td><td>${tap(`${x.trades} ›`, { list: "paper", tday: dd, res: "done" }, x.trades)}</td><td>${x.won}</td><td>${Rv(x.total_r)}</td><td>${usd(x.net_usd)}</td></tr>`).join("") + `</table></div>`;
  }
  const conds = Object.entries(P.by_condition || {}).filter(([k, v]) => k !== "session" && !v.error);
  conds.forEach(([ck, v]) => {
    const keys = [...new Set([...Object.keys(v.paper || {}), ...Object.keys(v.backtest || {})])];
    const c = (x, f) => (x ? tap(`${x.trades} · ${pct(x.win_pct)} · ${usd(x.net_usd)} ›`, f, x.trades) : '<span class="mute">—</span>');
    html += `<h3>By ${esc(v.label)}</h3><div class="scroll"><table><tr><th></th><th>This period · trades · won · net</th><th>Backtest</th><th>Your trades</th></tr>` +
      keys.map((k) => `<tr><td>${esc(k)}</td><td>${c((v.paper || {})[k], { list: "paper", res: "done", cond: `${ck}=${k}` })}</td><td>${c((v.backtest || {})[k], { list: "bt", res: "done", cond: `${ck}=${k}` })}</td><td>${c((v.real || {})[k], { list: "real", cond: `${ck}=${k}` })}</td></tr>`).join("") + `</table></div>`;
  });
  return html + before + `</div>`;
}

// owner 9 Dec 2026: the research and dated reviews one tap from the top of every strategy page (registry research_pages,
// newest review first), the same links the Rules card lists at its foot
// owner 9 Dec 2026: "very detailed book keeping to understand how the strategy is evolving" (/api/strategies/journal)
async function loadJournal(id, market) {
  const el = document.getElementById("journal");
  if (!el) return;
  let j;
  try { j = await (await fetch(`/api/strategies/journal?id=${encodeURIComponent(id)}&market=${encodeURIComponent(market)}`)).json(); }
  catch (e) { el.innerHTML = '<p class="mute">The journal could not be read.</p>'; return; }
  const money = (v) => (v == null ? "—" : usd(v));
  const pair = (x) => (x && x[0] ? `${x[0]} · ${money(x[1])}` : "—");
  const rows = (j.weeks || []).map((w) => `<tr><td>${esc(w.day)}</td><td>${esc(w.version || "")}</td>` +
    `<td>${w.paper[0] ?? "—"} · ${w.paper[1] != null ? Math.round(w.paper[1]) + "%" : "—"} · ${money(w.paper[2])} · PF ${w.paper[3] ?? "—"}</td>` +
    `<td>${pair(w.since_live)}</td><td>${pair(w.bias.with)} / ${pair(w.bias.against)}</td><td>${pair(w.bias_4h.with)} / ${pair(w.bias_4h.against)}</td><td>${w.liq_flow ? `${pair(w.liq_flow.with)} / ${pair(w.liq_flow.against)}` : "—"}</td>` +
    `<td>${w.taken[0] ?? "—"} of ${w.taken[1] ?? "—"}${w.taken[2] != null ? ` · ${(+w.taken[2]).toFixed(2)} pts` : ""}</td><td>${esc(w.health || "")}</td></tr>`).join("");
  const KIND = { version: "🏷 Version", decision: "🧑 Decision", lesson: "📝 Lesson", review: "📚 Review" };
  const tl = (j.timeline || []).map((x) => `<tr><td>${esc(x.day || "")}</td><td>${KIND[x.kind] || esc(x.kind)}</td><td style="text-align:left;white-space:normal">` +
    (x.path && x.research ? `<a href="${AppLinks.home("/doc/")}TradeGenomeSentinel/${encodeURI(x.research)}/${encodeURI(x.path)}" target="_blank" rel="noopener">${esc(x.text)} ↗</a>` : esc(x.text)) + `</td></tr>`).join("");
  el.innerHTML = `<h3>Week by week <small class="mute">(${j.snapshots} snapshot${j.snapshots === 1 ? "" : "s"}, every Monday 07:30 IST)</small></h3>` +
    (rows ? `<div class="scroll"><table><tr><th>Day</th><th>Version</th><th>Paper · won · net · PF</th><th>Since live</th><th>Bias with / against</th><th>4H with / against</th><th>Liquidity flow with / against</th><th>Your trades of the signals</th><th>Health</th></tr>${rows}</table></div>`
      : '<p class="mute">The first snapshot is stored with the next Monday review.</p>') +
    `<h3>Timeline <small class="mute">(newest first)</small></h3>` + (tl ? `<div class="scroll"><table>${tl}</table></div>` : '<p class="mute">Nothing dated yet.</p>');
}

// owner 10 Dec 2026: "A: 7 trades, 71% won, +$8.5 … it must be dynamic, and if it starts deviating from its benchmark,
// alert". Each grade by the CURRENT recipe (config/setup_grades.json): backtest = the benchmark, paper, your trades; the light
// is the tracker's grade check (grade_checks), the same one Lens pushes.
function gradeCard(d, h) {
  const g = (d.by_condition || {}).grade;
  if (!g || g.error || !d.grade_recipe) return "";
  const checks = Object.fromEntries(((h && h.checks) || []).filter((c) => c.key.startsWith("grade_")).map((c) => [c.key, c]));
  const facts = d.grade_recipe.facts.map((f) => esc(f.fact + (f.hours ? ` ${f.hours.join("–")} IST` : f.tfs ? ` ${f.tfs.join(" ")}` : f.in ? ` ${f.tf || "1H"} ${f.in.join("/")}` : f.pts ? ` ≥ ${f.pts} pts` : ""))).join(" · ");
  const c = (x, f) => (x && x.trades ? tap(`${x.trades} · ${pct(x.win_pct)} · ${usd(x.net_usd)} ›`, f, x.trades) : '<span class="mute">—</span>');
  const rows = ["A", "B", "C"].map((k) => {
    const ck = checks[`grade_${k}`];
    return `<tr><td><span class="light l-${ck ? ck.level : "early"}"></span> <b>${k}</b></td>` +
      `<td>${c((g.backtest || {})[k], { list: "bt", res: "done", cond: `grade=${k}` })}</td><td>${c((g.paper || {})[k], { list: "paper", res: "done", cond: `grade=${k}` })}</td>` +
      `<td>${c((g.real || {})[k], { list: "real", cond: `grade=${k}` })}</td></tr>`;
  }).join("");
  const off = Object.values(checks).filter((x) => x.level === "watch" || x.level === "alert");
  return `<div class="card"><h2>Grade A / B / C <small class="mute">${esc(d.grade_recipe.since || "")}${d.grade_recipe.provisional ? " · provisional" : ""}</small></h2>` +
    `<div class="scroll"><table><tr><th></th><th>Backtest (benchmark)</th><th>Paper</th><th>Your trades</th></tr>${rows}</table></div>` +
    (off.length ? `<div class="warn">${off.map((x) => esc(x.text)).join("<br>")}<br><b>To do:</b> review this grade's facts on the next data; any recipe change needs your OK.</div>` : "") +
    `<p class="mute"><small>Facts: ${facts}. A = all present, B = some, C = none. Graded by today's recipe, so a recipe change re-grades every trade. ` +
    `Light: a grade is judged after ${10} paper trades against the backtest's same grade.</small></p></div>`;
}

function researchLine(ms, mk) {
  if (!ms || !ms.research) return "";
  const pages = ms.research_pages || [{ title: "Read me", path: "README.md" }];
  return `<p class="mute"><small>📚 Research & reviews · ${esc(mk.label)}: ` + pages.map((x) =>
    `<a href="${AppLinks.home("/doc/")}TradeGenomeSentinel/${encodeURI(ms.research)}/${encodeURI(x.path)}" target="_blank" rel="noopener">${esc(x.title)} ↗</a>`).join(" · ") +
    `</small></p>`;
}

function rulesCard(s, ms, mk) {
  if (String(s.engine).startsWith("ir:")) {  // a builder rule: its own plain-words sheet
    return `<div class="card"><h2>Rules · ${esc(ver(s))}</h2><ul class="rules">${s.rules.map((r) => `<li><b>${esc(r.step)}</b><span>${esc(r.text)}</span></li>`).join("")}</ul></div>`;
  }
  // a market with its own values (EMA5 on silver, doc 78): the rule text is gold's, so its values come first
  const own = ms && ms.note ? `<p class="mute"><b>${esc(mk.label)}:</b> ${esc(ms.note)} The rule text below uses gold's points.</p>` : "";
  return `<div class="card"><h2>Rules · version ${esc(s.version)}</h2><p class="mute" style="margin-top:0">${esc(s.idea)}</p>` + own +
    `<ul class="rules">${s.rules.map((r) => `<li><b>${esc(r.step)}</b><span>${esc(r.text)}</span></li>`).join("")}</ul>` +
    `<h3>Backtest evidence</h3><table>${s.evidence.map((e) => `<tr><td style="white-space:normal">${esc(e.period)}</td><td style="white-space:normal">${esc(e.result)}</td></tr>${e.note ? `<tr><td colspan="2" class="mute" style="text-align:left;white-space:normal"><small>${esc(e.note)}</small></td></tr>` : ""}`).join("")}</table>` +
    `<p><b>Verdict:</b> ${esc(s.verdict)}</p>` +
    `<h3>Versions</h3><table>${(s.history || []).slice().reverse().map((v) => `<tr><td><b>${esc(v.version)}</b></td><td class="mute" style="text-align:left">${esc(v.date)}</td><td style="text-align:left;white-space:normal">${esc(v.change)}</td></tr>`).join("")}</table>` +
    `<p class="mute"><small>Spec: ${esc(s.spec)}<br>Research: ${esc(s.research)}` +
    // doc 81 §4: a live strategy's research sits under its library entry on main, opened through the home page
    (ms && ms.research ? `<br>${esc(mk.label)} research: ` + (ms.research_pages || [{ title: "Read me", path: "README.md" }]).map((x) =>
      `<a href="${AppLinks.home("/doc/")}TradeGenomeSentinel/${encodeURI(ms.research)}/${encodeURI(x.path)}" target="_blank" rel="noopener">${esc(x.title)} ↗</a>`).join(" · ") : "") +
    `</small></p></div>`;
}

function compareCard(b, p, real) {
  const B = b.stats, P = (p && p.stats) || {}, L = (p && p.since_live) || {};
  const row = (label, f, note) => `<tr><td>${label}${note ? ` <small class="mute">${note}</small>` : ""}</td><td>${f(B)}</td><td>${f(P)}</td><td>${f(L)}</td></tr>`;
  const n = (k) => (x) => (x[k] == null ? "—" : esc(x[k]));
  return `<div class="card"><h2>Expected vs live</h2><table>` +
    `<tr><th></th><th>Backtest<br><small>${day(b.data.from_ms)} → ${day(b.data.to_ms)}</small></th><th>Paper live<br><small>after the backtest data</small></th><th>Since version went live<br><small>${p && p.since_ms ? day(p.since_ms) : "—"}</small></th></tr>` +
    `<tr><td>Trades</td><td>${tap(`${B.trades ?? "—"} ›`, { list: "bt", res: "done" }, B.trades)}</td><td>${tap(`${P.trades ?? "—"} ›`, { list: "paper", res: "done" }, P.trades)}</td><td>${tap(`${L.trades ?? "—"} ›`, { list: "paper", res: "done", since: 1 }, L.trades)}</td></tr>` + row("Won", (x) => pct(x.win_pct)) + row("Net after fees", (x) => usd(x.net_usd)) +
    row("Per trade", (x) => pts(x.avg_pts), unitWord()) + row("Average win", (x) => pts(x.avg_win_pts), unitWord()) + row("Average loss", (x) => pts(x.avg_loss_pts), unitWord()) +
    row("Profit factor", n("pf")) + row("Average stop", n("avg_risk_pts"), "pts") + row("Trades a week", n("per_week")) +
    row("Worst drawdown", (x) => (x.worst_dd_usd == null ? "—" : `${UNITS.cur || "$"}${x.worst_dd_usd.toFixed(2)}`)) + row("Longest losing run", n("worst_streak")) +
    `</table>${p ? `<p class="mute"><small>Paper also: ${p.open} open · ${p.skipped} skipped (a trade was open) · ${p.void} void (stop not beyond the entry)${p.atr_skipped ? ` · ${p.atr_skipped} skipped for a stop over the ATR limit` : ""}.</small></p>` : ""}` +
    periodsTable(b) + `</div>`;
}

function periodsTable(b) {
  if (!Object.keys(b.periods || {}).length) return "";
  const rows = Object.entries(b.periods).map(([k, v]) => `<tr><td>${esc(k)}</td><td>${tap(`${v.trades} ›`, v.from_ms != null ? { list: "bt", res: "done", lo: v.from_ms, hi: v.to_ms, lbl: k.split(" (")[0] } : null, v.trades)}</td><td>${pct(v.win_pct)}</td><td>${usd(v.net_usd)}</td><td>${esc(v.pf ?? "—")}</td><td>${esc(v.per_week ?? "—")}</td></tr>`).join("");
  return `<h3>Backtest by period</h3><table><tr><th>Period</th><th>Trades</th><th>Won</th><th>Net</th><th>PF</th><th>A week</th></tr>${rows}</table>`;
}

function gapCard(real, P) {
  if (real.error) return `<div class="card"><h2>Your real trades</h2><p class="neg">${esc(real.error)}</p><p class="mute"><small>Backtest and paper still work; the journal database (Laragon MySQL) is needed for this part.</small></p></div>`;
  const g = real.gap || {};
  return `<div class="card"><h2>Your real trades vs the rule</h2><div class="kv">` +
    `<span>Journal trades ${P ? `· ${esc(P.label.toLowerCase())}` : "in the period"}</span><b>${real.trades}</b>` +
    `<span>Signals you took</span><b>${tap(`${g.taken ?? 0} ›`, { list: "paper", took: 1 }, g.taken ?? 0)} of ${g.signals ?? 0}${g.taken_pct != null ? ` (${g.taken_pct} %)` : ""}</b>` +
    `<span>Signals you skipped</span><b>${g.skipped ?? 0}</b>` +
    `<span>Entry vs the rule's entry</span><b>${g.avg_entry_slip_pts == null ? "—" : `${Math.abs(g.avg_entry_slip_pts).toFixed(2)} pts ${g.avg_entry_slip_pts > 0 ? '<span class="neg">worse</span>' : '<span class="pos">better</span>'}`}</b>` +
    `<span>Your result vs the paper trade</span><b>${g.avg_result_gap_pts == null ? "—" : `${pts(g.avg_result_gap_pts)} pts a trade (${usd(g.result_gap_usd)})`}</b>` +
    `<span>Trades not from a signal</span><b>${tap(`${real.off_rule.length} ›`, { list: "real", follow: "no" }, real.off_rule.length)}</b></div>` + howTable(real.by_how) +
    `<p class="mute"><small>A journal trade links to a signal when it is on the same side and opened within 6 minutes of the rule's entry. Results compare points before fees.</small></p></div>`;
}

// doc 101 §3 Q2 (owner 30 Nov 2026: facts only): on the same setups, what execution cost, by how the trade was taken.
const HOW = { hand: "By hand", one_click: "One-click", auto: "Auto" };
function howTable(by) {
  if (!by) return "";
  const r = (v) => (v == null ? "—" : `<span class="${v < 0 ? "neg" : v > 0 ? "pos" : ""}">${v > 0 ? "+" : ""}${v.toFixed(2)} R</span>`);
  const rows = Object.entries(HOW).map(([k, label]) => {
    const x = by[k] || { trades: 0 };
    const judged = x.trades >= 20;
    return `<tr><td style="text-align:left">${label}</td><td>${tap(`${x.trades} ›`, { list: "real", how: k, follow: "yes" }, x.trades)}</td><td>${r(x.gap_r)}</td><td>${r(x.gap_r_total)}</td><td>${x.slip_r == null ? "—" : (-x.slip_r).toFixed(2) + " R"}</td>` +
      `<td style="text-align:left">${x.trades ? (judged ? "" : `<span class="mute">too early (n = ${x.trades})</span>`) : '<span class="mute">none yet</span>'}</td></tr>`;
  }).join("");
  return `<h3 style="margin:12px 0 4px;font-size:14px">How you took it: real − paper on the same setups</h3>` +
    `<div class="scroll"><table><thead><tr><th style="text-align:left">How</th><th>Trades</th><th>Per trade</th><th>Total</th><th>Entry vs rule</th><th></th></tr></thead><tbody>${rows}</tbody></table></div>` +
    `<p class="mute"><small>R = the paper setup's own risk. Negative = execution cost you R against the rule (before fees). Judged only from 20 trades.</small></p>`;
}

// doc 101 §3 Q3: every paper trade since the version went live that you did not trade, the reason from the records, and its paper R.
const REASON = { outside_window: "Outside the strategy's tested window", offer_expired: "▶ Place not tapped in time", refused: "Refused at the PIN",
  not_filled: "Limit not filled", left: "You chose Left", offered_not_placed: "Offered, not placed",
  no_answer: "Card sent, no Left / Took tap", took_unlinked: "You tapped Took, no matching journal trade", unknown: "No record of why" };
function missedCard(m, P) {
  if (!m || !m.setups) return "";
  const name = (k) => (k.startsWith("check:") ? `Safety check: ${esc(k.slice(6))}` : esc(REASON[k] || k));
  const sum = Object.entries(m.by_reason).map(([k, v]) => `<tr><td style="text-align:left">${name(k)}</td><td>${tap(`${v.setups} ›`, { list: "missed", reason: k }, v.setups)}</td>` +
    `<td><span class="${v.paper_r < 0 ? "neg" : v.paper_r > 0 ? "pos" : ""}">${v.paper_r > 0 ? "+" : ""}${v.paper_r.toFixed(2)} R</span></td></tr>`).join("");
  const rows = m.rows.map((x) => `<tr${ra(CTX.byMs.get(x.entry_ms) || x, "missed", { ms: x.entry_ms, reason: x.reason.startsWith("refused") ? "refused" : x.reason, res: "", net: "" })}><td>${storyA(storyOf(CTX.engine, CTX.byMs.get(x.entry_ms) || x, CTX.market))}</td><td>${dt(x.entry_ms)}</td><td class="side-${x.side}">${sideWord(x)}</td><td>${esc(x.entry)}</td>` +
    `<td style="text-align:left">${name(x.reason.startsWith("refused") ? "refused" : x.reason)}${x.note ? ` <small class="mute">${esc(x.note)}</small>` : ""}</td><td>${x.paper_r > 0 ? "+" : ""}${x.paper_r.toFixed(2)} R</td></tr>`).join("");
  return `<div class="card"><h2>Setups not traded, and why <small class="mute">(${P ? esc(P.label.toLowerCase()) : "since the version went live"}${m.early ? ` · too early to judge, n = ${m.setups}` : ""})</small></h2>` +
    `<div class="scroll"><table><thead><tr><th style="text-align:left">Reason</th><th>Setups</th><th>What they made on paper</th></tr></thead><tbody>${sum}</tbody></table></div>` +
    `<p class="mute"><small>Positive paper R = those setups would have made money: what that reason cost. Negative = what it saved. Reasons come from the records (auto job log, ▶ Place offers, your Left taps); "No record of why" is a task to find.</small></p>` +
    `<details><summary>Every one (${m.setups})</summary><div class="scroll"><table><thead><tr><th></th><th>Entry (IST)</th><th>Side</th><th>Entry</th><th style="text-align:left">Reason</th><th>Paper</th></tr></thead><tbody>${rows}</tbody></table></div></details></div>`;
}

function monthCard(b, p) {
  const months = [...new Set([...Object.keys(b.by_month), ...Object.keys(p.by_month)])].sort();
  // owner 6 Dec 2026: "12-2021 · 5 trades — I want to analyse those five": a tap shows that month's trades in the list below
  const cell = (x, m, which) => (x ? tap(`${x.trades} · ${pct(x.win_pct)} · ${usd(x.net_usd)} ›`, { list: which, month: m, res: "done" }, x.trades) : '<span class="mute">—</span>');
  const max = Math.max(1, ...months.map((m) => Math.abs((b.by_month[m] || p.by_month[m] || {}).net_usd || 0)));
  const bar = (x) => (x ? `<span class="bar" style="width:${Math.round(60 * Math.abs(x.net_usd) / max)}px;background:${x.net_usd >= 0 ? "var(--go)" : "var(--stop)"}"></span>` : "");
  return `<div class="card"><h2>Month by month</h2><table><tr><th>Month (IST)</th><th>Backtest · trades · won · net</th><th></th><th>Paper live · trades · won · net</th><th></th></tr>` +
    months.map((m) => `<tr><td>${m}</td><td>${cell(b.by_month[m], m, "bt")}</td><td style="text-align:left">${bar(b.by_month[m])}</td><td>${cell(p.by_month[m], m, "paper")}</td><td style="text-align:left">${bar(p.by_month[m])}</td></tr>`).join("") +
    `</table><p class="mute"><small>Tap a month: its trades open in the list below, each with its story. Backtest months use the stored history; paper months use the live recorder's candles after it ends. A month in both columns has a week of each at most.</small></p></div>`;
}

function istSessionTable(ms, market) {
  const t = ms.sessions;
  const site = AppLinks.home("/doc/") + `TradeGenomeSentinel/strategy_library/entries/ng-fvg-choch/research/natgas_choch_2026-11-04/results`;
  const source = market === "cl" ? "crude" : "coindcx";
  const r = (v) => (v == null ? "—" : `<span class="${v > 0 ? "pos" : v < 0 ? "neg" : ""}">${v > 0 ? "+" : ""}${v.toFixed(1)}R</span>`);
  const link = (rule, session) => `${site}/backtest.html?source=${source}&rule=${rule}&session=${encodeURIComponent(session)}`;
  const note = (s) => (s === "18:00-23:00" ? "live rule" : s === "23:00-05:30" ? `<a href="${site}/paper_night.html" target="_blank" rel="noopener">Rule N paper ↗</a>` : s === "All day" ? '<span class="mute">overlaps the others</span>' : '<span class="mute">tracking</span>');
  const rows = t.rows.map((x) => { const a = x.A, c = x.B; return `<tr${x.session === "18:00-23:00" ? ' style="background:var(--go-bg)"' : ""}><td>${esc(x.session)}</td><td>${a.trades}</td><td>${pct(a.win_pct)}</td><td>${r(a.net_r)}</td><td>${usd(a.usdt)}</td><td>${a.avg_stop ?? "—"}</td><td>${a.random_as_good == null ? "—" : `${a.random_as_good} of 20`}</td><td><a href="${link("A", x.session)}" target="_blank" rel="noopener">trades ↗</a></td><td>${c.trades} · ${r(c.net_r)}</td><td><a href="${link("B", x.session)}" target="_blank" rel="noopener">trades ↗</a></td><td style="text-align:left">${note(x.session)}</td></tr>`; }).join("");
  return `<h3>Earlier backtest by IST block (doc 58)</h3><div class="scroll"><table><tr><th>Session</th><th>Rule A trades</th><th>Won</th><th>Total</th><th>$</th><th>Avg stop, ticks</th><th>Random as good</th><th></th><th>Rule B trades · total</th><th></th><th></th></tr>${rows}</table></div>` +
    `<p class="mute"><small>Data to ${esc(t.data_to)}, ${t.signals} CHoCH signals, at ${t.qty} quantity, after fees and slippage, without funding. “Trades” opens that session's table and charts. “Random as good” counts 20 runs with coin-flip directions that did as well, so a low number is better. Sessions were read after seeing the data, so this describes and does not prove.</small></p><h3>World session</h3>`;
}

// Doc 76: the same session table for every strategy — backtest · paper · since live · your trades, by the market's
// sessions from the one session catalog (doc 75). Flags describe; dropping a session is a new version (owner).
function sessionsCard(t, ms, market, P) {
  if (t && t.note) return `<div class="card"><h2>Sessions</h2><p class="mute">${esc(t.note)}</p></div>`;
  if (!t || t.error) return `<div class="card"><h2>Sessions</h2><p class="mute">${esc(t && t.error ? `Session table unavailable: ${t.error}` : "Session table unavailable.")}</p></div>`;
  const R = (v) => (v == null ? "—" : `<span class="${v > 0 ? "pos" : v < 0 ? "neg" : ""}">${v > 0 ? "+" : ""}${(+v).toFixed(1)}R</span>`);
  const c = (x, f) => (!x || !x.trades ? '<span class="mute">—</span>' : tap(`${x.trades} · ${pct(x.win_pct)} · ${R(x.total_r)}${x.net_usd != null ? ` · ${usd(x.net_usd)}` : ""} ›`, f, x.trades));
  const real = (x, ses) => (!x ? '<span class="mute">—</span>' : !x.trades ? '<span class="mute">—</span>' :
    tap(`${x.trades}${x.closed !== x.trades ? ` (${x.closed} closed)` : ""} · ${pct(x.win_pct)} · ${usd(x.pnl)} ›`, { list: "real", ses }, x.trades));
  const flag = (f) => (!f ? "" : `<span class="${f.includes("confirmed") ? "neg" : "sflag"}" title="${esc(t.rule)}">⚠ ${esc(f)}</span>`);
  const set = { world: "world sessions", nse: "NSE sessions (IST)", mcx: "MCX sessions (IST)" }[t.set] || t.set;
  return `<div class="card"><h2>Sessions · backtest vs ${P ? esc(P.label.toLowerCase()) : "paper vs live"} vs your trades</h2><div class="scroll"><table>` +
    `<tr><th>Session</th><th>Backtest · trades · won · R · $</th><th>${P ? esc(P.label) : "Paper"}</th>${P ? "" : "<th>Since live</th>"}<th>Your trades</th><th></th></tr>` +
    t.rows.map((x) => `<tr${x.flag && !P ? ' class="flagged"' : ""}><td title="${esc(x.name)}">${esc(x.label)}</td><td>${c(x.backtest, { list: "bt", ses: x.label, res: "done" })}</td><td>${c(x.paper, { list: "paper", ses: x.label, res: "done" })}</td>` +
      `${P ? "" : `<td>${c(x.live, { list: "paper", ses: x.label, res: "done", since: 1 })}</td>`}<td>${real(x.real, x.label)}</td><td style="text-align:left">${P ? "" : flag(x.flag)}</td></tr>`).join("") + "</table></div>" +
    `<p class="mute"><small>${esc(set)} from the one session catalog (doc 75); a trade counts in the session of its entry. ${esc(t.rule)}` +
    `${t.backtest_note ? ` · ${esc(t.backtest_note)}.` : ""} A rule with its own time window is compared over every hour here (its signals at any hour), so each session shows how the rule would do there. Flags describe; dropping a session is your decision and a new version (doc 76).</small></p>` +
    (ms && ms.sessions ? istSessionTable(ms, market).replace("<h3>World session</h3>", "") : "") + "</div>";
}

function sessionCard(b, p, ms, market) {
  // world sessions of the one session catalog (config/sessions.json, doc 75), in time-of-day order
  const names = ["Asia", "London", "LDN/NY overlap", "NY", "After-hours"].filter((k) => b.by_session[k] || p.by_session[k]);
  const cell = (x) => (x ? `${x.trades} · ${pct(x.win_pct)} · ${pts(x.avg_pts)} pts` : '<span class="mute">—</span>');
  return `<div class="card"><h2>When it happens (world session)</h2>${ms && ms.sessions ? istSessionTable(ms, market) : ""}<table><tr><th>Session</th><th>Backtest · trades · won · per trade</th><th>Paper live · trades · won · per trade</th></tr>` +
    names.map((k) => `<tr><td>${k}</td><td>${cell(b.by_session[k])}</td><td>${cell(p.by_session[k])}</td></tr>`).join("") +
    `</table><p class="mute"><small>World sessions from the one session catalog (doc 75), in each city's local time with daylight saving: Asia (Tokyo 09–18), London (08–17), the London–New York overlap, New York (08–17), and after-hours. A session that does worse live than in the backtest is a place to look first.</small></p></div>`;
}

function tradesCard(p, market, engine, P) {
  const closed = p.setups.filter((x) => !x.skipped && (x.status === "win" || x.status === "loss")).slice().reverse();
  const rows = p.setups.map((x) => {
    const res = x.status === "win" || x.status === "loss" ? `${pts(x.net_pts)}` : x.status === "void" ? '<span class="mute">void</span>'
      : x.status === "skip" && x.why === "weak" ? `<span class="mute" title="the break close was less than 1 ATR from the 15M EMA 20">weak break${x.strength != null ? ` ${esc(x.strength)} ATR` : ""}</span>`
      : x.status === "skip" && x.why === "stop" ? `<span class="mute" title="the stop would be under 2 points or over 3 ATR">stop out of range${x.ratio ? ` ${esc(x.ratio)} ATR` : ""}</span>`
      : x.status === "skip" ? `<span class="mute" title="stop more than the ATR limit below the entry">ATR skip${x.ratio ? ` ${esc(x.ratio)}×` : ""}</span>` : x.entry == null ? "waiting" : "open";
    const r = x.real;
    const chart = storyA(storyOf(engine, x, market));
    const kind = x.skipped ? "skipped" : x.status === "void" ? "void" : x.status === "skip" ? "atrskip" : x.status === "win" ? "win" : x.status === "loss" ? "loss" : "open";
    return `<tr data-kind="${kind}"${ra(x, "paper", { since: x.entry_ms >= (p.since_ms || Infinity), real: !!r })}${x.entry_ms >= (p.since_ms || Infinity) ? ' class="sl"' : ""}>` +
      `<td>${chart}</td><td>${dt(x.entry_ms)}</td><td class="side-${x.side}">${sideWord(x)}</td>` +
      `<td>${x.entry ?? "—"}</td><td>${x.stop ?? "—"}</td><td>${x.target ?? "—"}</td><td>${x.risk_pts ? (+x.risk_pts).toFixed(UNITS.dp) : "—"}</td>` +
      `<td>${x.exit ?? "—"}</td><td>${x.exit_ms && x.status !== "void" ? dt(x.exit_ms) : "—"}</td><td>${res}</td><td>${x.net_usd != null && !x.skipped ? usd(x.net_usd) : x.skipped ? '<small class="mute">skipped</small>' : "—"}</td>` +
      `<td>${r ? `<a href="${esc(r.url)}" target="_blank">#${r.id}</a> ${esc(r.entry)} → ${esc(r.exit ?? "open")} ${r.gross_pts != null ? pts(r.gross_pts) : ""}` : '<span class="mute">not taken</span>'}</td></tr>`;
  }).join("");
  return `<div class="card"><h2>${P ? `Every setup · ${esc(P.label.toLowerCase())}` : "Every paper trade"} <small class="mute">(newest first; green rows: since the version went live; each opens its story)</small></h2>` +
    `<div class="filters"><label><input type="checkbox" data-filter="win" checked> wins</label><label><input type="checkbox" data-filter="loss" checked> losses</label>` +
    `<label><input type="checkbox" data-filter="open" checked> open</label><label><input type="checkbox" data-filter="skipped"> skipped</label><label><input type="checkbox" data-filter="void"> void</label>` +
    (engine === "emabuy" ? `<label><input type="checkbox" data-filter="atrskip" checked> ATR skips</label>` : "") +
    (engine === "trend200" ? `<label><input type="checkbox" data-filter="atrskip" checked> no-trade breaks</label>` : "") +
    `<label><input type="checkbox" data-filter="realonly"> only the ones I took</label></div>` +
    `<div class="scroll"><table id="trades"><thead><tr><th></th><th>Entry (IST)</th><th>Side</th><th>Entry</th><th>Stop</th><th>Target</th><th>Risk</th><th>Exit</th><th>Exit at</th><th>${UNITS.word ? "Result" : "Pts"}</th><th>${UNITS.cur || "$"}</th><th>Your trade</th></tr></thead><tbody>${rows || '<tr><td colspan="12" class="mute">No setup yet.</td></tr>'}</tbody></table></div>${closed.length ? totalsTable(closed, "paper") : ""}</div>`;
}

// ---- totals under a trade table: one table for all, buys and sells, so nothing needs a spreadsheet ---------------------

function summarise(list) {
  const lots = qtyOf();
  const v = list.map((x) => +x.net_pts);
  const sum = (a) => a.reduce((s, y) => s + y, 0);
  const wins = v.filter((y) => y > 0), losses = v.filter((y) => y <= 0);
  let eq = 0, peak = 0, dd = 0, run = 0, worst = 0;
  v.forEach((y) => { eq += y; peak = Math.max(peak, eq); dd = Math.max(dd, peak - eq); run = y <= 0 ? run + 1 : 0; worst = Math.max(worst, run); });
  const stops = list.filter((x) => x.risk_pts).map((x) => +x.risk_pts);
  const holds = list.filter((x) => x.exit_ms).map((x) => x.exit_ms - x.entry_ms);
  return { n: v.length, won: wins.length, lost: losses.length, total: sum(v), money: sum(v) * lots, avg: v.length ? sum(v) / v.length : null, avgMoney: v.length ? (sum(v) * lots) / v.length : null,
    avgWin: wins.length ? sum(wins) / wins.length : null, avgLoss: losses.length ? sum(losses) / losses.length : null, best: v.length ? Math.max(...v) : null, worstTrade: v.length ? Math.min(...v) : null,
    pf: losses.length && sum(losses) !== 0 ? sum(wins) / -sum(losses) : null, stop: stops.length ? sum(stops) / stops.length : null, hold: holds.length ? sum(holds) / holds.length : null, dd: dd * lots, run: worst, lots };
}

// the quantity money is counted for: the units' own (RSI 52/32: 65 = 1 NIFTY lot, its size reads "1 lot (65)"), else the size
function qtyOf() { return UNITS.qty || parseFloat(UNITS.size); }

function holdText(ms) {
  if (ms == null) return "—";
  const m = Math.round(ms / 60000);
  return m < 60 ? `${m} min` : m < 2880 ? `${Math.floor(m / 60)} h ${m % 60} min` : `${(m / 1440).toFixed(1)} days`;
}

function totalsTable(list, lst) {
  const cols = [["All", summarise(list)], ["Buys", summarise(list.filter((x) => x.side === "long"))], ["Sells", summarise(list.filter((x) => x.side === "short"))]];
  const side = { Buys: "long", Sells: "short" };
  const row = (label, f) => `<tr><td>${label}</td>${cols.map(([, s]) => `<td>${s.n ? f(s) : "—"}</td>`).join("")}</tr>`;
  const money = (y) => (y == null ? "—" : usd(y));
  const sf = (n) => (lst ? { list: lst, res: "done", ...(side[n] ? { side: side[n] } : {}) } : null);
  return `<div class="ttl"><h3>Totals</h3><table><tr><th></th>${cols.map(([n]) => `<th>${n}</th>`).join("")}</tr>` +
    `<tr><td>Trades</td>${cols.map(([n, s]) => `<td>${s.n ? tap(`${s.n} ›`, sf(n), s.n) : "—"}</td>`).join("")}</tr>` +
    `<tr><td>Won / lost</td>${cols.map(([n, s]) => `<td>${s.n ? `${tap(String(s.won), sf(n) && { ...sf(n), res: "win" }, s.won)} / ${tap(String(s.lost), sf(n) && { ...sf(n), res: "loss" }, s.lost)}` : "—"}</td>`).join("")}</tr>` + row("Win rate", (s) => pct((100 * s.won) / s.n)) +
    row("Total", (s) => money(s.money)) + row("Total pts", (s) => pts(s.total)) + row("Average per trade", (s) => money(s.avgMoney)) + row("Average per trade pts", (s) => pts(s.avg)) +
    row("Average win", (s) => money(s.avgWin == null ? null : s.avgWin * s.lots)) + row("Average loss", (s) => money(s.avgLoss == null ? null : s.avgLoss * s.lots)) +
    row("Largest win", (s) => money(s.best * s.lots)) + row("Largest loss", (s) => money(s.worstTrade * s.lots)) + row("Profit factor", (s) => (s.pf == null ? "—" : s.pf.toFixed(2))) +
    row("Average stop pts", (s) => (s.stop == null ? "—" : s.stop.toFixed(UNITS.dp))) + row("Average time in trade", (s) => holdText(s.hold)) +
    row("Worst drawdown", (s) => `${UNITS.cur || "$"}${s.dd.toFixed(2)}`) + row("Longest losing run", (s) => s.run) + `</table>` +
    `<p class="mute"><small>After fees and slippage, without funding, at ${esc(UNITS.size)}. Drawdown and losing run are in trade order within each column. Tap a count: those trades.</small></p></div>`;
}

// EMA200 trendline F1: the live chart at the break candle with the line level, entry and stop drawn
// A trade's Story view (89_TRADE_STORY.md): its id is the strategy and the trade's own key, as on its Telegram card.
// The engines read so many days back, so older trades open the chart instead.
const STORY_DAYS = { ema5: 3, emabuy: 7, ngfvg: 21, trend200: 21, asiabo: 21, newsbr: 21, asiafvg: 21, rsi5232: Infinity };  // RSI 52/32 reads its story from the database
function storyId(engine, x) {
  if (engine === "ema5" && x.ret_ms) return `ema5|${x.side}|${x.ret_ms}`;
  if (engine === "emabuy" && x.ret_ms) return `emabuy|long|${x.ret_ms}`;
  if (engine === "trend200" && x.conf_ms) return `trend200|f1|${x.side}|${x.conf_ms}`;
  if (engine === "ngfvg" && x.conf_ms) return `ngfvg|${x.conf_ms}`;
  if (engine === "rsi5232" && x.key) return `rsi5232|${x.key}`;  // a paper position: its card id
  if (engine === "asiafvg" && x.entry_ms) return `asiafvg|${new Date(x.entry_ms).toLocaleDateString("en-CA", { timeZone: "America/New_York" })}`;  // the NY session's card
  if (engine === "asiabo" && x.entry_ms) return `asiabo|${new Date(x.entry_ms).toLocaleDateString("en-CA", { timeZone: "Europe/London" })}`;  // the London day's card
  if (engine === "newsbr" && x.gap_ms) return `newsbr|${x.gap_ms}`;  // the release's card
  return null;
}

function trendBacktestCard(list) {
  const lots = qtyOf();
  let total = 0, totalR = 0;
  const running = list.map((x) => (total += +x.net_pts * lots));
  const by = { stop: "SL", "1R": "SL at entry", "2R": "+1R lock", "3R": "+2R lock", trail: "trail", time: "3 days" };
  const rows = list.map((x, i) => {
    totalR += +x.r;
    return `<tr${ra(x, "bt")}><td>${i + 1}</td><td>${storyA(storyOf("trend200", x, CTX.market))}</td><td>${dt(x.entry_ms)}</td><td class="side-${x.side}">${sideWord(x)}</td><td>${esc(x.level)}</td>` +
      `<td>${esc(x.entry)}</td><td>${esc(x.stop)}</td><td>${(+x.risk_pts).toFixed(UNITS.dp)}</td><td>${esc(x.exit)}</td><td>${dt(x.exit_ms)}</td><td>${esc(by[x.exit_kind] || x.exit_kind)}</td>` +
      `<td>${(+x.r >= 0 ? "+" : "") + (+x.r).toFixed(2)}R</td><td>${pts(x.net_pts)}</td><td>${usd(x.net_usd)}</td><td>${usd(running[i])}</td></tr>`;
  }).reverse().join("");
  return `<div class="card"><h2>Every backtest trade <small class="mute">(${list.length} trades, 9 Jan – 8 Nov 2026, newest first)</small></h2>` +
    `<div class="scroll"><table><thead><tr><th>#</th><th></th><th>Entry (IST)</th><th>Side</th><th>Line</th><th>Entry</th><th>Stop</th><th>Risk</th><th>Exit</th><th>Exit at</th><th>By</th><th>R</th><th>Pts</th><th>$</th><th>Running $</th></tr></thead><tbody>${rows}</tbody>` +
    `<tfoot><tr><th colspan="11" style="text-align:right">Total</th><th>${(totalR >= 0 ? "+" : "") + totalR.toFixed(1)}R</th><th>${pts(list.reduce((s, x) => s + +x.net_pts, 0))}</th><th>${usd(total)}</th><th></th></tr></tfoot></table></div>` +
    totalsTable(list, "bt") +
    `<p class="mute"><small>The live engine's own code over the archived gold minutes (the research lab gives the same 102 trades). “story” tells each trade on the chart (Replay on its day): the line, the break, entry, SL and every step.</small></p></div>`;
}

// RSI 52/32 NIFTY options (doc 104 §3): every backtest trade, each opening its Story view — the whole position told in
// plain words day by day. Trades from 2025 open in Replay on their last day (the chart's candles start 1 Jan 2025);
// older ones open the story over the live chart (story and numbers complete, no candles).
const CHART_FROM = "2025-01-01";
function rsi5232BacktestCard(list) {
  const lots = qtyOf();
  let total = 0;
  const running = list.map((x) => (total += +x.net_pts * lots));
  const rows = list.map((x, i) => {
    const href = storyOf("rsi5232", { ...x, story: x.story || `rsi5232|bt|${x.n}` }, CTX.market);  // 0.2: rsi5232|bt0.2|n; old days' candles on request
    return `<tr${ra(x, "bt")}><td>${x.n}</td><td>${storyA(href)}</td>` +
      `<td>${dt(x.entry_ms)}</td><td>${esc(x.side.toUpperCase())}</td><td>${dt(x.exit_ms)}</td>` +
      `<td>${pts(x.net_pts)}</td><td>${usd(+x.net_pts * lots)}</td><td>${usd(running[i])}</td></tr>`;
  }).reverse().join("");
  return `<div class="card"><h2>Every backtest trade, as a story <small class="mute">(${list.length} trades, newest first)</small></h2>` +
    `<div class="scroll"><table><thead><tr><th>#</th><th></th><th>Opened (IST)</th><th>Side</th><th>Closed</th><th>Pts</th><th>₹ (1 lot)</th><th>Running ₹</th></tr></thead><tbody>${rows}</tbody>` +
    `<tfoot><tr><th colspan="5" style="text-align:right">Total</th><th>${pts(list.reduce((s, x) => s + +x.net_pts, 0))}</th><th>${usd(total)}</th><th></th></tr></tfoot></table></div>` + totalsTable(list, "bt") +
    `<p class="mute"><small>NSE closing prices, after charges and slippage (doc 104 §4). “story” tells the trade in plain words: the signal candle, the option sold and the insurance bought, every day held (NIFTY, the options' prices, the money so far), each roll, the exit and the result — the same numbers as the backtest file. Trades before ${CHART_FROM.slice(0, 4)} read their days' candles from the database on request (candles only: no facts or zones on those days).</small></p></div>`;
}

function backtestTradesCard(list, market) {
  const source = market === "cl" ? "crude" : "coindcx";
  const base = AppLinks.home("/doc/") + `TradeGenomeSentinel/strategy_library/entries/ng-fvg-choch/research/natgas_choch_2026-11-04/results/backtest.html?source=${source}&rule=A&session=${encodeURIComponent("18:00-23:00")}`;
  const lots = qtyOf();
  let total = 0;
  const running = list.map((x) => (total += +x.net_pts * lots));
  const rows = list.map((x, i) => `<tr${ra(x, "bt")}><td>${i + 1}</td><td>${storyA(storyOf("ngfvg", x, market))}</td><td>${dt(x.entry_ms)}</td><td class="side-${x.side}">${sideWord(x)}</td>` +
    `<td>${esc(x.entry)}</td><td>${esc(x.stop)}</td><td>${esc(x.target)}</td><td>${(+x.risk_pts).toFixed(UNITS.dp)}</td><td>${esc(x.exit)}</td><td>${dt(x.exit_ms)}</td><td>${esc(x.exit_kind)}</td>` +
    `<td>${pts(x.net_pts)}</td><td>${usd(x.net_usd)}</td><td>${usd(running[i])}</td><td><a href="${base}&at=${Math.floor(x.conf_ms / 1000)}" target="_blank" rel="noopener" title="The research page's chart of this trade">lab ↗</a></td></tr>`).reverse().join("");
  return `<div class="card"><h2>Every backtest trade <small class="mute">(${list.length} trades, newest first)</small></h2>` +
    `<div class="scroll"><table><thead><tr><th>#</th><th></th><th>Entry (IST)</th><th>Side</th><th>Entry</th><th>Stop</th><th>Target</th><th>Risk</th><th>Exit</th><th>Exit at</th><th>By</th><th>Pts</th><th>$</th><th>Running $</th><th></th></tr></thead><tbody>${rows}</tbody><tfoot><tr><th colspan="11" style="text-align:right">Total</th><th>${pts(list.reduce((s, x) => s + +x.net_pts, 0))}</th><th>${usd(total)}</th><th></th><th></th></tr></tfoot></table></div>` +
    totalsTable(list, "bt") +
    `<p class="mute"><small>“story” tells the trade on the chart in Replay on its day (its CHoCH, FVG, entry, stop, target and exit), from the database minutes. “lab” opens the research page's chart; there, Show → All signals lists every CHoCH and why it did or did not become a trade.</small></p></div>`;
}

// EMA5 and EMA buy (owner 6 Dec 2026: every backtest trade too): the baseline's trades, each opening its story
function plainBacktestCard(list) {
  const lots = qtyOf();
  let total = 0;
  const running = list.map((x) => (total += +x.net_pts * lots));
  const rows = list.map((x, i) => `<tr${ra(x, "bt")}><td>${i + 1}</td><td>${storyA(storyOf(CTX.engine, x, CTX.market))}</td><td>${dt(x.entry_ms)}</td>` +
    `<td class="side-${x.side}">${sideWord(x)}</td><td>${x.risk_pts ? (+x.risk_pts).toFixed(UNITS.dp) : "—"}</td><td>${x.exit_ms ? dt(x.exit_ms) : "—"}</td>` +
    `<td>${pts(x.net_pts)}</td><td>${usd(+x.net_pts * lots)}</td><td>${usd(running[i])}</td></tr>`).reverse().join("");
  return `<div class="card"><h2>Every backtest trade <small class="mute">(${list.length} trades, newest first)</small></h2>` +
    `<div class="scroll"><table><thead><tr><th>#</th><th></th><th>Entry (IST)</th><th>Side</th><th>Risk</th><th>Exit at</th><th>Pts</th><th>Money</th><th>Running</th></tr></thead><tbody>${rows}</tbody>` +
    `<tfoot><tr><th colspan="6" style="text-align:right">Total</th><th>${pts(list.reduce((s, x) => s + +x.net_pts, 0))}</th><th>${usd(total)}</th><th></th></tr></tfoot></table></div>` +
    totalsTable(list, "bt") +
    `<p class="mute"><small>The live engine's own code over the stored history, after fees, at ${esc(UNITS.size)}. “story” tells the trade on the chart in Replay on its day, from the database minutes around it.</small></p></div>`;
}

// Your journal trades on this market (owner 6 Dec 2026): the ones that follow a signal (with that signal's story) and
// the ones that do not, in one list, so every "your trades" number opens its trades.
function realCard(p, real, P) {
  const twins = (P ? p.setups.filter((x) => x.entry_ms >= P.from_ms && x.entry_ms < P.to_ms) : p.setups).filter((x) => x.real);
  const rows = twins.map((x) => ({ r: x.real, twin: x })).concat((real.off_rule || []).map((r) => ({ r, twin: null })))
    .filter(({ r }) => r.opened_ms).sort((a, b) => b.r.opened_ms - a.r.opened_ms);
  if (!rows.length) return `<div class="card"><p class="mute">No journal trade on this market ${P ? "in the period" : "since the paper record starts"}.</p></div>`;
  const body = rows.map(({ r, twin }) => {
    const pnl = r.realized_pnl == null ? null : +r.realized_pnl;
    const res = r.status !== "closed" || pnl == null ? "open" : pnl > 0 ? "win" : "loss";
    return `<tr${ra(r, "real", { ms: r.opened_ms, ses: (twin || r).ses, tday: (twin || r).tday, c: (twin || {}).c, res, net: pnl ?? "", follow: twin ? "yes" : "no", how: r.how || "hand" })}>` +
      `<td>${twin ? storyA(storyOf(CTX.engine, twin, CTX.market), "signal's story ↗") : '<span class="mute" title="Not from a signal of this strategy: no rule story">—</span>'}</td>` +
      `<td>${dt(r.opened_ms)}</td><td class="side-${r.side}">${r.side === "short" ? "▼ SELL" : "▲ BUY"}</td><td>${esc(r.entry ?? "—")}</td><td>${esc(r.exit ?? "open")}</td>` +
      `<td>${r.gross_pts != null ? pts(r.gross_pts) : "—"}</td><td>${pnl == null ? "—" : usd(pnl, r.currency === "INR" ? "₹" : "$")}</td><td style="text-align:left">${twin ? "follows a signal" : esc(r.strategy || "not from a signal")}</td>` +
      `<td><a href="${esc(r.url)}" target="_blank" rel="noopener">#${r.id} ↗</a></td></tr>`;
  }).join("");
  return `<div class="card"><h2>Your real trades <small class="mute">(journal, newest first)</small></h2><div class="scroll"><table><thead><tr><th></th><th>Opened (IST)</th><th>Side</th><th>Entry</th><th>Exit</th><th>Pts</th><th>Journal P&amp;L</th><th style="text-align:left">Signal</th><th></th></tr></thead><tbody>${body}</tbody></table></div>` +
    `<p class="mute"><small>A journal trade follows a signal when it is on the same side and opened within 6 minutes of the rule's entry: its story is that signal's. #id opens the trade in your journal.</small></p></div>`;
}

function filterTrades() {
  if (SHOW) return;  // a tapped number's trades are on screen: the checkboxes wait until ✕ clear
  const on = (k) => { const el = document.querySelector(`[data-filter="${k}"]`); return el ? el.checked : true; };
  document.querySelectorAll("#trades tbody tr[data-kind]").forEach((tr) => {
    tr.style.display = on(tr.dataset.kind) && (!on("realonly") || tr.dataset.real === "1") ? "" : "none";
  });
}



(async () => {
  try {
    if (q.get("id")) await detail(q.get("id"), q.get("market") || "xau");
    else if (q.get("grid")) await list();
    else {
      const own = APP_MAP.services.find((x) => x.market && location.pathname.startsWith(x.path));
      location.replace(AppLinks.home(`/strategies?market=${encodeURIComponent(q.get("only") || (own ? own.id : "all"))}`));
    }
  } catch (e) {
    $app.innerHTML = `<div class="warn">${esc(e.message)}</div>`;
  }
})();
