// Mockup 135: Today when many strategies run in many instruments. Sentinel's own shell, tokens and rows; only the
// middle of the page is new. MOCK.real = the answer of /api/today, MOCK.many = made-up strategies (build.py).
const C = TG.shell({ active: "today", title: "Today", sub: "", right: '<span class="tg-live"><i></i>live</span>' });
const e = TG.esc, ic = TG.ic;
document.body.insertAdjacentHTML("afterbegin", `<div class="mock"><span>Drawing 135. Show it with</span><span class="seg" id="which">
  <button data-w="real" type="button">your strategies now</button><button data-w="many" type="button">40 strategies (made up)</button></span></div>`);
const OPEN_MAX = 5, NEXT_MAX = 3, FEED_MAX = 6, OWN_MAX = 6;
const CHEV = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>';
const st = { w: "many", x: "all", open: {}, all: {} };
const inr = (v) => `${Math.round(v) < 0 ? "−" : Math.round(v) > 0 ? "+" : ""}₹${Math.abs(Math.round(v)).toLocaleString("en-IN")}`;
const tone = (v) => (v == null || !Math.round(v) ? "" : v > 0 ? "go" : "stop");
const sum = (l) => (l.some((t) => t.inr != null) ? l.reduce((a, t) => a + (t.inr || 0), 0) : null);
const num = (v, dp) => (v == null ? "—" : (+v).toLocaleString("en-IN", { minimumFractionDigits: dp, maximumFractionDigits: dp }));
const n = (k, one, many) => `${k} ${k === 1 ? one : many}`;
const spark = (vals, up) => {
  if (!vals || vals.length < 2) return "";
  const lo = Math.min(...vals), span = Math.max(...vals) - lo || 1;
  const d = vals.map((v, i) => `${i ? "L" : "M"}${(i * 120 / (vals.length - 1)).toFixed(1)} ${(3 + 22 * (1 - (v - lo) / span)).toFixed(1)}`).join(" ");
  return `<svg class="spark" viewBox="0 0 120 28" preserveAspectRatio="none" aria-hidden="true"><path d="${d}" fill="none" stroke="var(--${up ? "go" : "stop"})" stroke-width="1.4"/></svg>`;
};
const heads = (l, words) => { const k = l.filter((t) => t.inr != null).length; return k && k < l.length ? `${words}, ${k} in rupees` : words; };
const row = (t, where) => `<a class="now" href="#story">${t.look ? `<span class="pill hold">${e(t.look)}</span><span></span>` : ""}<b>${e(t.name)}</b>` +
  `<b class="m ${tone(t.inr)}">${t.inr == null ? e(t.side || "") : inr(t.inr)}</b><span>${e([where && t.label, t.say].filter(Boolean).join(" · "))}</span></a>`;

function render() {
  const d = MOCK[st.w], inX = (m) => st.x === "all" || m.x === st.x;
  document.querySelectorAll("#which button").forEach((b) => b.classList.toggle("on", b.dataset.w === st.w));
  TG.sub(d.time);
  const v = d.verdict;
  const head = `<div class="eyebrow">The coach · Monday 28 December<span class="line"></span></div><h1 class="voice">${e(v.lead)} <em class="${v.tone}">${e(v.emph)}</em></h1><p class="voice-sub">${e(v.sub)}</p>`;
  const spine = `<div class="spine">${d.spine.map((b) => `<div class="beat ${b.tone}"><div class="node"><i></i></div><div class="q">${e(b.q)}</div><div class="a ${b.tone}">${e(b.a)}</div><div class="w">${e(b.w)}</div></div>`).join("")}</div>`;
  const X = [["all", "All"], ["NSE", "NSE"], ["MCX", "MCX"], ["Crypto", "Crypto"]];
  const count = (x) => d.markets.filter((m) => x === "all" || m.x === x).reduce((a, m) => a + m.trades.length, 0);
  const filter = `<div class="filter seg">${X.map(([k, l]) => `<button type="button" data-x="${k}" class="${st.x === k ? "on" : ""}">${l} ${count(k)}</button>`).join("")}</div>`;
  const ms = d.markets.filter(inX), all = ms.flatMap((m) => m.trades.map((t) => ({ ...t, label: m.label })));
  // 1. what is open, the ones to look at first on top
  const live = all.filter((t) => t.state === "open" || t.look).sort((a, b) => (b.look ? 1 : 0) - (a.look ? 1 : 0));
  const many = (key, list, max, draw, word) => (st.all[key] ? list : list.slice(0, max)).map(draw).join("") +
    (list.length > max ? `<button type="button" class="more" data-all="${key}">${st.all[key] ? "Show fewer" : `${list.length - max} more ${word}`}</button>` : "");
  const nOpen = all.filter((t) => t.state === "open").length, tot = sum(all.filter((t) => t.state === "open"));
  const now = `<div class="sec"><div class="eyebrow">Open now<span class="line"></span><span class="plain">${heads(all.filter((t) => t.state === "open"), n(nOpen, "trade", "trades"))}</span>${tot == null ? "" : `<span class="m ${tone(tot)}">${inr(tot)}</span>`}</div>` +
    (live.length ? many("now", live, OPEN_MAX, (t) => row(t, true), "open") : '<div class="empty">Nothing is open here.</div>') + "</div>";
  // 2. what can start next
  const nx = all.filter((t) => t.next).sort((a, b) => a.order - b.order);
  const next = nx.length ? `<div class="sec"><div class="eyebrow">Can start next<span class="line"></span></div>${many("next", nx, NEXT_MAX, (t) => `<div class="nxt"><span class="t">${e(t.next)}</span><span>${e(t.name)} · ${e(t.label)}</span></div>`, "")}</div>` : "";
  // 3. one row for each market, its strategies behind one tap
  const market = (m) => {
    const o = m.trades.filter((t) => t.state === "open"), f = m.trades.filter((t) => t.state === "over"), w = m.trades.filter((t) => t.state === "waiting"), c = m.trades.filter((t) => t.state === "cant");
    const words = [o.length && `${o.length} open`, f.length && `${f.length} finished today`, w.length && `${w.length} waiting`, c.length && `${c.length} cannot run`].filter(Boolean).join(" · ");
    const up = (m.change || 0) >= 0, day = sum([...o, ...f]), on = !!st.open[m.label], order = [...c, ...o, ...f, ...w];
    return `<div class="mkt"><a class="mk" href="#chart"><div class="nm">${e(m.label)}</div><div class="genome">${m.genome.map((g) => `<span class="${g}"></span>`).join("")}</div>` +
      `<div class="sp-c">${spark(m.spark, up)}</div><div class="px"><div class="n">${num(m.price, m.dp)}</div><div class="c ${up ? "go" : "stop"}">${m.change == null ? "" : `${up ? "+" : "−"}${Math.abs(m.change).toFixed(2)}%`}</div></div></a>` +
      (m.trades.length ? `<button type="button" class="cnt" data-m="${e(m.label)}" aria-expanded="${on}">${CHEV}<span>${words}</span>${day == null ? "" : `<span class="m ${tone(day)}">${inr(day)}</span>`}</button>` : '<div class="cnt none">no strategy here</div>') +
      (on ? `<div class="own">${order.slice(0, OWN_MAX).map((t) => row(t)).join("")}<button type="button" class="link" data-go="Strategies page, only ${e(m.label)}">${order.length > OWN_MAX ? `All ${order.length} on` : "See them on"} the Strategies page ${ic("arrow")}</button></div>` : "") + "</div>";
  };
  const busy = ms.filter((m) => m.trades.some((t) => t.state !== "waiting")), quiet = ms.filter((m) => !busy.includes(m)), few = ms.length <= 6;
  const shown = few || st.all.mk ? [...busy, ...quiet] : busy;
  const markets = `<div class="sec"><div class="eyebrow">Markets<span class="line"></span><span class="plain">what needs you first</span></div>${shown.map(market).join("")}` +
    (!few && quiet.length ? `<button type="button" class="more" data-all="mk">${st.all.mk ? "Show fewer" : `${n(quiet.length, "quiet market", "quiet markets")}: ${quiet.map((m) => m.label).join(", ")}`}</button>` : "") + "</div>";
  // 4. one line for each trade, its steps behind one tap
  const feed = d.feed.filter((f) => st.x === "all" || f.x === st.x), fin = all.filter((t) => t.state === "over"), fs = sum(fin);
  const ev = (f) => `<div class="ev ${f.tone}"><div class="t">${e(f.t)}</div><div class="h">${e(f.title)}${f.money ? ` <b class="${f.tone}">${e(f.money)}</b>` : ""}</div><div class="m">${e(f.text)}</div>` +
    (f.steps.length ? `<details><summary>${n(f.steps.length, "step", "steps")}</summary>${f.steps.map((s) => `<div class="stp"><span>${e(s[0])}</span>${e(s[1])}</div>`).join("")}</details>` : "") + "</div>";
  const side = `<div class="side"><div class="eyebrow">What happened<span class="line"></span>${fs == null ? "" : `<span class="plain">${heads(fin, `${fin.length} finished`)}</span><span class="m ${tone(fs)}">${inr(fs)}</span>`}</div>` +
    `<div class="feed">${feed.length ? many("feed", feed, FEED_MAX, ev, "today") : '<div class="empty">Nothing yet today.</div>'}</div><button type="button" class="link" data-go="All alerts">All alerts ${ic("arrow")}</button></div>`;
  C.innerHTML = head + spine + filter + `<div class="cols"><div>${now}${next}${markets}</div>${side}</div>`;
}
document.addEventListener("click", (ev) => {
  const b = ev.target.closest("[data-w],[data-x],[data-all],[data-m],[data-go],a"); if (!b) return;
  if (b.tagName === "A") { ev.preventDefault(); const h = b.getAttribute("href"); TG.toast(h === "#story" ? "Opens the Story of this trade" : h === "#chart" ? "Opens the chart, as today" : "Only Today is drawn here"); return; }
  const a = b.dataset;
  if (a.w) { st.w = a.w; st.x = "all"; st.open = {}; st.all = {}; } else if (a.x) st.x = a.x; else if (a.all) st.all[a.all] = !st.all[a.all]; else if (a.m) st.open[a.m] = !st.open[a.m]; else if (a.go) return TG.toast(`Opens: ${a.go}`); else return;
  render();
});
render();
