// Mockup 136: the Markets page with NSE, MCX and Crypto, and the Strategies page of one market. Sentinel's own shell and
// tokens; MOCK.real = the T40's answers of 28 Dec, MOCK.many = NIFTY with 20 running strategies (made up, build.py).
const C = TG.shell({ active: "markets", title: "Markets", sub: "", right: "" });
const e = TG.esc, ic = TG.ic;
document.body.insertAdjacentHTML("afterbegin", `<div class="mock"><span>Drawing 136. Show it with</span><span class="seg" id="which">
  <button data-w="real" type="button">your strategies now</button><button data-w="many" type="button">20 on NIFTY (made up)</button></span></div>`);
const X = [["NSE", "Closed, opens tomorrow 9:15 AM"], ["MCX", "Open until 11:55 PM"], ["Crypto", "Open"]];
const OPEN_MAX = 8, WAIT_MAX = 5, TEST_MAX = 5;
const st = { w: "real", x: "all", page: "markets", key: "nifty", all: {}, menu: false };
const inr = (v) => `${Math.round(v) < 0 ? "−" : Math.round(v) > 0 ? "+" : ""}₹${Math.abs(Math.round(v)).toLocaleString("en-IN")}`;
const tone = (v) => (v == null || !Math.round(v) ? "" : v > 0 ? "go" : "stop");
const num = (v, dp) => (+v).toLocaleString("en-IN", { minimumFractionDigits: dp, maximumFractionDigits: dp });
const n = (k, one, many) => `${k} ${k === 1 ? one : many || one + "s"}`;
const sum = (l, f) => { const v = l.map(f).filter((x) => x != null); return v.length ? v.reduce((a, b) => a + b, 0) : null; };
const money = (v, cls = "") => (v == null ? "" : `<b class="m ${tone(v)} ${cls}">${inr(v)}</b>`);
const spark = (vals, up) => {
  const lo = Math.min(...vals), span = Math.max(...vals) - lo || 1;
  const d = vals.map((v, i) => `${i ? "L" : "M"}${(i * 120 / (vals.length - 1)).toFixed(1)} ${(3 + 22 * (1 - (v - lo) / span)).toFixed(1)}`).join(" ");
  return `<svg class="spark" viewBox="0 0 120 28" preserveAspectRatio="none" aria-hidden="true"><path d="${d}" fill="none" stroke="var(--${up ? "go" : "stop"})" stroke-width="1.4" vector-effect="non-scaling-stroke"/></svg>`;
};
const full = (m) => (m.x === "NSE" ? m.name : `${m.x} ${m.name}`);
const opened = (m) => m.running.filter((t) => t.state === "open");
const more = (key, k, word) => `<button type="button" class="more" data-all="${key}">${st.all[key] ? "Show fewer" : `${k} more ${word}`}</button>`;

function markets(ms) {
  const row = (m) => {
    const up = m.change >= 0, o = opened(m), k = m.running.length;
    const words = k ? `${n(k, "strategy", "strategies")}${o.length ? `, ${o.length} open` : ", none open"}` : m.tested.length ? `${m.tested.length} tested, none running` : "No strategy here yet";
    return `<div class="mrow"><div class="who"><b>${e(m.name)}</b><span>${e(m.sub || "Index")}</span></div>${spark(m.spark, up)}<div class="px"><b>${num(m.price, m.dp)}</b><span class="${up ? "go" : "stop"}">${up ? "+" : "−"}${Math.abs(m.change).toFixed(2)}%</span></div>` +
      `<div class="say"><span>${words}</span>${money(sum(o, (t) => t.inr))}</div>` +
      `<div class="acts">${k || m.tested.length ? `<a class="btn on" href="#s" data-go="${m.key}">Strategies</a>` : '<a class="btn" href="#t" data-t="Opens the builder for this market">Build one</a>'}` +
      (m.chart ? '<a class="btn" href="#t" data-t="Opens the live chart, as today">Chart</a><a class="btn" href="#t" data-t="Opens Replay, as today">Replay</a>' : "") +
      `<a class="btn" href="#t" data-t="Opens Alerts, only this market">Alerts</a></div></div>`;
  };
  const nOpen = ms.reduce((a, m) => a + opened(m).length, 0), tot = sum(ms.flatMap(opened), (t) => t.inr);
  const tabs = `<div class="seg filter">${[["all", "All"], ...X.map(([x]) => [x, x])].map(([k, l]) => `<button type="button" data-x="${k}" class="${st.x === k ? "on" : ""}">${l} ${ms.filter((m) => k === "all" || m.x === k).length}</button>`).join("")}</div>`;
  const list = X.filter(([x]) => st.x === "all" || st.x === x).map(([x, say]) => `<section class="part"><div class="eyebrow">${x}<span class="line"></span><span class="plain">${say}</span></div>${ms.filter((m) => m.x === x).map(row).join("")}` +
    (x === "MCX" ? '<p class="foot">MCX has prices and strategies now. Its live chart comes when the T40 has 32 GB of memory.</p>' : "") + "</section>").join("");
  const links = [["All strategies", "every market side by side"], ["Positions and trades", "your CoinDCX account and journal"], ["Your decisions", "trades you took or left"], ["Strategy library", "ideas, versions, reviews"], ["Experiments and docs", "research, newest first"]];
  return `<h1 class="voice">${n(nOpen, "trade is", "trades are")} open <em class="${tone(tot)}">${inr(tot)}</em></h1><p class="voice-sub">MCX and crypto are open. NSE opens tomorrow at 9:15 AM.</p>${tabs}${list}` +
    `<section class="part"><div class="eyebrow">More<span class="line"></span></div>${links.map(([a, b], i) => `<a class="lnk" href="#t" ${i ? `data-t="Opens: ${a}"` : 'data-go="all"'}><b>${a}</b><span>${b}</span>${ic("chev")}</a>`).join("")}</section>`;
}

const row = (t) => {
  const over = t.state === "over", v = t.state === "open" ? t.inr : over ? t.day : null, cap = t.state === "open" ? "open now" : over ? "today" : "waiting";
  const paper = t.n ? `Paper since ${t.since}: ${n(t.n, "trade")}, ${t.won} won, <b class="${tone(t.net)}">${inr(t.net)}</b>` : `On paper since ${t.since}: no trade yet`;
  const test = `Its test: ${t.test[0] ? `${Math.round(t.test[0])}% won, ` : ""}${inr(t.test[1])} a trade`;
  return `<div class="srow"><a class="top" href="#t" data-t="Opens the page of ${e(t.name)}: rules, test, every trade"><b>${e(t.name)}</b><span class="val">${money(v)}<i>${cap}</i></span><span class="now">${e(t.say)}</span>` +
    `<span class="rec">${paper}</span><span class="rec">${test}</span></a><div class="bot"><span class="pill ${t.judge[0]}">${e(t.judge[1])}</span>${v == null ? "" : `<a class="link" href="#t" data-t="Opens the Story of this trade">Story ${ic("arrow")}</a>`}</div></div>`;
};
const figures = (l) => {
  const o = l.filter((t) => t.state === "open"), d = l.reduce((a, t) => a + t.dayn, 0), k = l.reduce((a, t) => a + t.n, 0), w = l.reduce((a, t) => a + t.won, 0);
  const f = (h, v, s) => `<div><span>${h}</span><b class="${tone(v)}">${v == null ? "₹0" : inr(v)}</b><i>${s}</i></div>`;
  return `<div class="figs">${f("Open now", sum(o, (t) => t.inr), n(o.length, "trade"))}${f("Finished today", sum(l, (t) => t.day), n(d, "trade"))}${f("Paper so far", sum(l, (t) => (t.n ? t.net : null)), k ? `${n(k, "trade")}, ${w} won` : "no trade yet")}</div>`;
};
const picker = (ms, label) => `<div class="pick"><button type="button" class="ttl" data-menu="1" aria-expanded="${st.menu}"><h1 class="voice">${e(label)}</h1>${ic("chev")}</button>` +
  (st.menu ? `<div class="menu">${`<button type="button" data-go="all" class="${st.key === "all" ? "on" : ""}"><b>All markets</b><span>${n(ms.reduce((a, m) => a + m.running.length, 0), "running", "running")}</span></button>`}${X.map(([x]) => `<div class="mh">${x}</div>${ms.filter((m) => m.x === x).map((m) => `<button type="button" data-go="${m.key}" class="${st.key === m.key ? "on" : ""}"><b>${e(m.name)}</b><span>${m.running.length ? `${m.running.length} running` : "none yet"}</span></button>`).join("")}`).join("")}</div>` : "") + "</div>";
const back = `<a class="link back" href="#t" data-page="markets">${ic("chev")} Markets</a>`;

function one(ms) {
  const m = ms.find((x) => x.key === st.key), l = m.running, rank = { open: 0, over: 1, waiting: 2 };
  const act = l.filter((t) => t.state !== "waiting").sort((a, b) => rank[a.state] - rank[b.state]), wait = l.filter((t) => t.state === "waiting");
  const cut = (key, list, max, draw, word) => (st.all[key] ? list : list.slice(0, max)).map(draw).join("") + (list.length > max ? more(key, list.length - max, word) : "");
  const run = l.length ? `<section class="part"><div class="eyebrow">Running now<span class="line"></span><span class="plain">${n(l.length, "strategy", "strategies")} on paper</span></div>${cut("act", act, OPEN_MAX, row, "")}${cut("wait", wait, WAIT_MAX, row, "waiting")}</section>`
    : `<section class="part"><div class="empty">No strategy runs on ${e(full(m))} yet.</div></section>`;
  const tr = ([name, k, net, fall]) => `<a class="trow" href="#t" data-t="Opens this version in the builder"><b>${e(name)}</b>${k ? money(net) : ""}<span>${k ? `${n(k, "trade")} in its test${fall ? `, worst fall ₹${fall.toLocaleString("en-IN")}` : ""}` : "Not on paper, its test is on its page"}</span></a>`;
  const tested = m.tested.length ? `<section class="part"><button type="button" class="eyebrow fold" data-all="tested" aria-expanded="${!!st.all.tested}">${ic("chev")}Tested, not running<span class="line"></span><span class="plain">${m.tested.length}</span></button>${st.all.tested ? m.tested.slice(0, st.all.t2 ? 99 : TEST_MAX).map(tr).join("") + (m.tested.length > TEST_MAX ? more("t2", m.tested.length - TEST_MAX, "tested") : "") : ""}</section>` : "";
  const go = `<section class="part"><div class="eyebrow">${e(full(m))}<span class="line"></span></div>${(m.chart ? [["Live chart", "coach, analysis, story"]] : []).concat([["Build a new strategy", "in the builder"], ["Alerts", `everything on ${full(m)}`]]).map(([a, b]) => `<a class="lnk" href="#t" data-t="Opens: ${a}"><b>${a}</b><span>${b}</span>${ic("chev")}</a>`).join("")}</section>`;
  const up = m.change >= 0;
  return back + picker(ms, `${full(m)} strategies`) + `<p class="quote"><span>${num(m.price, m.dp)}</span> <span class="${up ? "go" : "stop"}">${up ? "+" : "−"}${Math.abs(m.change).toFixed(2)}%</span> ${X.find(([x]) => x === m.x)[1]}</p>` + figures(l) + `<div class="cols"><div>${run}</div><div>${tested}${go}</div></div>`;
}
function every(ms) {
  const r = (m) => { const o = opened(m), k = m.running.reduce((a, t) => a + t.n, 0); return `<a class="trow" href="#s" data-go="${m.key}"><b>${e(m.name)}</b>${money(sum(o, (t) => t.inr))}<span>${m.running.length ? `${m.running.length} running${o.length ? `, ${o.length} open` : ""}${k ? ` · paper so far ${n(k, "trade")}, ${inr(sum(m.running, (t) => t.net))}` : ""}` : "No strategy here yet"}</span></a>`; };
  return back + picker(ms, "All strategies") + figures(ms.flatMap((m) => m.running)) + X.map(([x]) => `<section class="part"><div class="eyebrow">${x}<span class="line"></span></div>${ms.filter((m) => m.x === x).map(r).join("")}</section>`).join("");
}
function render(top) {
  document.querySelectorAll("#which button").forEach((b) => b.classList.toggle("on", b.dataset.w === st.w));
  const ms = MOCK[st.w];
  TG.sub("5:42 PM IST");
  C.innerHTML = `<div class="mp">${st.page === "markets" ? markets(ms) : st.key === "all" ? every(ms) : one(ms)}</div>`;
  if (top) { scrollTo(0, 0); document.querySelectorAll(".tg-scroll,.tg-main").forEach((x) => (x.scrollTop = 0)); }
}
document.addEventListener("click", (ev) => {
  const b = ev.target.closest("[data-w],[data-x],[data-all],[data-go],[data-page],[data-menu],[data-t],a");
  if (!b) { if (st.menu) { st.menu = false; render(); } return; }
  if (b.tagName === "A") ev.preventDefault();
  const a = b.dataset, keep = a.menu || a.all || a.x;
  if (a.t) return TG.toast(a.t);
  if (a.w) st.w = a.w; else if (a.x) st.x = a.x; else if (a.all) st.all[a.all] = !st.all[a.all]; else if (a.menu) st.menu = !st.menu;
  else if (a.go) { st.page = "one"; st.key = a.go; st.menu = false; st.all = {}; } else if (a.page) { st.page = a.page; st.menu = false; } else if (b.tagName === "A") return TG.toast("Only Markets and Strategies are drawn here"); else return;
  render(!keep);
});
render();
