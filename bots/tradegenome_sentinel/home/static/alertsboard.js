// The Alerts page across every market (doc 83 design; owner 19 Nov 2026): Watching · History · Settings, rendered from
// /api/alerts/board (alerts/board.py). Pure: no fetch, no DOM; alerts.html wires it. Links go through `link(url)`.
const ABoard = {
  IST: 19800,
  ICONS: {
    eye: '<path d="M2.5 12S6 5.5 12 5.5 21.5 12 21.5 12 18 18.5 12 18.5 2.5 12 2.5 12z"/><circle cx="12" cy="12" r="2.6"/>', bell: '<path d="M6 16v-5a6 6 0 0 1 12 0v5l1.5 2h-15z"/>',
    pin: '<path d="M12 20s6-5.6 6-10.5a6 6 0 0 0-12 0C6 14.4 12 20 12 20z"/><circle cx="12" cy="9.5" r="2"/>', brief: '<rect x="4" y="8" width="16" height="11" rx="1.5"/><path d="M9 8V6h6v2"/>',
    pause: '<path d="M9 6v12M15 6v12"/>', play: '<path d="M8 5l11 7-11 7z"/>', trash: '<path d="M5 7h14M10 7V5h4v2M7 7l1 12h8l1-12"/>', plus: '<path d="M12 6v12M6 12h12"/>',
    lock: '<rect x="6" y="11" width="12" height="9" rx="1.5"/><path d="M9 11V8.5a3 3 0 0 1 6 0V11"/>', arrow: '<path d="M5 12h14M13 6l6 6-6 6"/>',
  },
  STAGE: { watching: "", forming: "hold", ready: "go", open: "go", over: "" },

  ic(k) { return `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${ABoard.ICONS[k] || ""}</svg>`; },
  esc(v) { return String(v == null ? "" : v).replace(/([+−])₹/g, "$1\u2060₹").replace(/[&<>"]/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;" }[c])); },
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
  plain(x, dp) {
    if (!x) return "";
    const p = +x.pts;
    return `${p >= 0 ? "+" : "−"}${Math.abs(p).toFixed(dp)}${x.atr != null ? ` · ${x.atr} ATR` : ""}`;
  },
  dist(x, dp) { return x ? `<small>${ABoard.plain(x, dp)}</small>` : ""; },
  order(list, market) { return !market || market === "all" ? list : list.filter((m) => m.market === market); },

  // ---- Watching: what is running now, per market ----
  now(d, market, link = (u) => u) {
    const e = ABoard.esc, out = [];
    for (const m of ABoard.order(d.watching || [], market)) {
      const busy = m.strategies.length || m.alerts.length || m.trades.length;
      if (!busy && market === "all") continue;
      const st = m.strategies.map((s) => {
        const aside = s.verdict && s.verdict.state === "STAND_ASIDE";
        const tone = aside ? "stop" : ABoard.STAGE[s.stage] || "";
        const word = aside ? "stand aside" : s.stage === "open" ? "trade open" : s.stage === "over" ? "done today" : s.stage;
        const money = s.inr == null ? "" : `<span class="pill ${s.inr >= 0 ? "go" : "stop"}">${s.inr >= 0 ? "+" : "−"}₹${Math.abs(Math.round(s.inr)).toLocaleString("en-IN")}</span> `;
        return `<div class="ln st ${e(s.stage)}"><span class="ico">${ABoard.ic("eye")}</span><div><div class="h">${e(s.name)}${s.side ? ` ${s.side === "long" ? "▲" : "▼"}` : ""}</div>` +
          `<div class="m">${e(s.line)}${aside ? ` · ⛔ ${e(s.verdict.reason)}` : ""}${s.url ? ` <a class="link" href="${e(link(s.url))}">📖 Its story</a>` : ""}</div></div><span>${money}${s.stage !== "watching" || aside ? `<span class="pill ${tone}">${e(word)}</span>` : ""}</span></div>`;
      }).join("");
      const al = m.alerts.map((a) => {
        const what = a.kind === "price" ? `${a.direction === "above" ? "▲" : "▼"} ${ABoard.num(a.level, m.dp)}` : `Zone ${ABoard.num(a.zone && a.zone.bottom, m.dp)}–${ABoard.num(a.zone && a.zone.top, m.dp)}`;
        return `<div class="ln al${a.paused ? " paused" : ""}"><span class="ico">${ABoard.ic("bell")}</span><div><div class="h n">${what}</div>` +
          `<div class="m">${a.dist ? `${ABoard.plain(a.dist, m.dp)} from price · ` : ""}${a.repeat ? "every time" : "once"}${a.paused ? " · paused" : ""}${a.note ? " · " + e(a.note) : ""}</div></div>` +
          `<div class="act"><button type="button" data-act="${a.paused ? "resume" : "pause"}" data-m="${e(m.market)}" data-id="${e(a.id)}" aria-label="${a.paused ? "Resume" : "Pause"}">${ABoard.ic(a.paused ? "play" : "pause")}</button>` +
          `<button type="button" data-act="delete" data-m="${e(m.market)}" data-id="${e(a.id)}" aria-label="Delete">${ABoard.ic("trash")}</button></div></div>`;
      }).join("");
      const tr = m.trades.map((t) => `<div class="ln tr"><span class="ico">${ABoard.ic("brief")}</span><div><div class="h">${t.side === "long" ? "▲ Long" : "▼ Short"} ${e(t.qty)} @ ${e(t.entry)}</div>` +
        `<div class="m">SL ${t.stop != null ? e(t.stop) : "none"} · TP ${t.target != null ? e(t.target) : "none"}${t.last != null ? ` · now ${e(t.last)}` : ""}` +
        `${t.open_pnl != null ? ` · open ${e(t.open_pnl)} ${e(t.currency || "")}` : ""}</div></div><span></span></div>`).join("");
      const lv = m.levels_on && m.levels.length ? `<div class="ln lv"><span class="ico">${ABoard.ic("pin")}</span><div><div class="h">${m.levels_n} untouched key levels, the nearest:</div>` +
        m.levels.map((l) => `<div class="m">${e(l.name)} <span class="n">${ABoard.num(l.price, m.dp)}</span> (${ABoard.plain(l.dist, m.dp)})</div>`).join("") + "</div><span></span></div>" : "";
      out.push(`<section><div class="grp"><h2>${e(m.label)}</h2>${m.price != null ? `<span class="n d2">${ABoard.num(m.price, m.dp)}</span>` : ""}` +
        `${m.atr15 ? `<span class="n d3" style="font-size:12px">ATR ${(+m.atr15).toFixed(m.dp)}</span>` : ""}<span class="sp"></span>` +
        (m.rules_only ? "" : `<button type="button" class="link add" data-add="${e(m.market)}">${ABoard.ic("plus")} Price alert</button>`) + "</div>" +
        st + (al || m.rules_only && " " || '<div class="ln"><span class="ico">' + ABoard.ic("bell") + '</span><div class="m">No price alert waiting.</div><span></span></div>') + tr + lv +
        (m.coach_error ? `<div class="empty">Strategies not read: ${e(m.coach_error)}</div>` : "") + "</section>");
    }
    return out.join("") || '<div class="empty">Nothing is watching on these markets.</div>';
  },

  // ---- History ----
  outcome(r) {
    if (!r.trade && !r.outcome) return "";
    const res = r.result || {}, o = r.outcome;
    if (o === "open" && /heads_up|forming|armed/.test(r.event || "")) return "";  // a heads-up that is not (yet) a setup has no outcome
    const tone = o === "won" ? "go" : o === "lost" ? "stop" : o === "open" ? "acc" : "";
    const word = o === "won" || o === "lost" || o === "breakeven"
      ? `${o}${r.money ? ` ${r.money}` : res.r != null ? ` ${res.r >= 0 ? "+" : "−"}${Math.abs(res.r).toFixed(2)}R` : ""}`
      : o === "no trade" ? (res.no_trade || "no trade") : "open";
    const dec = r.decision ? `<span class="pill acc">${r.decision === "took" ? "you took it" : "you left it"}</span>` : "";
    return `<span class="pill ${tone}">${ABoard.esc(word)}</span>${dec}`;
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
    return `<div class="after">↳ ${head} · ran on ${Math.abs(+a.ran).toFixed(dp)} · came back ${Math.abs(+a.back).toFixed(dp)} · ${back}</div>`;
  },
  history(rows, on, market, link = (u) => u) {
    const e = ABoard.esc, shown = rows.filter((r) => on.has(r.category) && (!market || market === "all" || r.market === market));
    if (!shown.length) return '<div class="empty">No alerts in this window with these filters.</div>';
    const today = ABoard.day(Date.now());
    let html = "", last = null;
    for (const r of shown) {
      const d = ABoard.day(r.at_ms);
      if (d !== last) { html += `<div class="day">${e(ABoard.dayName(d, today))}</div>`; last = d; }
      const title = (r.title || "").replace(/^TradeGenome · /, "");
      const first = r.line || (r.text || "").split("\n")[0];
      const notes = (r.notes || []).length ? `<div class="note">📝 ${e(r.notes[r.notes.length - 1])}</div>` : "";
      if (r.steps && r.steps.length) {  // one setup = one row (the card rule): its newest step, then every step to open
        const list = r.steps.map((x) => `<li>${x.url ? `<a href="${e(link(x.url))}">` : ""}<span class="t">${ABoard.hm(x.at_ms)}</span> ${e(x.step)}` +
          `<span class="d3"> · ${e(x.line)}</span>${x.url ? "</a>" : ""}</li>`).join("");
        html += `<div class="hrow card ${e(r.category)}"><span class="t">${ABoard.hm(r.at_ms)}</span>` +
          `<div><div class="h">${e(r.card_head || title)}</div><div class="m">${e(r.step || r.steps[r.steps.length - 1].step)} · ${e(first)}</div>` +
          `<details class="steps"><summary>${r.steps.length} ${r.steps.length === 1 ? "step" : "steps"}</summary><ol>${list}</ol></details>` +
          (r.story_url ? `<a class="story" href="${e(link(r.story_url))}">📖 ${r.kind === "irpaper" && !/[?&]story=/.test(r.story_url) ? "Its story" : "Story on the chart"}</a>` : "") + `${notes}</div>` +
          `<div class="o">${ABoard.outcome(r)}</div></div>`;
        continue;
      }
      const href = r.url ? link(r.url) : null;
      html += `<${href ? `a href="${e(href)}"` : "div"} class="hrow ${e(r.category)}"><span class="t">${ABoard.hm(r.at_ms)}</span>` +
        `<div><div class="h">${e(title)}</div><div class="m">${e(first)}</div>${ABoard.after(r)}${notes}</div>` +
        `<div class="o">${ABoard.outcome(r)}</div></${href ? "a" : "div"}>`;
    }
    return html;
  },
  results(list, market) {
    const e = ABoard.esc, xs = ABoard.order(list || [], market);
    if (!xs.length) return "";
    return '<h3>Live results</h3><p class="d3" style="margin:0 0 12px;font-size:12.5px">Since each strategy went live on that market.</p><div class="score">' + xs.map((r) => {
      const s = r.score;
      const net = s && s.unit === "₹" && !s.trades ? "—" : s && s.net != null && s.unit === "₹" ? `${s.net >= 0 ? "+" : "−"}₹${Math.abs(+s.net).toLocaleString("en-IN")}` : s && s.net != null ? `${+s.net >= 0 ? "+" : "−"}${Math.abs(+s.net)} ${e(s.unit)}` : "—";
      return `<span>${e(r.label)} · ${e(r.name)}</span><span class="n d3 r">${s ? `${s.won}/${s.trades}` : "0/0"}</span><span class="n r ${s && +s.net < 0 ? "stop" : s && +s.net > 0 ? "go" : ""}">${net}</span>`;
    }).join("") + "</div>";
  },

  // ---- Settings, as sentences ----
  ch(attrs, on, label) {
    return `<label class="ch"><input type="checkbox" ${attrs}${on ? " checked" : ""}${on === null ? " data-mixed" : ""}><span class="k"></span>${label}</label>`;
  },
  ni(attrs, v, unit) { return `<span class="ninp"><input inputmode="decimal" ${attrs} value="${ABoard.esc(v == null ? "" : v)}" placeholder="—" aria-label="${unit}"><small>${unit}</small></span>`; },
  atrOf(v, atr) { return v && atr && +atr > 0 ? `≈ ${(+v / +atr).toFixed(2)} ATR` : ""; },
  forms(f, market, device, link = (u) => u) {
    if (!f) return "";
    const e = ABoard.esc, d = f.delivery || {}, W = f.words || {};
    const paused = (f.markets || []).find((m) => m.paused_until);
    const NAME = { telegram: "Telegram", push: "Pop-ups", session_only: "Market hours only", sound: "Sound" };
    const mixed = Object.entries(d).filter(([, v]) => v === null).map(([k]) => NAME[k] || k);
    let h = `<div class="block"><div class="eyebrow">Delivery · every market<span class="line"></span>${paused ? '<span class="pill hold">paused</span>' : ""}</div>
      <p class="sent">Send my alerts by ${ABoard.ch('data-set="telegram" data-scope="all"', d.telegram, "Telegram")} and ${ABoard.ch('data-set="push" data-scope="all"', d.push, "pop-ups")},
      ${ABoard.ch('data-set="session_only" data-scope="all"', d.session_only, "only in market hours")}, with ${ABoard.ch('data-set="sound" data-scope="all"', d.sound, "sound")} on an open chart.
      ${mixed.length ? `<span class="d3" style="font-size:14px">${e(mixed.join(", "))} differs by market: one tap sets it everywhere.</span>` : ""}</p>
      <p class="sent">${paused ? `All alerts are paused until <b>${e(paused.paused_until.slice(11, 16))} UTC</b>. <span class="seg"><button type="button" data-pause="0">Resume</button></span>` :
        `Pause everything for <span class="seg">${(f.snooze_minutes || []).map((n) => `<button type="button" data-pause="${n}">${n >= 60 ? `${n / 60} h` : `${n} min`}</button>`).join("")}</span>`}
      · <button type="button" class="link" data-act="test" data-m="${e((f.markets[0] || {}).market)}" style="font-size:15px">Send a test</button></p></div>`;
    h += `<div class="block"><div class="eyebrow">This device<span class="line"></span></div>${device || ""}</div>`;
    const ms = ABoard.order(f.markets || [], market);
    h += `<div class="block"><div class="eyebrow">Key levels<span class="line"></span></div><p class="sent">Tell me when ` + ms.map((m) =>
      `${ABoard.ch(`data-set="levels" data-scope="${e(m.market)}"`, !!m.levels, e(m.label.toLowerCase()))} comes within <span class="keep">${ABoard.ni(`data-set="level_near" data-scope="${e(m.market)}"`, m.level_near, "pts")} <span class="atr">${ABoard.atrOf(m.level_near, m.atr15)}</span></span>`).join(", ") +
      ` of an untouched level.</p><p class="d3" style="font-size:13px;margin:6px 0 0">A market switched off sends no key-level alerts.</p></div>`;
    h += `<div class="block"><div class="eyebrow">Open trades<span class="line"></span></div>` + ms.map((m) => `<p class="sent">On <b>${e(m.label.toLowerCase())}</b>, tell me ${ABoard.ch(`data-set="trades" data-scope="${e(m.market)}"`, !!m.trades, "near my SL or TP")}
      within <span class="keep">${ABoard.ni(`data-set="near" data-scope="${e(m.market)}"`, m.near, "pts")} <span class="atr">${ABoard.atrOf(m.near, m.atr15)}</span></span>,
      and when a trade is down ${ABoard.ni(`data-set="pnl_loss" data-scope="${e(m.market)}"`, m.pnl_loss, "amount")} or up ${ABoard.ni(`data-set="pnl_gain" data-scope="${e(m.market)}"`, m.pnl_gain, "amount")}.</p>`).join("") +
      '<p class="d3" style="font-size:13px;margin:6px 0 0">Amounts are in the trade\'s own currency; an empty one sends nothing.</p></div>';
    const strat = ms.flatMap((m) => m.strategies.map((st) => {
      const p = st.prefs || {}, t = (k) => ABoard.ch(`data-set="${st.engine}.${k}" data-scope="${e(m.market)}"`, !!p[k], e(W[k] || k));
      const parts = [];
      if ("on" in p) parts.push(t("on"));
      if ("heads_up" in p) parts.push(t("heads_up"));
      if ("near_miss" in p) parts.push(`${t("near_miss")}${"near_min" in p ? ` from a gap of <span class="keep">${ABoard.ni(`data-set="${st.engine}.near_min" data-scope="${e(m.market)}"`, p.near_min, "pts")}</span>` : ""}`);
      else if ("near_min" in p) parts.push(`near misses from a gap of <span class="keep">${ABoard.ni(`data-set="${st.engine}.near_min" data-scope="${e(m.market)}"`, p.near_min, "pts")}</span>`);
      if ("near_gaps" in p) parts.push(t("near_gaps"));
      const rule = Object.entries(st.rule || {}).map(([k, v]) => `${e(k.replace(/_/g, " "))} ${e(v)}`).join(" · ");
      const diff = Object.keys(st.differs || {}).length ? `<div class="amb">differs from version ${e(st.version)}: ${Object.entries(st.differs)
        .map(([k, x]) => `${e(k.replace(/_/g, " "))} ${e(x.now)} (version ${e(x.version)})`).join(" · ")}</div>` : "";
      const url = st.id ? link(`${m.strategies_url}?id=${encodeURIComponent(st.id)}&market=${encodeURIComponent(m.market)}`) : link(m.strategies_url);
      return `<div class="block"><div class="eyebrow">${e(m.label)} · ${e(st.name)}<span class="line"></span></div>` +
        (parts.length ? `<p class="sent">Send ${parts.join(", ")}.</p>` : '<p class="sent">Its alerts are always on.</p>') +
        `<div class="rulebox">${ABoard.ic("lock")}<div><b>Rule ${e(st.version || "")} (read only)</b>: ${rule || "—"}. ${diff}` +
        `A change is a new version, tested first. <a class="link" href="${e(url)}">Strategies ${ABoard.ic("arrow")}</a></div></div></div>`;
    }));
    h += strat.join("");
    return h;
  },

  // the line under the title: are alerts reaching me?
  strip(channels) {
    const xs = channels || [], tg = xs.filter((c) => c.telegram).length, paused = xs.filter((c) => c.paused_until);
    return `${tg === xs.length ? "Telegram on every market" : `Telegram on ${tg} of ${xs.length} markets`}` +
      `${paused.length ? ` · paused: ${paused.map((c) => ABoard.esc(c.label)).join(", ")}` : " · not paused"}`;
  },
};
if (typeof module !== "undefined") module.exports = ABoard;
