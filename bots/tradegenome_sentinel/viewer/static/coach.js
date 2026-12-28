// Decision coach card (82_DECISION_COACH_C1_PLAN.md §7), shared by app.js and the Node tests
// (tests/test_sentinel_coach_card.py). Display only: it renders /api/coach (coach/answer.py) and never decides, sizes
// or orders anything itself. Trading view in Live: the full card in the side panel, a one-line summary in the deck
// under the chart (phone), the plan's lines on the chart. Words come from the server; this file adds only labels.
const COACH = {
  ICON: { ok: "✓", amber: "!", stop: "⛔", wait: "⏳" },
  STATE: { READY: "✅", WAIT: "⏳", STAND_ASIDE: "⛔", OPEN: "📈", NONE: "·" },
  COLOR: PAL.live({ entry: "@ink", stop: "@dn", target: "@up", one_r: "@up" }),

  esc(v) { return String(v == null ? "" : v).replace(/[&<>"]/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;" }[c])); },

  // the card the deck, the chart lines and the position card follow: the first one (open, then ready, then forming)
  top(a) { return a && a.cards && a.cards.length ? a.cards[0] : null; },

  beat(b) {
    const e = COACH.esc;
    return `<div class="cbeat ${e(b.status)}"><span class="ci">${COACH.ICON[b.status] || ""}</span><span class="cn">${e(b.beat)}</span>` +
      `<span class="ct">${e(b.text)}<small>${e(b.source || "")}</small></span></div>`;
  },

  money(v) { return v == null ? "—" : `₹${Math.round(+v).toLocaleString("en-IN")}`; },

  size(s, wallet = "INR") {
    const e = COACH.esc;
    if (!s) return "";
    if (s.blocked) return `<div class="csize stop">Size: ${e(s.blocked)}</div>`;
    const cur = (v) => (wallet === "INR" ? COACH.money(v) : `$${(+v).toFixed(2)}`);
    const halves = s.halves && s.halves.length ? ` · halves ${s.halves.map(e).join(" + ")}` : s.full_only ? " · Full only at this size" : "";
    const warn = (s.warnings || []).map((w) => `<div class="cw">${e(w)}</div>`).join("");
    return `<div class="csize"><b>Size ${e(s.qty)}</b> <small>${e(wallet)} wallet · decided by ${e(s.decided_by)}` +
      `${s.risk_wallet != null ? ` · risk ${cur(s.risk_wallet)}` : ""}${halves}${s.half_risk ? " · half risk (brake)" : ""}</small>${warn}</div>`;
  },

  plan(p) {
    const e = COACH.esc;
    if (!p) return "";
    const rr = p.rr != null ? ` · R:R ${e(p.rr)} (${e(p.rr_kind)})` : p.rr_kind ? ` · ${e(p.rr_kind)}` : "";
    const rep = p.replay && p.replay.n ? ` · replay n=${e(p.replay.n)}, avg ${(+p.replay.avg_r).toFixed(3)}R` : "";
    return `<div class="cplan"><div class="cph">Plan: ${e(p.name)} <small>${e(p.source)}${rr}${rep}</small></div>` +
      `<ol>${(p.steps || []).map((x) => `<li>${e(x)}</li>`).join("")}</ol></div>`;
  },

  card(c, dp = 2, wallet = "INR") {
    const e = COACH.esc, s = c.setup, v = c.verdict;
    const side = s.side === "long" ? "▲ long" : "▼ short";
    const lv = [s.entry != null && `entry ${(+s.entry).toFixed(dp)}`, s.stop != null && `SL ${(+s.stop).toFixed(dp)}`,
      s.target != null && `target ${(+s.target).toFixed(dp)}`].filter(Boolean).join(" · ");
    return `<div class="ccard ${e(v.state)}"><div class="csetup">${e(s.name)} · ${side} · ${e(s.stage)}${lv ? ` <small>${lv}</small>` : ""}</div>` +
      `<div class="cverdict"><b>${COACH.STATE[v.state] || ""} ${e(v.title)}</b><span>${e(v.reason)}</span></div>` +
      (s.note ? `<div class="cnote">${e(s.note)}</div>` : "") +
      `<div class="cbeats">${(c.beats || []).map(COACH.beat).join("")}</div>${COACH.plan(c.plan)}${COACH.size(c.size, wallet)}</div>`;
  },

  // the side panel: the market's DAY and SELF once, then one card per setup (or "No setup")
  render(a, dp = 2) {
    const e = COACH.esc;
    if (!a) return '<div class="cempty">Reading the coach…</div>';
    if (a.error) return `<div class="cempty">The coach is not available: ${e(a.error)}</div>`;
    const risk = a.risk_money != null ? `${e(a.risk_pct)} % = ${COACH.money(a.risk_money)} per trade · ${e(a.wallet)} wallet` : `${e(a.risk_pct)} % per trade · balance not read`;
    const head = `<div class="chead"><span>Your rules v${e(a.rules_version)}</span><span>${risk}</span>${a.half_risk ? '<span class="amber">half risk</span>' : ""}</div>`;
    const cards = (a.cards || []).map((c) => COACH.card(c, dp, a.wallet)).join("");
    const none = a.none ? `<div class="ccard NONE"><div class="cverdict"><b>${e(a.none.title)}</b><span>${e(a.none.reason)}</span></div>${COACH.liq(a, dp)}</div>` : "";
    const hidden = a.not_allowed && a.not_allowed.length ? `<div class="cnote">Not in your rules here: ${a.not_allowed.map(e).join(", ")}</div>` : "";
    const miss = a.missing && a.missing.length ? `<div class="cnote">Not read: ${a.missing.map(e).join(" · ")}</div>` : "";
    return head + cards + none + `<div class="cbeats">${[...(a.day || []), ...(a.self || [])].map(COACH.beat).join("")}</div>` + hidden + miss +
      '<div class="cnote">Descriptive only: your rules and the strategy\'s steps. Nothing is ordered from here.</div>';
  },

  liq(a, dp = 2) {
    const e = COACH.esc, l = a.liquidity || {}, px = a.price != null ? +a.price : null;
    const row = (x, dir) => x ? `<div class="cliq">${dir === "up" ? "▲" : "▼"} <b>${(+x.price).toFixed(dp)}</b> ${e(x.name)}` +
      `${px != null ? ` <small>${dir === "up" ? "+" : "−"}${Math.abs(+x.price - px).toFixed(dp)}${a.atr15 ? ` · ${(Math.abs(+x.price - px) / +a.atr15).toFixed(1)} ATR` : ""}</small>` : ""}</div>` : "";
    return row((l.above || [])[0], "up") + row((l.below || [])[0], "dn");
  },

  // the deck under the chart (phone): the top card's verdict in one line, else "No setup" with the nearest liquidity
  compact(a, dp = 2) {
    const e = COACH.esc, c = COACH.top(a);
    if (!a || a.error) return "";
    if (!c) return `<div class="cdeck NONE"><b>${e(a.none ? a.none.title : "No setup")}</b></div>${COACH.liq(a, dp)}`;
    const more = a.cards.length > 1 ? ` <small>+${a.cards.length - 1} more in the panel</small>` : "";
    return COACH.chip(c.setup) + `<div class="cdeck ${e(c.verdict.state)}"><b>${COACH.STATE[c.verdict.state] || ""} ${e(c.verdict.title)}</b> <span>${e(c.verdict.reason)}</span>${more}</div>` +
      (c.size && !c.size.blocked ? `<div class="cdeck2">${e(c.setup.name)} · size ${e(c.size.qty)} · ${e(c.plan.name)}</div>` : "");
  },

  // doc 102 (owner 1 Dec 2026): the setup's chip — its phase and one plain NOW sentence; a tap opens its Story
  PHASE: { forming: "👀 FORMING", setup: "🔎 SETUP", pending: "🟡 PENDING", entered: "🟢 ENTERED", ended: "⚪ ENDED" },
  chip(s, href) {
    const e = COACH.esc;
    if (!s || !s.phase) return "";
    const tag = `<b class="cph ${e(s.phase)}">${COACH.PHASE[s.phase] || e(s.phase)}</b>`, body = `${tag} ${e(s.name)} ${s.side === "long" ? "▲ BUY" : "▼ SELL"}<span class="cnow">${e(s.now || "")}</span>`;
    if (!s.story) return `<div class="cchip">${body}</div>`;
    return href ? `<a class="cchip act" href="${e(href)}">${body}<span>›</span></a>` : `<button type="button" class="cchip act" data-story="${e(s.story)}">${body}<span>›</span></button>`;
  },

  // the top card's plan lines for the chart: entry, SL and the target (full) or +1R (partial / trail)
  lines(a) {
    const c = COACH.top(a);
    if (!c || !c.plan) return [];
    const p = c.plan, out = [];
    if (p.entry != null) out.push({ price: +p.entry, color: COACH.COLOR.entry, title: "coach entry", style: 2 });
    if (p.stop != null) out.push({ price: +p.stop, color: COACH.COLOR.stop, title: "coach SL", style: 2 });
    if (p.target != null) out.push({ price: +p.target, color: COACH.COLOR.target, title: "coach target", style: 2 });
    else if (p.one_r != null) out.push({ price: +p.one_r, color: COACH.COLOR.one_r, title: "coach +1R", style: 3 });
    return out;
  },

  // Other markets (owner 18 Nov): a setup on another market shows on this page too, one tappable line each, linked to
  // that market's Trading view. `host`: AppLinks.at (the page) or "http://name" (tests). `quiet`: also say when no other market has one.
  STAGE: { ready: "ready", open: "in the trade", forming: "forming" },
  others(d, host, quiet = false) {
    const e = COACH.esc, rows = ((d && d.markets) || []).filter((m) => m.cards && m.cards.length);
    const link = typeof host === "function" ? host : (port, rest) => `${host}:${port}${rest}`;  // AppLinks.at in the page
    if (!rows.length) return quiet ? '<div class="cnote">Other markets: no setup right now.</div>' : "";
    return `<div class="cothers">${rows.map((m) => m.cards.map((c) =>
      `<a class="cother ${e(c.state)}" href="${e(link(m.port, c.story ? `/?mode=live&story=${encodeURIComponent(c.story)}` : "/?mode=live&view=trading"))}" title="${e(c.now || c.title)}: ${e(c.reason)}">` +
      `<b>${COACH.STATE[c.state] || ""} ${e(m.label)}</b> ${e(c.name)} ${c.side === "long" ? "▲" : "▼"} ${c.phase ? (COACH.PHASE[c.phase] || e(c.phase)) : COACH.STAGE[c.stage] || e(c.stage)}` +
      `${c.state === "STAND_ASIDE" ? ` · stand aside<small class="cwhy">${e(c.reason)}</small>` : ""} <span>›</span></a>`).join("")).join("")}</div>`;
  },

  // Every strategy trade outside the setups (owner 28 Dec 2026: "coach must take care every things"): builder rules, RSI 52/32
  // and the paper engines, from coach/trades.py. A card per open or finished trade, one line per waiting rule.
  inr(v) { const r = Math.round(+v); return `${r < 0 ? "−" : r > 0 ? "+" : ""}₹${Math.abs(r).toLocaleString("en-IN")}`; },
  cls(v) { return v == null || Math.round(+v) === 0 ? "" : +v > 0 ? "up" : "down"; },
  trade(t, rehost = (u) => u) {
    const e = COACH.esc, px = (v) => (v == null ? "—" : (+v).toFixed(2)), money = t.inr == null ? "" : `<b class="${COACH.cls(t.inr)}">${COACH.inr(t.inr)}</b>`;
    const head = `<div class="ctrh"><b>${e(t.name)} <small>${e(t.tag)}</small></b>${money}</div>`;
    if (t.state === "waiting") return `<div class="ccard ctrade">${head}<span>${e(t.say)}</span></div>`;
    const title = t.state === "over" ? "Trade over" : t.stage === "paper" ? "Nothing for you to do" : "It runs by its own rule";
    const legs = (t.legs || []).map((l) => `<div class="ctrl${l.open ? "" : " shut"}"><span>${l.side === "sold" ? "Sold" : "Bought"} ${e(l.name)}<small>in ${px(l.in)} · ${l.open ? "now" : "closed"} ${px(l.px)}</small></span>` +
      `<b class="${COACH.cls(l.inr)}">${l.inr == null ? "—" : COACH.inr(l.inr)}</b></div>`).join("");
    return `<div class="ccard ctrade OPEN">${head}<div class="cverdict"><b>${t.state === "over" ? "✓" : COACH.STATE.OPEN} ${title}</b><span>${e(t.say)}</span></div>` +
      `${legs}${t.ends ? `<div class="cbeats">${COACH.beat({ beat: "TRIGGER", status: "ok", text: t.ends })}</div>` : ""}` +
      `${t.record ? `<div class="cnote">${e(t.record)}</div>` : ""}${t.url ? `<a class="ctrs" href="${e(rehost(t.url))}">📖 Its story ›</a>` : ""}</div>`;
  },
  trades(list, key, rehost) { return (list || []).filter((t) => t.market === key).map((t) => COACH.trade(t, rehost)).join(""); },
  // the market list: a trade in one short line under its market's name
  tradeLine(t) {
    const legs = (t.legs || []).filter((l) => l.open).length, e = COACH.esc;
    const what = t.state === "open" ? (legs ? `${legs} leg${legs === 1 ? "" : "s"} open` : "open") : t.state === "over" ? "over today" : t.say.replace("Next possible start: ", "starts ").replace(/\.$/, "");
    return `<small class="mktr">${e(t.name)} · ${e(what)}${t.inr == null ? "" : ` <b class="${COACH.cls(t.inr)}">${COACH.inr(t.inr)}</b>`}</small>`;
  },
  tradeLines(list, key) {  // a waiting rule only where nothing runs or ended today: the list stays short
    const own = (list || []).filter((t) => t.market === key), busy = own.filter((t) => t.state !== "waiting");
    return (busy.length ? busy : own).map(COACH.tradeLine).join("");
  },
  // other markets' open trades, one tappable line each, under their setups
  tradesElsewhere(list, key, rehost = (u) => u) {
    const e = COACH.esc, rows = (list || []).filter((t) => t.market !== key && t.state === "open");
    return rows.length ? `<div class="cothers">${rows.map((t) => { const x = `<b>${COACH.STATE.OPEN} ${e(t.label)}</b> ${e(t.name)}${t.inr == null ? "" : ` <b class="${COACH.cls(t.inr)}">${COACH.inr(t.inr)}</b>`}`;
      return t.url ? `<a class="cother OPEN" href="${e(rehost(t.url))}">${x} <span>›</span></a>` : `<div class="cother OPEN">${x}</div>`; }).join("")}</div>` : "";
  },

  // in a trade the position card shows the open setup's plan steps
  openSteps(a) {
    const c = (a && a.cards || []).find((x) => x.setup.stage === "open");
    return c && c.plan ? { name: c.setup.name, plan: c.plan.name, steps: c.plan.steps } : null;
  },
};

if (typeof module !== "undefined") module.exports = COACH;
