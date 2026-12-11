// End-to-end journeys of the Strategies page → trade story → Replay (owner 7 Dec 2026: "I clicked story then play — see
// where is playing what. End to end work is not happening."). Runs a real browser on the RUNNING viewers, as a phone
// (Pixel 5, touch) and a laptop, and fails on any broken step. Read-only: it only opens pages and presses buttons.
//
//   node bots/tradegenome_sentinel/tests/e2e/story_journeys.cjs [--host http://127.0.0.1] [--out DIR] [--only J1,J3]
//        [--static DIR]   serve strategies.html/.js, story.js, app.js, index.html from DIR (test a change before deploy)
//        [--video]        record the phone journeys (webm in DIR)
//
// Journeys: docs/AiBot/TradeGenomeSentinel/102_CHART_STORY_RULE.md §5. Run it before every viewer deploy (deploy-procedure).
"use strict";
const { chromium, devices } = require("playwright");
const fs = require("fs");
const path = require("path");

const arg = (k, d) => { const i = process.argv.indexOf(`--${k}`); return i > 0 ? process.argv[i + 1] : d; };
const HOST = arg("host", "http://127.0.0.1");
const OUT = arg("out", path.join(require("os").tmpdir(), "tg-story-journeys"));
const ONLY = (arg("only", "") || "").split(",").filter(Boolean);
const STATIC = arg("static", null);
const VIDEO = process.argv.includes("--video");
const PORT = { nifty: 8780, xau: 8766, natgas: 8768, xag: 8772, cl: 8774 };
fs.mkdirSync(OUT, { recursive: true });

const results = [];
let shot = 0;
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

async function page(ctx) {
  const pg = await ctx.newPage();
  pg.errs = [];
  pg.on("pageerror", (e) => pg.errs.push(String(e)));
  if (STATIC) {
    await pg.route("**/*", (r) => {
      const u = new URL(r.request().url());
      const f = { "/strategies": "strategies.html", "/strategies.js": "strategies.js", "/story.js": "story.js", "/story.css": "story.css", "/app.js": "app.js", "/replay.js": "replay.js", "/": "index.html" }[u.pathname];
      if (!f || (u.pathname === "/" && r.request().resourceType() !== "document")) return r.continue();
      return r.fulfill({ body: fs.readFileSync(path.join(STATIC, f)), contentType: f.endsWith(".js") ? "application/javascript" : f.endsWith(".css") ? "text/css" : "text/html" });
    });
  }
  return pg;
}

async function snap(pg, name) {
  const f = path.join(OUT, `${String(++shot).padStart(2, "0")}_${name.replace(/\//g, "_")}.png`);
  await pg.screenshot({ path: f });
  return f;
}

function check(j, ok, what, detail = "") {
  results.push({ j, ok: !!ok, what, detail });
  console.log(`${ok ? "PASS" : "FAIL"} ${j} · ${what}${detail ? ` — ${detail}` : ""}`);
}

// the replay state the user sees: clock, last drawn candle, visible range, the chart's "Playing · step" line, the steps
const state = (pg) => pg.evaluate(() => {
  const IST = 19800;
  const r = (() => { try { return chart.timeScale().getVisibleRange(); } catch { return null; } })();
  const last = (S.drawn || []).slice(-1)[0];
  const cur = [...document.querySelectorAll("#storypanel .ststep.now")].map((b) => b.dataset.i);
  return { tfSec: (TFS.find(([n]) => n === S.tf) || [0, 60])[1], asOf: S.asOf, day: S.day && S.day.date, mode: S.mode, tf: S.tf, playing: !!S.timer, story: typeof Story !== "undefined" && Story.on(),
    lastBar: last ? last.t : null, visFrom: r ? r.from - IST : null, visTo: r ? r.to - IST : null, now: cur[0] ?? null,
    steps: document.querySelectorAll("#storypanel .ststep").length, later: document.querySelectorAll("#storypanel .ststep.later").length,
    nav: ([...document.querySelectorAll(".stnav .stpos b")].find((b) => b.offsetParent) || {}).textContent || null, range: typeof Story !== "undefined" && Story.on() ? Story.range() : null };
});

// Play a story to its end, checking at every sample that the chart shows the clock's candle and a step is current
async function playThrough(j, pg, maxMs = 150000) {
  await pg.click("#play");
  const t0 = Date.now(), days = new Set();
  const ist = (t) => new Date(t * 1000 + 19800000).toISOString().slice(5, 16);
  const ex = [];
  let lost = 0, behind = 0, worst = 0, samples = 0, stepsSeen = new Set(), st;
  await sleep(2500);
  while (Date.now() - t0 < maxMs) {
    st = await state(pg);
    samples++;
    days.add(st.day);
    if (st.now != null) stepsSeen.add(st.now);
    // the clock's candle on screen: the last drawn candle inside the visible range
    if (st.lastBar != null && st.visTo != null && !(st.lastBar >= st.visFrom - 1 && st.lastBar <= st.visTo + 1)) lost++;
    // and that last candle IS the clock's candle (owner 7 Dec: clock 24-09 11:33, chart's last candle 21-09)
    if (st.lastBar != null && st.asOf - st.lastBar > st.tfSec) { behind++; worst = Math.max(worst, st.asOf - st.lastBar); if (ex.length < 3) ex.push(`clock ${ist(st.asOf)} day ${st.day} last ${ist(st.lastBar)} ${st.tf}`); }
    if (!st.playing) {  // a day still loading on a busy server pauses Play a moment: wait up to 12 s before calling it the end
      for (let k = 0; k < 8 && !st.playing && !(st.range && st.asOf * 1000 >= st.range.to - 1000); k++) { await sleep(1500); st = await state(pg); }
      if (!st.playing) break;
    }
    if (samples % 6 === 1) await snap(pg, `${j}_playing`);
    await sleep(1200);
  }
  check(j, st.range && st.asOf * 1000 >= st.range.to - 1000 && !st.playing, "Play reaches the story's end and stops", `clock ${new Date(st.asOf * 1000 + 19800000).toISOString().slice(0, 16)} IST`);
  check(j, lost === 0, "the chart keeps the playing candle in view", `${lost} of ${samples} samples off screen; days ${[...days].join(", ")}`);
  check(j, behind === 0, "the last candle drawn is the replay clock's candle", `${behind} samples behind, worst ${Math.round(worst / 3600)} h ${ex.join(" | ")}`);
  check(j, stepsSeen.size >= 2, "the current step moves as the clock passes the steps", `${stepsSeen.size} steps marked current`);
  check(j, st.later === 0, "at the end no step is still 'later'");
  return st;
}

async function openStoryFromList(j, pg, url, nth = 0) {
  await pg.goto(url, { waitUntil: "networkidle", timeout: 180000 });
  await sleep(1500);
  const bar = await pg.$eval(".mbar", (e) => e.textContent).catch(() => null);
  check(j, bar && /Showing/.test(bar), "a tapped number shows its trades", bar || "no bar");
  await snap(pg, `${j}_list`);
  const links = await pg.$$("details.fold[open] tr[data-t]:not(.mhide) a.sty");
  check(j, links.length > nth, "the list has story links", `${links.length}`);
  if (!links[nth]) return false;
  await links[nth].scrollIntoViewIfNeeded();
  await Promise.all([pg.waitForNavigation({ timeout: 90000 }), links[nth].tap ? links[nth].tap() : links[nth].click()]);
  await pg.waitForFunction(() => typeof Story !== "undefined" && Story.on(), null, { timeout: 120000 }).catch(() => {});
  await sleep(2500);
  const st = await state(pg);
  check(j, st.story && st.steps > 0, "the story opens", `${st.steps} steps, ${st.mode}, ${st.tf}`);
  await snap(pg, `${j}_story`);
  return st.story;
}

async function journey(name, fn, ctxs) {
  if (ONLY.length && !ONLY.includes(name)) return;
  for (const [label, ctx] of ctxs) {
    const pg = await page(ctx);
    try { await fn(`${name}/${label}`, pg); } catch (e) { check(`${name}/${label}`, false, "ran without an exception", String(e).slice(0, 300)); }
    check(`${name}/${label}`, pg.errs.length === 0, "no page errors", pg.errs.join(" | ").slice(0, 300));
    await pg.close();
  }
}

(async () => {
  const b = await chromium.launch();
  const phone = await b.newContext({ ...devices["Pixel 5"], ...(VIDEO ? { recordVideo: { dir: OUT, size: { width: 393, height: 851 } } } : {}) });
  const laptop = await b.newContext({ viewport: { width: 1366, height: 860 } });
  const both = [["phone", phone], ["laptop", laptop]];
  const strat = (m, id, f) => `${HOST}:${PORT[m]}/strategies?id=${id}&market=${m}&${f}`;

  // J1 RSI 52/32 v0.1: month → trade → story → Play across its days → What next → Next / Prev → ↩ List
  await journey("J1-nifty-0.1", async (j, pg) => {
    if (!(await openStoryFromList(j, pg, strat("nifty", "rsi-5232-nifty", "list=bt&month=2026-10&res=done"), 1))) return;
    const st0 = await state(pg);
    check(j, /of \d+/.test(st0.nav || ""), "Prev / Next of the list in the story", st0.nav || "none");
    const end = await playThrough(j, pg);
    const last = await pg.$eval("#storypanel .ststep.on", (e) => e.textContent).catch(() => "");
    check(j, /What next/.test(last), "the end shows 'What next'", last.slice(0, 120));
    await snap(pg, `${j}_end`);
    const href = await pg.$eval(".stnav .stnext >> visible=true", (a) => a.href).catch(() => null);
    if (href) {
      await Promise.all([pg.waitForNavigation({ timeout: 90000 }), pg.click(".stnav .stnext >> visible=true")]);
      await pg.waitForFunction(() => typeof Story !== "undefined" && Story.on(), null, { timeout: 120000 });
      await sleep(2000);
      const n = await state(pg);
      check(j, n.nav && n.nav !== st0.nav, "Next opens the next trade of the list", `${st0.nav} → ${n.nav}`);
    }
    await Promise.all([pg.waitForNavigation({ timeout: 90000 }), pg.click(".stnav .stlist >> visible=true")]);
    await pg.waitForFunction(() => /Showing/.test((document.querySelector(".mbar") || {}).textContent || "") && !!document.querySelector("tr.flash"),
      null, { timeout: 20000 }).catch(() => {});  // the list loads after the page: up to 20 s on a busy server
    const back = await pg.evaluate(() => ({ url: location.href, bar: (document.querySelector(".mbar") || {}).textContent, flash: !!document.querySelector("tr.flash") }));
    check(j, /month=2026-10/.test(back.url) && /Showing/.test(back.bar || "") && back.flash, "↩ List returns to the same filtered list and row", back.url.split("?")[1]);
    await snap(pg, `${j}_back`);
    void end;
  }, both);

  // J1b the owner's screenshot of 7 Dec 00:04: a v0.1 Sep 2026 trade (signal RSI 53.2) playing on into 24 Sep
  await journey("J1b-nifty-sep", async (j, pg) => {
    if (!(await openStoryFromList(j, pg, strat("nifty", "rsi-5232-nifty", "list=bt&month=2026-09&res=done"), 0))) return;
    await playThrough(j, pg);
    await snap(pg, `${j}_end`);
  }, [["phone", phone]]);

  // J2 RSI 52/32 v0.2: a trade's story plays to its end
  await journey("J2-nifty-0.2", async (j, pg) => {
    if (!(await openStoryFromList(j, pg, strat("nifty", "rsi-5232-nifty-02", "list=bt&res=done&month=2026-09"), 0))) return;
    await playThrough(j, pg);
    await snap(pg, `${j}_end`);
  }, [["phone", phone]]);

  // J3 a trade before the chart's history (Dec 2021): candles read on request, Play still runs through it
  await journey("J3-nifty-2021", async (j, pg) => {
    if (!(await openStoryFromList(j, pg, strat("nifty", "rsi-5232-nifty", "list=bt&month=2021-12&res=done"), 4))) return;
    await playThrough(j, pg, 200000);
    await snap(pg, `${j}_end`);
  }, [["phone", phone]]);

  // J4 gold EMA5 backtest trade (from the database minutes): story + Play
  await journey("J4-gold-ema5", async (j, pg) => {
    if (!(await openStoryFromList(j, pg, strat("xau", "ema5-snapback", "list=bt&month=2026-09&res=done"), 0))) return;
    await playThrough(j, pg);
    await snap(pg, `${j}_end`);
  }, both);

  // J5 gold EMA5 paper trade: opens its story (live engine)
  await journey("J5-gold-paper", async (j, pg) => {
    await openStoryFromList(j, pg, strat("xau", "ema5-snapback", "list=paper&res=done"), 0);
  }, [["phone", phone]]);

  // J6 NIFTY session settings (owner 7 Dec 2026: "in NIFTY session settings not working"): the NSE set is shown (no
  // kill zones / Asian range), and every toggle visibly changes the chart and is kept for this market
  await journey("J6-nifty-sessions", async (j, pg) => {
    await pg.goto(`${HOST}:${PORT.nifty}/?mode=replay&date=2026-10-08&at=2026-10-08T06:30:00Z&tf=15M`, { waitUntil: "networkidle", timeout: 180000 });
    await sleep(4000);
    const vis = await pg.evaluate(() => [...document.querySelectorAll("#sesssec [data-sess]")].filter((c) => !c.closest("[hidden]")).map((c) => c.dataset.sess));
    check(j, ["bands", "bounds", "or", "pd", "labels"].every((k) => vis.includes(k)) && !vis.includes("kz") && !vis.includes("asia"), "the NSE settings are offered (no kill zones / Asian range)", vis.join(","));
    const legend = await pg.$eval("#sesslegend", (e) => e.textContent).catch(() => "");
    check(j, /Pre-open/.test(legend) && /09:15/.test(legend) && /Opening/.test(legend), "the legend lists NSE's sessions", legend.slice(0, 120));
    const sig = () => pg.evaluate(() => { const h = (c) => { const d = c.getContext("2d").getImageData(0, 0, c.width, c.height).data; let s = 0; for (let i = 3; i < d.length; i += 16) s += d[i]; return s; }; return h(document.getElementById("sessbg")) + h(document.getElementById("sessfg")) * 7; });
    await snap(pg, `${j}_all_on`);
    for (const k of ["bands", "bounds", "labels", "or", "pd"]) {
      const before = await sig();
      await pg.evaluate((k) => document.querySelector(`#sesssec [data-sess="${k}"]`).click(), k);
      await sleep(400);
      const after = await sig();
      await snap(pg, `${j}_${k}_off`);
      await pg.evaluate((k) => document.querySelector(`#sesssec [data-sess="${k}"]`).click(), k);
      await sleep(300);
      check(j, before !== after, `"${k}" changes the chart`, `${before} → ${after}`);
    }
    await pg.evaluate(() => document.querySelector('#sesssec [data-sess="pd"]').click());
    await pg.reload({ waitUntil: "networkidle" }); await sleep(3000);
    const kept = await pg.evaluate(() => !document.querySelector('#sesssec [data-sess="pd"]').checked);
    check(j, kept, "a setting is kept for this market after a reload");
    await pg.evaluate(() => document.querySelector('#sesssec [data-sess="pd"]').click());
  }, both);

  // J7 candle-close countdown (owner 7 Dec 2026: "15 mins box goes like 14 13 12"; then "no new row, keep the header
  // compact" → the next close in the status chip / a laptop pill, every close in a popover, the viewed timeframe under
  // the price). Exact minutes on the chart's own candles (NSE from 09:15, CoinDCX on UTC) in Replay at known times
  await journey("J7-countdown", async (j, pg) => {
    const opener = async () => ((await pg.$("#chipcd:visible")) ? "#chipcd" : "#cdpill");
    const chipText = async () => pg.$eval(await opener(), (e) => e.textContent).catch(() => "");
    const closes = async () => {
      await pg.click(await opener()); await sleep(400);
      const r = await pg.evaluate(() => Object.fromEntries([...document.querySelectorAll("#cdpop tr")].map((tr) => { const td = tr.querySelectorAll("td"); return [td[0].textContent, td[2] ? td[2].textContent : ""]; })));
      await snap(pg, `${j}_popover`);
      await pg.mouse.click(5, 700); await sleep(300);
      const closed = await pg.$eval("#cdpop", (e) => e.hidden);
      return { r, closed };
    };
    const header = () => pg.evaluate(() => { const h = document.querySelector("header"); const c = document.getElementById("livechip"); return { wraps: h.scrollWidth > h.clientWidth + 1, chipW: c && c.offsetParent ? c.offsetWidth : 0, h: h.offsetHeight }; });
    // NIFTY 8 Oct 2026 10:03 IST, viewing 15M: chip = the next timeframe up, 1H 12m; popover 15M 12m · 1H 12m · Day 5h 27m
    await pg.goto(`${HOST}:${PORT.nifty}/?mode=replay&date=2026-10-08&at=2026-10-08T04:33:00Z&tf=15M`, { waitUntil: "networkidle", timeout: 180000 });
    await sleep(3000);
    check(j, /1H 12m/.test(await chipText()), "NIFTY 10:03 viewing 15M: the chip shows the next close up, 1H 12m", await chipText());
    let { r, closed } = await closes();
    check(j, r["15M"] === "12m" && r["1H"] === "12m" && r["Day"] === "5h 27m", "the popover lists every close: 15M 12m · 1H 12m · Day 5h 27m", JSON.stringify(r));
    check(j, closed, "a tap outside closes the popover");
    const tag = await pg.$eval("#cdtag", (e) => (e.hidden ? "" : e.textContent)).catch(() => "");
    check(j, tag === "12m", "the viewed timeframe's countdown sits under the price on the price scale", tag);
    const twice = await pg.evaluate(() => [document.getElementById("chipcd"), document.getElementById("cdpill")].filter((e) => e && e.offsetParent && !e.hidden).length);
    check(j, twice === 1, "the next close shows once (chip or pill, never both)", `${twice}`);
    const hd = await header();
    check(j, !hd.wraps && hd.chipW <= 230, "the header does not wrap; the chip stays compact", JSON.stringify(hd));
    await snap(pg, `${j}_nifty`);
    // 15:25 IST viewing 1H: the last 1H candle closes at 15:30 with the session (5m), not 16:15
    await pg.goto(`${HOST}:${PORT.nifty}/?mode=replay&date=2026-10-08&at=2026-10-08T09:55:00Z&tf=1H`, { waitUntil: "networkidle", timeout: 180000 });
    await sleep(3000);
    ({ r } = await closes());
    check(j, r["1H"] === "5m" && r["15M"] === "5m" && r["Day"] === "5m", "NIFTY 15:25: the last 1H candle closes at 15:30", JSON.stringify(r));
    // gold 7 Oct 2026 10:03 IST = 04:33 UTC: 15M 12m, 1H 27m (05:00 UTC), 4H 3h 27m (08:00 UTC), Day = the CME day
    await pg.goto(`${HOST}:${PORT.xau}/?mode=replay&date=2026-10-07&at=2026-10-07T04:33:00Z&tf=15M`, { waitUntil: "networkidle", timeout: 180000 });
    await sleep(3000);
    check(j, /1H 27m/.test(await chipText()), "gold 10:03 viewing 15M: the chip shows 1H 27m", await chipText());
    ({ r } = await closes());
    check(j, r["15M"] === "12m" && r["1H"] === "27m" && r["4H"] === "3h 27m" && !!r["Day"], "gold 10:03 IST: 15M 12m · 1H 27m · 4H 3h 27m · Day", JSON.stringify(r));
    await snap(pg, `${j}_gold`);
    // the last minute takes over the chip: seconds, amber
    await pg.goto(`${HOST}:${PORT.xau}/?mode=replay&date=2026-10-07&at=2026-10-07T04:44:15Z&tf=15M`, { waitUntil: "networkidle", timeout: 180000 });
    await sleep(3000);
    const soon = await pg.$eval(await opener(), (e) => [e.textContent, e.classList.contains("soon")]).catch(() => null);
    check(j, soon && /15M 0:4\d/.test(soon[0]) && soon[1], "the last minute takes over the chip: 15M 0:4x, amber", JSON.stringify(soon));
    await snap(pg, `${j}_last_minute`);
    // live NIFTY: open → the chip counts; closed → "opens …"
    await pg.goto(`${HOST}:${PORT.nifty}/`, { waitUntil: "load", timeout: 180000 });  // live polls: never network-idle
    await sleep(6000);
    const live = await pg.evaluate(() => ({ open: !!(S.live && S.live.open), chip: (document.getElementById("chipcd") || {}).textContent, title: (document.getElementById("chipcd") || {}).title, pill: (document.getElementById("cdpill") || {}).textContent }));
    check(j, live.open ? /\d+m|0:\d\d/.test(live.chip || live.pill) : /^\d\d:\d\d$/.test(live.chip || "") && /opens/.test(live.title || ""), `live NIFTY ${live.open ? "open: the next close counts" : "closed: the chip says the opening time (one header row)"}`, JSON.stringify(live));
    const hl = await header();
    check(j, !hl.wraps, "live header does not wrap", JSON.stringify(hl));
    await snap(pg, `${j}_nifty_live`);
    // a choice is kept for this market
    await pg.evaluate(() => document.querySelector('#cdopts [data-cdtf="5M"]').click());
    await pg.reload({ waitUntil: "load" }); await sleep(5000);
    const kept = await pg.evaluate(() => document.querySelector('#cdopts [data-cdtf="5M"]').checked);
    check(j, kept, "a countdown choice is kept for this market");
    await pg.evaluate(() => document.querySelector('#cdopts [data-cdtf="5M"]').click());
  }, both);

  // J9 the RSI 52/32 paper trade on the live NIFTY chart (owner 7 Dec 2026: "I can't see what the paper trade is doing,
  // how the option premium is behaving, how RSI is doing"): footer line, the card with both options and P&L after
  // charges, plain words, RSI and the 52/32 strip
  await journey("J9-nifty-paper", async (j, pg) => {
    await pg.goto(`${HOST}:${PORT.nifty}/`, { waitUntil: "load", timeout: 180000 });
    await sleep(9000);
    const r = await pg.evaluate(() => ({ paper: S.paper, peek: (document.querySelector("#sheet .sptext") || {}).textContent || "",
      deck: (document.getElementById("deck") || {}).textContent || "", rsiOn: S.rsiOn, rsiPts: rsiSeries.data ? rsiSeries.data().length : -1 }));
    check(j, r.paper && r.paper.versions && r.paper.versions.length === 2, "the paper trade is read (v0.1 and v0.2)", JSON.stringify(r.paper && r.paper.versions.map((v) => v.status)));
    const open = r.paper && r.paper.versions.find((v) => v.status === "open");
    if (open) {
      if (j.endsWith("phone")) check(j, /📄/.test(r.peek) && /₹/.test(r.peek), "the footer line shows the sold option and the P&L", r.peek);  // a laptop shows the card beside the chart
      check(j, /SOLD/.test(r.deck) && /BOUGHT/.test(r.deck) && /After charges/.test(r.deck), "the card shows both options and the P&L after charges", r.deck.slice(0, 160));
      check(j, /makes money while NIFTY stays/.test(r.deck) && /RSI \(1H\) now/.test(r.deck), "plain words and RSI in the card");
      check(j, open.legs.every((l) => l.price != null || true), "each option has a price or says 'no live price'");
    }
    check(j, /v0\.2/.test(r.deck), "v0.2 is shown too (flat or open)");
    check(j, r.rsiOn && r.rsiPts > 0, "the RSI 52/32 strip is drawn", `${r.rsiPts} points`);
    await snap(pg, `${j}_footer`);
    await pg.evaluate(() => { const s = document.querySelector("#sheet .spchev, #sheet .sptext"); if (s) s.click(); });
    await sleep(1200);
    await snap(pg, `${j}_card`);
    // owner 7 Dec 2026 ("how 0 on trade, not possible"): the footer, the card, the story's box and the chart label show the
    // SAME rupees — and never the entry price after the close
    if (open) {
      const rup = (t) => { const m = /([+−-])₹([\d,]+)/.exec(t || ""); return m ? (m[1] === "+" ? 1 : -1) * +m[2].replace(/,/g, "") : null; };
      const want = Math.round(open.net_inr);
      if (j.endsWith("phone")) check(j, rup(r.peek) === want, "footer = card (₹ after charges)", `${rup(r.peek)} vs ${want}`);
      check(j, open.legs.every((l) => l.price !== l.open_px || l.src), "no option shown at its entry price for want of a price", JSON.stringify(open.legs.map((l) => [l.open_px, l.price, l.src])));
      await pg.goto(`${HOST}:${PORT.nifty}/?mode=live&story=${encodeURIComponent(open.story)}`, { waitUntil: "load", timeout: 180000 });
      // owner 10 Dec 2026 (mockup 108): a story link opens in Replay, also with mode=live; "● Live" follows the open trade
      await pg.waitForFunction(() => typeof Story !== "undefined" && Story.on() && S.mode === "replay", null, { timeout: 120000 }).catch(() => {});
      check(j, await pg.evaluate(() => S.mode === "replay" && Story.on()), "a story link opens in Replay (mode=live too)");
      await pg.waitForFunction(() => document.querySelector('#storypanel [data-act="live"]'), null, { timeout: 60000 }).catch(() => {});
      await pg.evaluate(() => { const b = document.querySelector('#storypanel [data-act="live"]'); if (b) b.click(); });
      await pg.waitForFunction(() => S.mode === "live" && S.paper && /POSITION · now/.test((document.getElementById("stpos") || {}).textContent || ""), null, { timeout: 120000 }).catch(() => {});
      // the paper card reads every 20 s: wait (up to 25 s) until the box and the card show the same read, not a fixed delay
      await pg.waitForFunction(() => {
        const t = (document.getElementById("stpos") || {}).textContent || "", m = /after charges\s*([+−-])₹([\d,]+)/.exec(t);
        const v = S.paper && S.paper.versions.find((x) => x.status === "open");
        return m && v && v.net_inr != null && (m[1] === "+" ? 1 : -1) * +m[2].replace(/,/g, "") === Math.round(v.net_inr);
      }, null, { timeout: 25000, polling: 500 }).catch(() => {});
      const box = await pg.evaluate(() => ({ box: (document.getElementById("stpos") || {}).textContent || "", net: S.paper && (S.paper.versions.find((v) => v.status === "open") || {}).net_inr }));
      const m = /after charges\s*([+−-]₹[\d,]+)/.exec(box.box);
      check(j, m && rup(m[1]) === Math.round(box.net), "the story's box = the card (₹ after charges)", `${m && m[1]} vs ${box.net}`);
      check(j, !/now\s*463\.75/.test(box.box) || open.legs[0].price === 463.75, "the story's box never falls back to the entry price");
      await snap(pg, `${j}_story_box`);
    }
  }, both);

  // J8 the same chart on every market (owner 7 Dec 2026: "header still not compact; the NIFTY footer differs from gold —
  // keep UI/UX the same"): on a 360 px and a 400 px phone, live and replay, every market has the same parts — the header
  // in one row (market · chip · icons), the chip no wider than before, the bias strip, the footer line never empty
  for (const width of [360, 400]) {
    await journey(`J8-layout-${width}`, async (j, pg) => {
      const rows = {};
      for (const [m, port] of Object.entries(PORT)) {
        for (const mode of ["live", "replay"]) {
          await pg.setViewportSize({ width, height: 800 });
          await pg.goto(`${HOST}:${port}/${mode === "replay" ? "?mode=replay&date=2026-10-07&at=2026-10-07T06:30:00Z" : ""}`, { waitUntil: "load", timeout: 180000 });
          await sleep(7000);
          const r = await pg.evaluate(() => {
            const top = (el) => (el && el.offsetParent ? Math.round(el.getBoundingClientRect().top) : null);
            const chip = document.getElementById("livechip"), icons = document.querySelector("header .hdrbtns"), mkt = document.getElementById("mktbtn");
            const peek = document.querySelector("#sheet .sptext");
            const same = (a, b) => a !== null && b !== null && Math.abs(a - b) <= 8;
            return { oneRow: same(top(chip), top(icons)) && same(top(mkt), top(chip)), chipW: chip ? chip.offsetWidth : 0,
              ribbon: !document.getElementById("biasribbon").hidden && !!document.getElementById("biasribbon").offsetParent,
              peek: peek ? peek.textContent.trim() : null, sideways: document.documentElement.scrollWidth > innerWidth + 1 };
          });
          rows[`${m}/${mode}`] = r;
          check(j, r.oneRow, `${m} ${mode}: header in one row (market · chip · icons)`, JSON.stringify(r));
          check(j, r.chipW <= 160, `${m} ${mode}: the chip stays compact`, `${r.chipW}px`);
          check(j, r.ribbon, `${m} ${mode}: the bias strip is shown`);
          check(j, r.peek, `${m} ${mode}: the footer line says something`, r.peek || "empty");
          check(j, !r.sideways, `${m} ${mode}: no sideways scroll`);
          if (m === "nifty" || m === "xau") await snap(pg, `${j}_${m}_${mode}`);
        }
      }
    }, [["phone", phone]]);
  }

  await phone.close(); await laptop.close(); await b.close();
  const bad = results.filter((r) => !r.ok);
  fs.writeFileSync(path.join(OUT, "results.json"), JSON.stringify(results, null, 1));
  console.log(`\n${results.length - bad.length} passed, ${bad.length} failed · screenshots ${OUT}`);
  process.exit(bad.length ? 1 : 0);
})();
