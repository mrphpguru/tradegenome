// The one loader (mockup 139, home/static/tgloader.js) on the running Sentinel pages, light and dark, phone, tablet both ways, laptop. Read-only.
//   node bots/tradegenome_sentinel/tests/e2e/loader.cjs --host https://<the app> [--out DIR] [--work]
//        --work   take tgloader.js from this checkout (a change before its deploy)
"use strict";
const { chromium } = require("playwright");
const fs = require("fs");
const path = require("path");
const arg = (k, d) => { const i = process.argv.indexOf(`--${k}`); return i > 0 ? process.argv[i + 1] : d; };
const HOST = arg("host"), OUT = arg("out"), WORK = process.argv.includes("--work"), HOME = path.join(__dirname, "../../home/static");
const fails = [];
const check = (ok, what) => { console.log((ok ? "ok   " : "FAIL ") + what); if (!ok) fails.push(what); };
(async () => {
  const b = await chromium.launch();
  for (const theme of ["light", "dark"]) for (const [w, h] of [[400, 860], [768, 1024], [1024, 768], [1366, 768]]) {
    const at = `${w}x${h} ${theme}:`, ctx = await b.newContext({ viewport: { width: w, height: h }, serviceWorkers: WORK ? "block" : "allow" }), errs = [];
    await ctx.addCookies([{ name: "tg_theme", value: theme, url: HOST }]);
    let slow = null;
    await ctx.route("**/*", async (r) => {
      const u = new URL(r.request().url()), name = u.pathname.split("/").pop();
      if (WORK && name === "tgloader.js") return r.fulfill({ body: fs.readFileSync(path.join(HOME, name)), contentType: "text/javascript" });
      if (WORK && r.request().resourceType() === "document") { // the running pages carry applinks.js inside them, still without the loader's line
        if (slow && slow.test(u.pathname)) await new Promise((k) => setTimeout(k, 1500));
        const live = await r.fetch(), html = await live.text();
        return r.fulfill({ response: live, body: html.includes("tgloader.js") ? html : html.replace("</title>", '</title><script async src="/s/tgloader.js"></script>') });
      }
      if (slow && slow.test(u.pathname)) await new Promise((k) => setTimeout(k, 1500));
      return r.continue().catch(() => {});
    });
    const pg = await ctx.newPage();
    pg.on("pageerror", (e) => errs.push(String(e)));
    const kind = () => pg.evaluate(() => document.querySelector("tg-loader")?.dataset.on || "");
    const shows = (k) => pg.waitForFunction((k) => document.querySelector("tg-loader")?.dataset.on === k, k, { timeout: 1500 }).then(() => true, () => false);
    const quiet = () => pg.waitForFunction(() => !document.querySelector("tg-loader")?.dataset.on, null, { timeout: 30000 }).then(() => true, () => false);
    const shot = async (n) => { if (OUT) await pg.screenshot({ path: `${OUT}/sentinel-${n}-${w}-${theme}.png` }).catch(() => {}); };
    await pg.goto(`${HOST}/s/`, { waitUntil: "load" });
    await pg.waitForFunction(() => window.TGLoader);
    await pg.waitForTimeout(2500);
    check(await quiet(), `${at} Today rests without it`);
    slow = /\/s\/markets$/;
    await pg.evaluate(() => {
      sessionStorage.removeItem("seen");
      setInterval(() => { const on = document.querySelector("tg-loader")?.dataset.on; if (on) sessionStorage.setItem("seen", on); }, 50);
      [...document.querySelectorAll("a[href$='/markets']")].find((a) => a.offsetParent).click();
    });
    await pg.waitForURL(/\/markets$/, { waitUntil: "load" });
    check(await pg.evaluate(() => sessionStorage.getItem("seen")) === "page", `${at} Today to Markets: the whole screen`);
    slow = null;
    await pg.goto(`${HOST}/s/gold/?mode=replay`, { waitUntil: "load" });
    await pg.waitForFunction(() => window.TGLoader && typeof S !== "undefined" && S.day, null, { timeout: 60000 });
    await pg.waitForTimeout(4000);
    check(await quiet(), `${at} the chart rests without it`);
    let polls = "";
    for (let i = 0; i < 20; i++) { await pg.waitForTimeout(150); polls += await kind(); }
    check(polls === "", `${at} the chart's own refreshes show nothing`);
    slow = /\/api\/(live\/)?day$/;
    await pg.evaluate(() => { document.body.click(); fetch(`/api/day?date=${S.day.date}`); });
    check(await shows("act"), `${at} a day on the chart: the same loader`);
    await pg.waitForTimeout(500);
    check(await pg.evaluate(() => { const l = document.querySelector("tg-loader"), r = l.shadowRoot.querySelector(".name").getBoundingClientRect(); return l.clientWidth === innerWidth && l.clientHeight === innerHeight && r.left >= 0 && r.right <= innerWidth && r.bottom <= innerHeight; }), `${at} it covers the screen and is not cut`);
    await shot("chart");
    check(await quiet(), `${at} gone with the day`);
    check(!errs.length, `${at} no page errors ${errs[0] || ""}`);
    await ctx.close();
  }
  await b.close();
  console.log(`\n${fails.length} failed`);
  process.exit(fails.length ? 1 : 0);
})();
