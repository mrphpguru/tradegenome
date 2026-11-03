// Stage A forward tracker: records every Stage A setup the LIVE viewer page shows (the page's rule: stagea-0.2 since
// 2026-10-21, stagea-0.1 before; each record carries its chain version), as it first appears.
//
//   node bots/tradegenome_sentinel/research/stagea_forward.mjs [viewer url] [poll seconds] [output folder]
//   (defaults http://127.0.0.1:8766, 60 and storage/bot-sentinel/stagea_forward — gold; another market passes its
//   profile's folder, e.g. storage/bot-sentinel/instruments/natgas/stagea_forward; trackers on one STAGEA_CDP_PORT share a browser)
//
// It opens the viewer's own page in Live mode in a headless Chrome and, every poll, reads the page's Stage A chain
// (chain.js via app.js chainFor) for the entry timeframes 1M / 3M / 5M / 15M — the exact code and data the trader sees, with
// the default bias-0.1 and lqtaken-0.1 settings (its own browser profile; the trader's saved settings are not used).
// Nothing is recomputed here. Read-only towards the viewer: no orders, no database, no viewer state is changed.
// Writes only:
//   storage/bot-sentinel/stagea_forward/<UTC date of the rejection close>.jsonl   one line per new passing setup
//   storage/bot-sentinel/stagea_forward/status.json                             the latest poll (overwritten)
// Each setup is written once (tf | zone key | close); `first_seen_utc` is the wall-clock time this tracker first saw it,
// so the delay from the close is on record. A restart of the tracker or the viewer resumes from the existing files.
import { spawn } from "node:child_process";
import { appendFileSync, existsSync, mkdirSync, readFileSync, readdirSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";

const BASE = process.argv[2] || "http://127.0.0.1:8766";
const POLL = Math.max(15, +(process.argv[3] || 60)) * 1000;
const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), "../../..");
const OUT = resolve(ROOT, process.argv[4] || "storage/bot-sentinel/stagea_forward");
const CHROME = process.env.CHROME || ["C:/Program Files/Google/Chrome/Application/chrome.exe",  // first found: home and office differ
  "C:/Program Files (x86)/Google/Chrome/Application/chrome.exe", `${process.env.LOCALAPPDATA}/Google/Chrome/Application/chrome.exe`,
  "C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe"].find(existsSync) || "C:/Program Files/Google/Chrome/Application/chrome.exe";
const PORT = +(process.env.STAGEA_CDP_PORT || 9341);
const PROFILE = join(tmpdir(), `sentinel_stagea_forward_chrome_${PORT}`).replaceAll("\\", "/");  // one browser profile per port
const ENTRY_TFS = ["1M", "3M", "5M", "15M"];  // 15M since 2026-10-24 (D-3a: natural gas is traded on 15M entries; 15M setup alerts)
const VERSION = "stagea-forward-0.1";
mkdirSync(OUT, { recursive: true });

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const log = (...a) => console.log(new Date().toISOString(), ...a);

const seen = new Set();
for (const f of readdirSync(OUT).filter((x) => x.endsWith(".jsonl"))) {
  for (const line of readFileSync(join(OUT, f), "utf8").split("\n")) if (line.trim()) {
    try { seen.add(JSON.parse(line).id); } catch { log(`skipped a damaged line in ${f}`); }
  }
}
log(`${VERSION}: ${seen.size} setups already recorded in ${OUT}`);

let chrome = null, ws = null, id = 0;
const pending = new Map();
function send(method, params = {}) {
  const i = ++id;
  ws.send(JSON.stringify({ id: i, method, params }));
  return new Promise((res, rej) => { pending.set(i, { res, rej }); setTimeout(() => { if (pending.delete(i)) rej(new Error(`${method} timed out`)); }, 60000); });
}
async function ev(expr) {
  const r = await send("Runtime.evaluate", { expression: `(async () => { ${expr} })()`, awaitPromise: true, returnByValue: true });
  if (r.exceptionDetails) throw new Error(JSON.stringify(r.exceptionDetails).slice(0, 300));
  return r.result.value;
}

// Trackers on the same STAGEA_CDP_PORT share one headless Chrome, one tab each (the viewers' origins differ, so their
// saved settings stay apart). Whichever tracker finds no browser on the port starts it; the others attach. A tracker
// kills only a browser it started; otherwise it closes just its own tab and reconnects.
let tab = null;
const cdp = async (path, method = "GET") => (await fetch(`http://127.0.0.1:${PORT}${path}`, { method })).json();

async function open() {
  if (tab) { try { await fetch(`http://127.0.0.1:${PORT}/json/close/${tab}`); } catch { /* browser gone */ } tab = null; }
  let up = false;
  try { up = !!(await cdp("/json/version")).Browser; } catch { /* no browser on the port */ }
  if (!up) {
    if (chrome) { try { chrome.kill(); } catch { /* gone */ } }
    chrome = spawn(CHROME, ["--headless=new", "--disable-gpu", `--remote-debugging-port=${PORT}`, `--user-data-dir=${PROFILE}`,
      "--window-size=1600,1200", "about:blank"], { stdio: "ignore" });
    log(`started shared Chrome on port ${PORT}`);
  }
  let target;
  for (let k = 0; k < 120 && !target; k++) {
    try { target = await cdp("/json/new?about:blank", "PUT"); } catch { await sleep(500); }
  }
  if (!target || !target.webSocketDebuggerUrl) throw new Error(`no Chrome DevTools endpoint on port ${PORT}`);
  tab = target.id;
  ws = new WebSocket(target.webSocketDebuggerUrl);
  await new Promise((r, j) => { ws.onopen = r; ws.onerror = j; });
  ws.onmessage = (m) => { const d = JSON.parse(m.data); if (d.id && pending.has(d.id)) { pending.get(d.id).res(d.result || {}); pending.delete(d.id); } };
  ws.onclose = () => { ws = null; };
  await send("Page.navigate", { url: `${BASE}/?mode=live&ticks=0` });  // ticks=0: the live price is display only, the tracker has no use for it
  // the tracker always uses the default settings: clear this profile's saved ones, then reload
  for (let k = 0; k < 240; k++) { try { if (await ev(`return typeof S !== "undefined" && !!S.meta;`)) break; } catch { /* loading */ } await sleep(1000); }
  await ev(`try { ["sentinel.biasConfig", "sentinel.liqConfig"].forEach((x) => localStorage.removeItem(x)); } catch {} return true;`);
  await send("Page.navigate", { url: `${BASE}/?mode=live&ticks=0` });
  for (let k = 0; k < 600; k++) {
    try { if (await ev(`return S.mode === "live" && !!S.day && !!S.day.entryzones && !!S.liqResult && typeof Chain !== "undefined";`)) return; } catch { /* loading */ }
    await sleep(1000);
  }
  throw new Error("the live page did not become ready (Stage A panels or entry zones missing)");
}

const READ = `const out = { clock: ezClock(), mode: S.mode, feed: S.feedState || null, bias: S.bias, liq: S.liq,
  versions: { chain: typeof CHAIN_RULE !== "undefined" ? Chain.VERSIONS[CHAIN_RULE] : Chain.VERSION, bias: Bias.VERSION, liquidity: Liq.VERSION, zones: EZ.VERSION }, tfs: {}, setups: [] };
  const p = ezPayload();
  out.payload = p ? { status: p.status, source: p.source || null, as_of_ms: p.as_of_ms || null } : null;
  if (p && p.status === "ready") for (const tf of ${JSON.stringify(ENTRY_TFS)}) {
    const items = EZ.items(p, tf, ezClock(), EZ.KINDS).filter((it) => it.type === "rejected");
    const fun = {};
    for (const it of items) {
      const c = chainFor(it.z, it.entry, tf);
      if (!c) continue;
      fun[c.failed || "PASS"] = (fun[c.failed || "PASS"] || 0) + 1;
      // both rules are recorded so forward data can compare them: the page's (stagea-0.2) and stagea-0.1
      const c1 = typeof CHAIN_RULE === "undefined" ? c
        : Chain.evaluate(it.z, it.entry, p.zones[tf] || [], biasAt(it.entry[0] / 1000), S.liq, S.chainCands, "first");
      if (!c.pass && !c1.pass) continue;
      const [at, known, side, entry, stop, risk, n] = it.entry;
      out.setups.push({ tf, at_ms: at, known_ms: known, side, entry, stop, risk, n, chain: c.version, quality: it.entry[7] || null,
        passes: { [c.version]: c.pass, [c1.version]: c1.pass }, steps_first: c1.steps,
        zone: { key: it.z.key, kind: it.z.kind, side: it.z.side, top: it.z.top, bottom: it.z.bottom, move: it.move || null },
        steps: c.steps });
    }
    out.tfs[tf] = { rejections: items.length, first_failed: fun };
  }
  return out;`;

async function poll() {
  const r = await ev(READ);
  const now = new Date().toISOString();
  let added = 0;
  for (const s of r.setups) {
    const sid = `${s.tf}|${s.zone.key}|${s.at_ms}`;
    if (seen.has(sid)) continue;
    seen.add(sid);
    const rec = { id: sid, version: VERSION, first_seen_utc: now, close_utc: new Date(s.at_ms).toISOString(),
      known_utc: new Date(s.known_ms).toISOString(), page_clock_utc: new Date(r.clock * 1000).toISOString(), feed: r.feed,
      tf: s.tf, side: s.side, entry: s.entry, stop: s.stop, risk: s.risk, n: s.n, zone: s.zone, quality: s.quality || null,
      passes: s.passes || null, steps: s.steps, steps_first: s.steps_first || null, settings: { bias: r.bias, liquidity: r.liq }, versions: r.versions, source: r.payload && r.payload.source };
    appendFileSync(join(OUT, `${rec.close_utc.slice(0, 10)}.jsonl`), JSON.stringify(rec) + "\n");
    added++;
    log(`NEW ${JSON.stringify(s.passes || {})} ${s.tf} ${s.zone.kind.toUpperCase()} ${s.side} close ${rec.close_utc} entry ${s.entry} stop ${s.stop} risk ${s.risk}`);
  }
  writeFileSync(join(OUT, "status.json"), JSON.stringify({ version: VERSION, polled_utc: now, viewer: BASE,
    page_clock_utc: new Date(r.clock * 1000).toISOString(), mode: r.mode, feed: r.feed, payload: r.payload,
    settings: { bias: r.bias, liquidity: r.liq }, versions: r.versions, tfs: r.tfs, visible_passes: r.setups.length,
    recorded_total: seen.size, added_this_poll: added }, null, 1));
  return added;
}

let failures = 0;
for (;;) {
  try {
    if (!ws) { await open(); log("live page ready"); failures = 0; }
    await poll();
    failures = 0;
  } catch (e) {
    failures++;
    log(`poll failed (${failures}): ${String(e).slice(0, 200)}`);
    try { writeFileSync(join(OUT, "status.json"), JSON.stringify({ version: VERSION, polled_utc: new Date().toISOString(),
      viewer: BASE, error: String(e).slice(0, 300), consecutive_failures: failures, recorded_total: seen.size }, null, 1)); } catch { /* disk */ }
    if (failures >= 3) { try { ws && ws.close(); } catch { /* closing */ } ws = null; }
    await sleep(Math.min(300000, 15000 * failures));
    continue;
  }
  await sleep(POLL);
}
