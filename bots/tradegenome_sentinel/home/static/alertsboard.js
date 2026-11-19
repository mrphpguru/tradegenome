// The Alerts page across every market (owner 19 Nov 2026): Now · History · Settings, rendered from /api/alerts/board
// (alerts/board.py). Pure: no fetch, no DOM; alerts.html wires it. Links go through `link(url)` (AppLinks.rehost).
const ABoard = {
  IST: 19800,
  ICON: { setups: "🎯", near: "⚪", price: "🔔", levels: "📍", trades: "💼", system: "⚙" },
  STAGE: { watching: "👁", forming: "⏳", ready: "✅", open: "📈" },

  esc(v) { return String(v == null ? "" : v).replace(/[&<>"]/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;" }[c])); },
  hm(ms) { return new Date(ms + ABoard.IST * 1000).toISOString().slice(11, 16); },
  day(ms) { return new Date(ms + ABoard.IST * 1000).toISOString().slice(0, 10); },
  dayName(d, today) {
    if (d === today) return "Today";
    const y = new Date(Date.parse(today + "T00:00:00Z") - 86400000).toISOString().slice(0, 10);
    if (d === y) return "Yesterday";
    const [yy, mm, dd] = d.split("-");
    return `${dd}-${mm}-${yy}`;
  },
  num(v, dp) { return v == null || v === "" ? "—" : (+v).toFixed(dp); },
  dist(x, dp) {
    if (!x) return "";
    const p = +x.pts;
    return `<small>${p >= 0 ? "+" : "−"}${Math.abs(p).toFixed(dp)}${x.atr != null ? ` · ${x.atr} ATR` : ""}</small>`;
  },
  plain(x, dp) {
    if (!x) return "";
    const p = +x.pts;
    return `${p >= 0 ? "+" : "−"}${Math.abs(p).toFixed(dp)}${x.atr != null ? ` · ${x.atr} ATR` : ""}`;
  },
  // the market in view first, then the rest; "all" keeps the server's order
  order(list, market) {
    if (!market || market === "all") return list;
    return list.filter((m) => m.market === market);
  },

  now(d, market) {
    const e = ABoard.esc, out = [];
    for (const m of ABoard.order(d.watching || [], market)) {
      const busy = m.strategies.length || m.alerts.length || m.trades.length;
      if (!busy && market === "all") continue;
      const st = m.strategies.map((s) => `<div class="row st ${e(s.stage)}"><span class="ic">${ABoard.STAGE[s.stage] || "·"}</span>` +
        `<span><b>${e(s.name)}</b>${s.side ? ` ${s.side === "long" ? "▲" : "▼"}` : ""} · ${e(s.stage === "open" ? "in the trade" : s.stage)}` +
        `<small>${e(s.line)}${s.verdict && s.verdict.state === "STAND_ASIDE" ? ` · ⛔ ${e(s.verdict.reason)}` : ""}</small></span></div>`).join("");
      const al = m.alerts.map((a) => `<div class="row al${a.paused ? " paused" : ""}"><span class="ic">🔔</span><span><b>` +
        `${a.kind === "price" ? `${a.direction === "above" ? "▲" : "▼"} ${ABoard.num(a.level, m.dp)}` : `zone ${ABoard.num(a.zone && a.zone.bottom, m.dp)}–${ABoard.num(a.zone && a.zone.top, m.dp)}`}</b> ` +
        `${ABoard.dist(a.dist, m.dp)}<small>${a.repeat ? "every time" : "once"}${a.paused ? " · paused" : ""}${a.note ? " · " + e(a.note) : ""}</small></span>` +
        `<span class="acts"><button type="button" data-act="${a.paused ? "resume" : "pause"}" data-m="${e(m.market)}" data-id="${e(a.id)}">${a.paused ? "▶" : "⏸"}</button>` +
        `<button type="button" data-act="delete" data-m="${e(m.market)}" data-id="${e(a.id)}">🗑</button></span></div>`).join("");
      const tr = m.trades.map((t) => `<div class="row tr"><span class="ic">💼</span><span><b>${t.side === "long" ? "▲ LONG" : "▼ SHORT"} ${e(t.qty)} @ ${e(t.entry)}</b>` +
        `<small>SL ${t.stop != null ? e(t.stop) : "none"} · TP ${t.target != null ? e(t.target) : "none"}${t.last != null ? ` · now ${e(t.last)}` : ""}` +
        `${t.open_pnl != null ? ` · open ${e(t.open_pnl)} ${e(t.currency || "")}` : ""}</small></span></div>`).join("");
      const lv = m.levels_on && m.levels.length ? `<div class="row lv"><span class="ic">📍</span><span>${m.levels_n} untouched key levels, the nearest:` +
        m.levels.map((l) => `<small>${e(l.name)} ${ABoard.num(l.price, m.dp)} (${ABoard.plain(l.dist, m.dp)})</small>`).join("") + "</span></div>" : "";
      out.push(`<section class="mk"><h3><span>${e(m.label)}</span><small>${m.price != null ? ABoard.num(m.price, m.dp) : ""}</small>` +
        `<button type="button" class="add" data-add="${e(m.market)}">＋ Alert</button></h3>` +
        (st ? `<div class="grp">Strategies watching</div>${st}` : "") +
        `<div class="grp">Your alerts waiting to fire</div>${al || '<div class="none">none</div>'}` +
        (tr ? `<div class="grp">Your open trades</div>${tr}` : "") + lv + (m.coach_error ? `<div class="none">strategies not read: ${e(m.coach_error)}</div>` : "") + "</section>");
    }
    return out.join("") || '<div class="none">Nothing is watching on these markets.</div>';
  },

  outcome(r) {
    if (!r.trade) return "";
    const res = r.result || {}, o = r.outcome;
    if (o === "open" && /heads_up|forming|armed/.test(r.event || "")) return "";  // a heads-up that is not (yet) a setup has no outcome
    const word = o === "won" || o === "lost" || o === "breakeven"
      ? `${o}${res.r != null ? ` ${res.r >= 0 ? "+" : "−"}${Math.abs(res.r).toFixed(2)}R` : ""}`
      : o === "no trade" ? (res.no_trade || "no trade") : "open";
    const dec = r.decision ? `<span class="chip dec">${r.decision === "took" ? "you took it" : "you left it"}</span>` : "";
    return `<span class="chip ${ABoard.esc(o.replace(" ", "-"))}">${ABoard.esc(word)}</span>${dec}`;
  },

  // what price did after a plain price alert fired (owner 19 Nov): from the 1M candles of the following hour
  after(r) {
    const a = r.after;
    if (!a) return "";
    const dp = r.dp == null ? 2 : r.dp, f = (v) => (+v === 0 ? "at the level" : `${Math.abs(+v).toFixed(dp)} ${+v > 0 ? "above" : "below"}`);
    const head = a.h1 != null ? `15 min later ${f(a.m15)} · 1 h later ${f(a.h1)}`
      : a.m15 != null ? `15 min later ${f(a.m15)} · now (${a.minutes} min) ${f(a.now)}` : `now (${a.minutes} min) ${f(a.now)}`;
    const back = a.closed_back_min != null ? `closed back ${a.up ? "below" : "above"} the level after ${a.closed_back_min} min`
      : a.minutes >= 60 ? `no close back ${a.up ? "below" : "above"} the level within the hour` : `no close back ${a.up ? "below" : "above"} yet`;
    return `<small class="after">↳ ${head} · ran on ${Math.abs(+a.ran).toFixed(dp)} · came back ${Math.abs(+a.back).toFixed(dp)} · ${back}</small>`;
  },

  history(rows, on, market, link = (u) => u) {
    const e = ABoard.esc, shown = rows.filter((r) => on.has(r.category) && (!market || market === "all" || r.market === market));
    if (!shown.length) return '<div class="none">No alerts in this window with these filters.</div>';
    const today = ABoard.day(Date.now());
    let html = "", last = null;
    for (const r of shown) {
      const d = ABoard.day(r.at_ms);
      if (d !== last) { html += `<div class="dayh">${e(ABoard.dayName(d, today))}</div>`; last = d; }
      const title = (r.title || "").replace(/^TradeGenome · /, "");
      const first = (r.text || "").split("\n")[0];
      const notes = (r.notes || []).length ? `<small class="note">📝 ${e(r.notes[r.notes.length - 1])}</small>` : "";
      const href = r.url ? link(r.url) : null;
      html += `<${href ? `a href="${e(href)}"` : "div"} class="hrow ${e(r.category)}"><span class="t">${ABoard.hm(r.at_ms)}</span>` +
        `<span class="ic">${ABoard.ICON[r.category] || "·"}</span><span class="b"><b>${e(title)}</b><small>${e(first)}</small>${ABoard.after(r)}${notes}</span>` +
        `<span class="o">${ABoard.outcome(r)}</span></${href ? "a" : "div"}>`;
    }
    return html;
  },

  results(list, market) {
    const e = ABoard.esc, xs = ABoard.order(list || [], market);
    if (!xs.length) return "";
    return '<div class="grp">Strategy results <small>live, since each went live on that market</small></div>' + xs.map((r) => {
      const s = r.score;
      return `<div class="row res"><span class="ic">🎯</span><span><b>${e(r.label)} · ${e(r.name)}</b><small>${s ? `${s.trades} trades · ${s.won} won` +
        `${s.net != null ? ` · ${+s.net >= 0 ? "+" : "−"}${Math.abs(+s.net)} ${e(s.unit)}` : ""}${s.open ? ` · ${s.open} open` : ""}` : "no trades yet"}</small></span></div>`;
    }).join("");
  },

  // Settings (owner 19 Nov): delivery once for all markets, this device's pop-ups, then per market key levels and
  // open-trade alerts (points with the ATR beside them) and each strategy's alert options; its rule numbers read only.
  tog(attrs, on, label, sub = "") {
    return `<label class="set"><input type="checkbox" ${attrs}${on ? " checked" : ""}${on === null ? ' data-mixed="1"' : ""}>` +
      `<span>${label}${on === null ? " <small>(differs by market)</small>" : ""}${sub ? `<small>${sub}</small>` : ""}</span></label>`;
  },
  atrOf(v, atr) { return v && atr && +atr > 0 ? `≈ ${(+v / +atr).toFixed(2)} ATR` : ""; },
  forms(f, market, device, link = (u) => u) {
    if (!f) return "";
    const e = ABoard.esc, d = f.delivery || {};
    const paused = (f.markets || []).find((m) => m.paused_until);
    let h = `<section class="mk"><h3><span>Delivery · all markets</span></h3>` +
      ABoard.tog('data-set="telegram" data-scope="all"', d.telegram, "Telegram") +
      ABoard.tog('data-set="push" data-scope="all"', d.push, "Pop-ups", "on every device that switched them on (below)") +
      ABoard.tog('data-set="session_only" data-scope="all"', d.session_only, "Market hours only", "no alerts while the market is closed") +
      ABoard.tog('data-set="sound" data-scope="all"', d.sound, "Sound", "a chime on an open chart page") +
      `<div class="set"><span>Pause all alerts${paused ? `<small>⏸ paused until ${e(paused.paused_until)}</small>` : ""}</span><span class="acts">` +
      (f.snooze_minutes || []).map((n) => `<button type="button" data-pause="${n}">${n >= 60 ? `${n / 60} h` : `${n} min`}</button>`).join("") +
      `${paused ? '<button type="button" data-pause="0">Resume</button>' : ""}</span></div>` +
      `<div class="set"><span>Send a test<small>through Telegram and pop-ups</small></span><span class="acts"><button type="button" data-act="test" data-m="${e((f.markets[0] || {}).market)}">Send</button></span></div></section>`;
    h += `<section class="mk"><h3><span>This device</span></h3>${device || ""}</section>`;
    for (const m of ABoard.order(f.markets || [], market)) {
      const dp = m.dp == null ? 2 : m.dp, num = (k, v, label, sub) => `<label class="set"><span>${label}<small>${sub}</small></span>` +
        `<input class="num" inputmode="decimal" data-set="${k}" data-scope="${e(m.market)}" value="${e(v == null ? "" : v)}" placeholder="—"></label>`;
      const strat = m.strategies.map((st) => {
        const prefs = Object.entries(st.prefs || {}).map(([k, v]) => k === "near_min"
          ? num(`${st.engine}.${k}`, v, (f.words || {})[k] || k, "messages only, never the rule")
          : ABoard.tog(`data-set="${st.engine}.${k}" data-scope="${e(m.market)}"`, !!v, (f.words || {})[k] || k)).join("");
        const rule = Object.entries(st.rule || {}).map(([k, v]) => `${e(k.replace(/_/g, " "))} ${e(v)}`).join(" · ");
        const diff = Object.keys(st.differs || {}).length ? `<small class="amb">differs from version ${e(st.version)}: ${Object.entries(st.differs)
          .map(([k, x]) => `${e(k.replace(/_/g, " "))} ${e(x.now)} (version ${e(x.version)})`).join(" · ")}</small>` : "";
        const url = st.id ? link(`${m.strategies_url}?id=${encodeURIComponent(st.id)}&market=${encodeURIComponent(m.market)}`) : link(m.strategies_url);
        return `<div class="grp">${e(st.name)}</div>${prefs || '<div class="none">alerts always on for this strategy</div>'}` +
          `<a class="row link" href="${e(url)}"><span class="ic">🔒</span><span>Rule ${e(st.version || "")} (read only)<small>${rule || "—"}</small>${diff}` +
          `<small>change = a new version, tested first ›</small></span></a>`;
      }).join("");
      h += `<section class="mk"><h3><span>${e(m.label)}</span>${m.atr15 ? `<small>ATR(15M) ${(+m.atr15).toFixed(dp)}</small>` : ""}</h3>` +
        `<div class="grp">Key levels</div>` + ABoard.tog(`data-set="levels" data-scope="${e(m.market)}"`, !!m.levels, "Key-level alerts", "untouched PDH / PDL, EQ highs / lows, 4H levels") +
        num("level_near", m.level_near, "Alert when price is within", `points ${ABoard.atrOf(m.level_near, m.atr15)}`) +
        `<div class="grp">Your open trades</div>` + ABoard.tog(`data-set="trades" data-scope="${e(m.market)}"`, !!m.trades, "Open-trade alerts", "near your SL / TP and at the amounts below") +
        num("near", m.near, "Near SL / TP within", `points ${ABoard.atrOf(m.near, m.atr15)}`) +
        num("pnl_loss", m.pnl_loss, "Alert at an open loss of", "in the trade's currency · empty = off") +
        num("pnl_gain", m.pnl_gain, "Alert at an open gain of", "in the trade's currency · empty = off") +
        (strat ? `<div class="grp">Strategy alerts</div>${strat}` : "") +
        `<a class="row link" href="${e(link(m.settings_url))}"><span class="ic">⚙</span><span>The chart's alert drawer<small>the same settings on the ${e(m.label)} chart</small></span><span>›</span></a></section>`;
    }
    return h;
  },

  // the one-line strip above the tabs: are alerts reaching me?
  strip(channels) {
    const xs = channels || [], tg = xs.filter((c) => c.telegram).length, paused = xs.filter((c) => c.paused_until);
    return `${tg === xs.length ? "✓ Telegram on every market" : `Telegram on ${tg} of ${xs.length} markets`}` +
      `${paused.length ? ` · ⏸ paused: ${paused.map((c) => ABoard.esc(c.label)).join(", ")}` : " · not paused"}`;
  },
};
if (typeof module !== "undefined") module.exports = ABoard;
