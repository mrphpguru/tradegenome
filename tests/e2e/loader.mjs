// The one loader (mockup 139, tgloader.js) on MySQL, pressed as the owner presses: a slow page, a quick page, a filter, a refresh by itself, the back button.
//   TG_E2E_JOURNEY=loader TG_E2E_DB=tg_test … tests/e2e/save_and_backtest.sh     (TG_E2E_SHOTS=<dir> keeps pictures)
import { chromium } from "playwright-core";
import { existsSync } from "node:fs";

const base = process.env.TG_E2E_BASE, shots = process.env.TG_E2E_SHOTS, fails = [];
const check = (ok, what) => { console.log((ok ? "ok   " : "FAIL ") + what); if (!ok) fails.push(what); };
const chrome = [process.env.DESIGN_CHROME, "/opt/pw-browsers/chromium", "/usr/bin/google-chrome", "/usr/bin/chromium"].find((p) => p && existsSync(p));
const browser = await chromium.launch({ executablePath: chrome, args: ["--no-sandbox"] });
const sizes = [[400, 860], [860, 400], [768, 1024], [1024, 768], [1366, 768]];
for (const theme of ["light", "dark"]) for (const [w, h] of sizes) {
  const at = `${w}x${h} ${theme}:`, ctx = await browser.newContext({ viewport: { width: w, height: h } });
  await ctx.addCookies([{ name: "tg_theme", value: theme, url: base }]);
  await ctx.route(/fonts\.|bunny/, (r) => r.abort());
  const page = await ctx.newPage(), errs = [];
  page.setDefaultTimeout(15000);
  page.on("pageerror", (e) => errs.push(e.message));
  let lag = 0; // every answer of the site waits this long
  await ctx.route(new RegExp(`^${base}/(admin|login|livewire)`), async (r) => { if (lag) await new Promise((k) => setTimeout(k, lag)); await r.continue().catch(() => {}); });
  const kind = () => page.evaluate(() => document.querySelector("tg-loader")?.dataset.on || "").catch(() => "");
  const gone = () => page.waitForFunction(() => !document.querySelector("tg-loader")?.dataset.on).then(() => true, () => false);
  const shot = async (n) => { if (shots) await page.screenshot({ path: `${shots}/loader-${n}-${w}-${theme}.png` }).catch(() => {}); };
  const inside = () => page.evaluate(() => { const l = document.querySelector("tg-loader"), b = l.shadowRoot.querySelector(".name").getBoundingClientRect(), all = l.getBoundingClientRect(); return all.width === innerWidth && all.height === innerHeight && b.width > 0 && b.left >= 0 && b.right <= innerWidth && b.bottom <= innerHeight && document.documentElement.scrollWidth <= innerWidth; });

  await page.goto(`${base}/login`);
  await page.fill("input[type=email]", "e2e@x.test");
  await page.fill("input[type=password]", "password");
  lag = 1500;
  await page.click("button[type=submit]");
  await page.waitForFunction(() => document.querySelector("tg-loader")?.dataset.on, null, { timeout: 1400 }).catch(() => {});
  check(["act", "page"].includes(await kind()), `${at} signing in shows it`);
  await page.waitForURL(/admin/, { waitUntil: "load" });
  lag = 0;
  await page.goto(`${base}/admin/system/lab-requests`);
  await page.waitForTimeout(700);
  check(await kind() === "", `${at} a page that is there shows nothing`);

  lag = 1500;
  await page.locator('[aria-label="Strategies"], main').first().waitFor();
  await page.evaluate(() => { const a = [...document.querySelectorAll("a[href*='/admin/']")].find((x) => x.hasAttribute("wire:navigate")); a.id = "go-nav"; });
  await page.evaluate(() => document.getElementById("go-nav").click());
  await page.waitForTimeout(700);
  check(await kind() === "page" && await inside(), `${at} a menu link: the whole screen, nothing cut`);
  await shot("page");
  await page.waitForFunction(() => !document.getElementById("go-nav"));
  check(await gone(), `${at} gone when the page is there`);

  lag = 0;
  await page.goto(`${base}/admin/system/lab-requests`);
  await page.waitForTimeout(500);
  lag = 1500;
  await page.evaluate(() => { // the page itself notes what it showed: the browser answers no questions while it leaves
    setInterval(() => { const on = document.querySelector("tg-loader")?.dataset.on; if (on) sessionStorage.setItem("seen", on); }, 50);
    location.href = "/admin/account";
  });
  await page.waitForURL(/account/, { waitUntil: "load" });
  check(await page.evaluate(() => sessionStorage.getItem("seen")) === "page", `${at} an ordinary link: the whole screen`);
  lag = 0;
  await page.goBack();
  await page.waitForTimeout(500);
  check(await kind() === "", `${at} the back button leaves no loader behind`);

  lag = 1200;
  await page.evaluate(() => { const c = document.querySelector("[wire\\:click]:not([disabled])"); c.id = "act"; c.click(); });
  await page.waitForTimeout(700);
  check(await kind() === "act" && await inside(), `${at} a button inside the page: the same whole screen, nothing cut`);
  await shot("button");
  check(await gone(), `${at} gone with the answer`);

  await page.locator("h1").first().click(); // a tap on nothing, just as the page refreshes itself
  await page.evaluate(() => Livewire.all()[0].$wire.$refresh());
  await page.waitForTimeout(700);
  check(await kind() === "", `${at} a refresh by itself shows nothing`);
  await page.waitForTimeout(900);
  lag = 0;
  await page.evaluate(() => { const c = document.querySelector("[wire\\:click]:not([disabled])"); c.click(); });
  let seen = "";
  for (let i = 0; i < 8; i++) { await page.waitForTimeout(80); seen += await kind(); }
  check(seen === "", `${at} a quick answer shows nothing`);
  lag = 1200;
  await page.locator('input[type=search], input[placeholder="Search"]').locator("visible=true").first().fill("x");
  await page.waitForTimeout(1000);
  check(await kind() === "", `${at} typing in a field shows nothing`);
  await page.waitForTimeout(900);
  check(!errs.length, `${at} no page errors ${errs[0] || ""}`);
  await ctx.close();
}
await browser.close();
if (fails.length) { console.error(`\n${fails.length} failed`); process.exit(1); }
console.log("\n0 failed");
