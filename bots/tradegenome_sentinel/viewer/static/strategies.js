// Sentinel · Strategies (49_STRATEGY_TRACKING.md): every tracked strategy per market, measured three times —
// backtest (the live engine's code on the stored history), paper (the same code on the live recorder's candles after
// the backtest data ends) and real (your journal trades linked to the paper trade they follow). Read-only.
"use strict";
const $app = document.getElementById("app");
const q = new URLSearchParams(location.search);
const esc = (s) => String(s ?? "").replace(/[&<>"]/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;" }[c]));
const IST = 5.5 * 3600e3;
const day = (ms) => new Date(ms + IST).toISOString().slice(0, 10);
const dt = (ms) => { const s = new Date(ms + IST).toISOString(); return `${s.slice(5, 10)} ${s.slice(11, 16)}`; };
const usd = (v) => (v == null ? "—" : `<span class="${+v > 0 ? "pos" : +v < 0 ? "neg" : ""}">${+v < 0 ? "−" : "+"}$${Math.abs(+v).toFixed(2)}</span>`);
const pts = (v) => (v == null ? "—" : `<span class="${+v > 0 ? "pos" : +v < 0 ? "neg" : ""}">${+v > 0 ? "+" : ""}${(+v).toFixed(2)}</span>`);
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

// ---- list ----------------------------------------------------------------------------------------------------------

async function list() {
  const d = await get("/api/strategies");
  document.title = "Sentinel · Strategies";
  const mk = d.markets;
  const head = `<tr><th style="width:220px">Strategy</th>${mk.map((m) => `<th>${esc(m.label)} <span class="pill ${m.state === "connected" ? "live" : m.state}">${m.state === "connected" ? "connected" : m.state === "branch" ? "on branch" : "planned"}</span><div class="tag">${esc(m.note)}</div></th>`).join("")}</tr>`;
  const rows = d.strategies.map((s) => {
    const cells = mk.map((m) => {
      const c = d.cards.find((x) => x.id === s.id && x.market.key === m.key) || {};
      const href = `/strategies?id=${encodeURIComponent(s.id)}&market=${m.key}`;
      if (c.error) return `<td data-m="${esc(m.label)}"><a class="cell" href="${href}">${pill(c.status)}<div class="n neg">${esc(c.error)}</div></a></td>`;
      if (!c.backtest) return `<td data-m="${esc(m.label)}" class="${c.status && c.status !== "not tested" ? "" : "untested"}"><a class="cell" href="${href}">${pill(c.status || "not tested")}<div class="n">no backtest on this market yet</div></a></td>`;
      const p = c.paper || {}, b = c.backtest, r = c.real || {};
      return `<td data-m="${esc(m.label)}"><a class="cell" href="${href}">${light(c.health)}${pill(c.status)} <small class="mute">${c.since ? `since ${esc(c.since)}` : ""}</small>` +
        `<div class="n">${esc(c.health ? c.health.text : "")}</div>` +
        `<div class="n">Backtest <b>${b.trades}</b> · ${pct(b.win_pct)} · ${pts(b.avg_pts)} pts/trade</div>` +
        `<div class="n">Paper live <b>${p.trades || 0}</b> · ${pct(p.win_pct)} · ${usd(p.net_usd)}</div>` +
        `<div class="n">Real ${r.error ? `<span class="neg">${esc(r.error)}</span>` : r.trades != null ? `<b>${r.linked}</b> linked of ${r.trades} journal trades` : "—"}</div></a></td>`;
    }).join("");
    return `<tr><td><a href="/strategies?id=${encodeURIComponent(s.id)}&market=xau"><b>${esc(s.name)}</b></a> <span class="pill">v${esc(s.version)}</span> <small class="mute">${esc(s.timeframe)}</small>` +
      `<div class="tag" style="margin-top:6px">${esc(s.idea)}</div></td>${cells}</tr>`;
  }).join("");
  $app.innerHTML = `<div class="card"><h2>Strategies tracked in Sentinel</h2><table class="matrix">${head}${rows}</table>` +
    `<p class="mute"><small>New strategies are added to <code>bots/tradegenome_sentinel/strategies/registry.json</code> when they get a live engine; ideas and backtests live in the strategy library.</small></p></div>` +
    `<div class="card"><h2>How a strategy is tracked</h2><div class="tracks">` +
    `<div><b>1 · Backtest</b> <span class="mute">(expected)</span><br><small class="mute">The live engine's own code run over the stored history: win %, average points, stop size, trades a week, worst drawdown and losing run.</small></div>` +
    `<div><b>2 · Paper live</b> <span class="mute">(the rule on today's market)</span><br><small class="mute">The same code on the live recorder's candles after the backtest data ends. Gap 1 → 2 = <b>the market changed</b>.</small></div>` +
    `<div><b>3 · Real</b> <span class="mute">(what you did)</span><br><small class="mute">Your journal trades, linked to the signal they follow (same side, within 6 minutes). Gap 2 → 3 = <b>execution</b>: skipped signals, slippage, early exits.</small></div>` +
    `</div><p class="mute"><small><span class="light l-ok"></span>in line · <span class="light l-early"></span>too early (fewer than 10 trades) · <span class="light l-watch"></span>watch: something differs · <span class="light l-alert"></span>outside the backtest range: stop and review</small></p></div>`;
}

// ---- one strategy on one market ------------------------------------------------------------------------------------

async function detail(id, market) {
  const d = await get(`/api/strategies/detail?id=${encodeURIComponent(id)}&market=${encodeURIComponent(market)}`);
  const s = d.strategy, b = d.baseline, p = d.paper, h = d.health, real = d.real;
  document.title = `Sentinel · ${s.name} · ${d.market.label}`;
  const reg = await get("/api/strategies");
  const tabs = reg.markets.map((m) => {
    const st = (s.markets[m.key] || {}).status || "not tested";
    return `<a class="${m.key === market ? "on" : st === "not tested" ? "off" : ""}" href="/strategies?id=${encodeURIComponent(id)}&market=${m.key}">${esc(m.label)} · ${esc(st)}</a>`;
  }).join("");
  let html = `<div style="display:flex;align-items:baseline;gap:12px;flex-wrap:wrap"><h2 style="margin:0;font-size:20px">${esc(s.name)}</h2>` +
    `<span class="pill">v${esc(s.version)}</span><span class="mute">${esc(s.timeframe)} · ${esc(d.market.label)}</span>${pill(d.market_status.status)}` +
    `${d.market_status.since ? `<span class="mute">live since ${esc(d.market_status.since)}</span>` : ""}` +
    `${d.computed_ms ? `<small class="mute" title="Answered from memory; refreshed in the background at most once a minute">updated ${dt(d.computed_ms).slice(6)} IST</small>` : ""}</div>` +
    `<div class="tabs">${tabs}</div>`;
  if (d.settings && !d.settings.ok) {
    html += `<div class="warn"><b>The live engine is not running version ${esc(s.version)}.</b> Its signals and Telegram messages follow other settings, so they are not this strategy. ` +
      `Differences: ${d.settings.diffs.map(esc).join(" · ")}. Switch on the chart page (Alerts → EMA5 → “Use rule ${esc(s.version)}”).</div>`;
  }
  if (h) {
    html += `<div class="banner ${h.level}"><span class="light l-${h.level}" style="width:16px;height:16px;margin-top:3px"></span><div><div class="big">${esc(h.text)}</div>` +
      `<ul class="checks">${h.checks.map((c) => `<li><span class="light l-${c.level}"></span>${esc(c.text)}</li>`).join("")}</ul></div></div>`;
  }
  if (!b) {
    html += `<div class="card"><h2>Not tracked on ${esc(d.market.label)} yet</h2><p class="mute">${esc(d.market.note)}. This strategy has no backtest on this market, so there is nothing to compare live results with. ` +
      `Next steps: backtest it on this market's history, then add a baseline and switch the live engine on.</p></div>`;
  }
  html += `<div class="grid2"><div>` + rulesCard(s) + `</div><div>` + (b ? compareCard(b, p, real) : "") + (real ? gapCard(real) : "") + `</div></div>`;
  if (b && p) html += monthCard(b, p) + sessionCard(b, p);
  if (p) html += tradesCard(p, market, s.engine);
  if (real && real.off_rule && real.off_rule.length) html += offCard(real);
  if (b) html += `<p class="mute"><small>Backtest: ${esc(b.engine)} on ${esc(b.data.file)} (sha ${esc(b.data.sha256)}), ${day(b.data.from_ms)} → ${day(b.data.to_ms)}, built ${esc(b.built_utc)}. ` +
    `Paper: recorded live candles from ${p && p.first_ms ? day(p.first_ms) : "—"}, only trades entering after the backtest data ends. Fees 0.01 % per fill, 0.40 lots, both levels in one minute = the stop.</small></p>`;
  $app.innerHTML = html;
  $app.querySelectorAll("[data-filter]").forEach((el) => (el.onchange = () => filterTrades()));
  filterTrades();
}

function rulesCard(s) {
  return `<div class="card"><h2>Rules · version ${esc(s.version)}</h2><p class="mute" style="margin-top:0">${esc(s.idea)}</p>` +
    `<ul class="rules">${s.rules.map((r) => `<li><b>${esc(r.step)}</b><span>${esc(r.text)}</span></li>`).join("")}</ul>` +
    `<h3>Backtest evidence</h3><table>${s.evidence.map((e) => `<tr><td>${esc(e.period)}</td><td>${esc(e.result)}</td></tr>${e.note ? `<tr><td colspan="2" class="mute" style="text-align:left"><small>${esc(e.note)}</small></td></tr>` : ""}`).join("")}</table>` +
    `<p><b>Verdict:</b> ${esc(s.verdict)}</p>` +
    `<h3>Versions</h3><table>${s.history.slice().reverse().map((v) => `<tr><td><b>${esc(v.version)}</b></td><td class="mute" style="text-align:left">${esc(v.date)}</td><td style="text-align:left;white-space:normal">${esc(v.change)}</td></tr>`).join("")}</table>` +
    `<p class="mute"><small>Spec: ${esc(s.spec)}<br>Research: ${esc(s.research)}</small></p></div>`;
}

function compareCard(b, p, real) {
  const B = b.stats, P = (p && p.stats) || {}, L = (p && p.since_live) || {};
  const row = (label, f, note) => `<tr><td>${label}${note ? ` <small class="mute">${note}</small>` : ""}</td><td>${f(B)}</td><td>${f(P)}</td><td>${f(L)}</td></tr>`;
  const n = (k) => (x) => (x[k] == null ? "—" : esc(x[k]));
  return `<div class="card"><h2>Expected vs live</h2><table>` +
    `<tr><th></th><th>Backtest<br><small>${day(b.data.from_ms)} → ${day(b.data.to_ms)}</small></th><th>Paper live<br><small>after the backtest data</small></th><th>Since version went live<br><small>${p && p.since_ms ? day(p.since_ms) : "—"}</small></th></tr>` +
    row("Trades", n("trades")) + row("Won", (x) => pct(x.win_pct)) + row("Net after fees", (x) => usd(x.net_usd)) +
    row("Per trade", (x) => pts(x.avg_pts), "pts") + row("Average win", (x) => pts(x.avg_win_pts), "pts") + row("Average loss", (x) => pts(x.avg_loss_pts), "pts") +
    row("Profit factor", n("pf")) + row("Average stop", n("avg_risk_pts"), "pts") + row("Trades a week", n("per_week")) +
    row("Worst drawdown", (x) => (x.worst_dd_usd == null ? "—" : `$${x.worst_dd_usd.toFixed(2)}`)) + row("Longest losing run", n("worst_streak")) +
    `</table>${p ? `<p class="mute"><small>Paper also: ${p.open} open · ${p.skipped} skipped (a trade was open) · ${p.void} void (stop not beyond the entry)${p.atr_skipped ? ` · ${p.atr_skipped} skipped for a stop over the ATR limit` : ""}.</small></p>` : ""}` +
    periodsTable(b) + `</div>`;
}

function periodsTable(b) {
  const rows = Object.entries(b.periods).map(([k, v]) => `<tr><td>${esc(k)}</td><td>${v.trades}</td><td>${pct(v.win_pct)}</td><td>${usd(v.net_usd)}</td><td>${esc(v.pf ?? "—")}</td><td>${esc(v.per_week ?? "—")}</td></tr>`).join("");
  return `<h3>Backtest by period</h3><table><tr><th>Period</th><th>Trades</th><th>Won</th><th>Net</th><th>PF</th><th>A week</th></tr>${rows}</table>`;
}

function gapCard(real) {
  if (real.error) return `<div class="card"><h2>Your real trades</h2><p class="neg">${esc(real.error)}</p><p class="mute"><small>Backtest and paper still work; the journal database (Laragon MySQL) is needed for this part.</small></p></div>`;
  const g = real.gap || {};
  return `<div class="card"><h2>Your real trades vs the rule</h2><div class="kv">` +
    `<span>Journal trades in the period</span><b>${real.trades}</b>` +
    `<span>Signals you took</span><b>${g.taken ?? 0} of ${g.signals ?? 0}${g.taken_pct != null ? ` (${g.taken_pct} %)` : ""}</b>` +
    `<span>Signals you skipped</span><b>${g.skipped ?? 0}</b>` +
    `<span>Entry vs the rule's entry</span><b>${g.avg_entry_slip_pts == null ? "—" : `${Math.abs(g.avg_entry_slip_pts).toFixed(2)} pts ${g.avg_entry_slip_pts > 0 ? '<span class="neg">worse</span>' : '<span class="pos">better</span>'}`}</b>` +
    `<span>Your result vs the paper trade</span><b>${g.avg_result_gap_pts == null ? "—" : `${pts(g.avg_result_gap_pts)} pts a trade (${usd(g.result_gap_usd)})`}</b>` +
    `<span>Trades not from a signal</span><b>${real.off_rule.length}</b></div>` +
    `<p class="mute"><small>A journal trade links to a signal when it is on the same side and opened within 6 minutes of the rule's entry. Results compare points before fees.</small></p></div>`;
}

function monthCard(b, p) {
  const months = [...new Set([...Object.keys(b.by_month), ...Object.keys(p.by_month)])].sort();
  const cell = (x) => (x ? `${x.trades} · ${pct(x.win_pct)} · ${usd(x.net_usd)}` : '<span class="mute">—</span>');
  const max = Math.max(1, ...months.map((m) => Math.abs((b.by_month[m] || p.by_month[m] || {}).net_usd || 0)));
  const bar = (x) => (x ? `<span class="bar" style="width:${Math.round(60 * Math.abs(x.net_usd) / max)}px;background:${x.net_usd >= 0 ? "#22c55e" : "#ef4444"}"></span>` : "");
  return `<div class="card"><h2>Month by month</h2><table><tr><th>Month (IST)</th><th>Backtest · trades · won · net</th><th></th><th>Paper live · trades · won · net</th><th></th></tr>` +
    months.map((m) => `<tr><td>${m}</td><td>${cell(b.by_month[m])}</td><td style="text-align:left">${bar(b.by_month[m])}</td><td>${cell(p.by_month[m])}</td><td style="text-align:left">${bar(p.by_month[m])}</td></tr>`).join("") +
    `</table><p class="mute"><small>Backtest months use the stored history; paper months use the live recorder's candles after it ends. A month in both columns has a week of each at most.</small></p></div>`;
}

function sessionCard(b, p) {
  const names = ["Asia", "London", "New York", "other"].filter((k) => b.by_session[k] || p.by_session[k]);
  const cell = (x) => (x ? `${x.trades} · ${pct(x.win_pct)} · ${pts(x.avg_pts)} pts` : '<span class="mute">—</span>');
  return `<div class="card"><h2>When it happens (session, UTC hours)</h2><table><tr><th>Session</th><th>Backtest · trades · won · per trade</th><th>Paper live · trades · won · per trade</th></tr>` +
    names.map((k) => `<tr><td>${k}</td><td>${cell(b.by_session[k])}</td><td>${cell(p.by_session[k])}</td></tr>`).join("") +
    `</table><p class="mute"><small>Asia 23–07 · London 07–12 · New York 12–21 UTC. A session that does worse live than in the backtest is a place to look first.</small></p></div>`;
}

function tradesCard(p, market, engine) {
  const now = Date.now();
  const rows = p.setups.map((x) => {
    const res = x.status === "win" || x.status === "loss" ? `${pts(x.net_pts)}` : x.status === "void" ? '<span class="mute">void</span>'
      : x.status === "skip" ? `<span class="mute" title="stop more than the ATR limit below the entry">ATR skip${x.ratio ? ` ${esc(x.ratio)}×` : ""}</span>` : x.entry == null ? "waiting" : "open";
    const r = x.real;
    const link = engine === "emabuy" ? `/?mode=live&ebpast=30&ebsel=${x.entry_ms}` : `/?mode=live&ema5past=30&e5sel=${x.entry_ms}`;
    const chart = market === "xau" && now - x.entry_ms < 28 * 86400e3 ? `<a href="${link}" title="Open the chart at this setup">chart ↗</a>` : '<span class="mute" title="Older than the chart\'s 30-day overlay">—</span>';
    const kind = x.skipped ? "skipped" : x.status === "void" ? "void" : x.status === "skip" ? "atrskip" : x.status === "win" ? "win" : x.status === "loss" ? "loss" : "open";
    return `<tr data-kind="${kind}" data-real="${r ? 1 : 0}"${x.entry_ms >= (p.since_ms || Infinity) ? ' style="background:#0f1f17"' : ""}>` +
      `<td>${dt(x.entry_ms)}</td><td class="side-${x.side}">${x.side === "short" ? "▼ SELL" : "▲ BUY"}</td>` +
      `<td>${x.entry ?? "—"}</td><td>${x.stop ?? "—"}</td><td>${x.target ?? "—"}</td><td>${x.risk_pts ? (+x.risk_pts).toFixed(2) : "—"}</td>` +
      `<td>${x.exit ?? "—"}</td><td>${x.exit_ms && x.status !== "void" ? dt(x.exit_ms) : "—"}</td><td>${res}</td><td>${x.net_usd != null && !x.skipped ? usd(x.net_usd) : x.skipped ? '<small class="mute">skipped</small>' : "—"}</td>` +
      `<td>${r ? `<a href="${esc(r.url)}" target="_blank">#${r.id}</a> ${esc(r.entry)} → ${esc(r.exit ?? "open")} ${r.gross_pts != null ? pts(r.gross_pts) : ""}` : '<span class="mute">not taken</span>'}</td><td>${chart}</td></tr>`;
  }).join("");
  return `<div class="card"><h2>Every live setup <small class="mute">(newest first; green rows: since the version went live)</small></h2>` +
    `<div class="filters"><label><input type="checkbox" data-filter="win" checked> wins</label><label><input type="checkbox" data-filter="loss" checked> losses</label>` +
    `<label><input type="checkbox" data-filter="open" checked> open</label><label><input type="checkbox" data-filter="skipped"> skipped</label><label><input type="checkbox" data-filter="void"> void</label>` +
    (engine === "emabuy" ? `<label><input type="checkbox" data-filter="atrskip" checked> ATR skips</label>` : "") +
    `<label><input type="checkbox" data-filter="realonly"> only the ones I took</label></div>` +
    `<div class="scroll"><table id="trades"><thead><tr><th>Entry (IST)</th><th>Side</th><th>Entry</th><th>Stop</th><th>Target</th><th>Risk</th><th>Exit</th><th>Exit at</th><th>Pts</th><th>$</th><th>Your trade</th><th></th></tr></thead><tbody>${rows || '<tr><td colspan="12" class="mute">No setup yet.</td></tr>'}</tbody></table></div></div>`;
}

function filterTrades() {
  const on = (k) => { const el = document.querySelector(`[data-filter="${k}"]`); return el ? el.checked : true; };
  document.querySelectorAll("#trades tbody tr[data-kind]").forEach((tr) => {
    tr.style.display = on(tr.dataset.kind) && (!on("realonly") || tr.dataset.real === "1") ? "" : "none";
  });
}

function offCard(real) {
  const rows = real.off_rule.slice().reverse().map((r) => `<tr><td>${r.opened_ms ? dt(r.opened_ms) : "—"}</td><td class="side-${r.side}">${r.side === "short" ? "▼ SELL" : "▲ BUY"}</td>` +
    `<td>${esc(r.entry)}</td><td>${esc(r.exit ?? "open")}</td><td>${r.gross_pts != null ? pts(r.gross_pts) : "—"}</td><td>${esc(r.realized_pnl ?? "—")} ${esc(r.currency)}</td><td style="text-align:left">${esc(r.strategy)}</td><td><a href="${esc(r.url)}" target="_blank">#${r.id}</a></td></tr>`).join("");
  return `<div class="card"><details><summary><b>Your other trades on this market</b> <span class="mute">(${real.off_rule.length}, not linked to a signal of this strategy)</span></summary>` +
    `<table><tr><th>Opened (IST)</th><th>Side</th><th>Entry</th><th>Exit</th><th>Pts</th><th>Journal P&amp;L</th><th>Journal strategy</th><th></th></tr>${rows}</table></details></div>`;
}

(async () => {
  try {
    if (q.get("id")) await detail(q.get("id"), q.get("market") || "xau");
    else await list();
  } catch (e) {
    $app.innerHTML = `<div class="warn">${esc(e.message)}</div>`;
  }
})();
