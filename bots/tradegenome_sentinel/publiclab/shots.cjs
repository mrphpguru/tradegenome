// Rule pictures for the public lab (doc 111 §8.7): the lab's own trade page in shot mode, saved as WebP.
// stdin {w, h, jobs: [{url, path}]} → stdout [{path, ok, error?}]. Called by publiclab/gallery.py, low priority.
const fs = require('fs');
const path = require('path');
const { chromium } = require('playwright');

(async () => {
  const { w, h, jobs } = JSON.parse(fs.readFileSync(0, 'utf8'));
  const out = [];
  const b = await chromium.launch();
  const ctx = await b.newContext({ viewport: { width: w, height: h }, deviceScaleFactor: 2 });
  const enc = await ctx.newPage();
  await enc.setContent('<canvas id="c"></canvas>');
  for (const j of jobs) {
    const p = await ctx.newPage();
    try {
      await p.goto(j.url, { waitUntil: 'networkidle', timeout: 60000 });
      await p.waitForSelector('body[data-shot-ready="1"]', { timeout: 60000 });
      await p.waitForTimeout(300);
      const png = await p.screenshot({ type: 'png' });
      // Chromium encodes WebP from a canvas; Playwright screenshots are PNG / JPEG only
      const dataUrl = await enc.evaluate(async (b64) => {
        const img = new Image();
        img.src = 'data:image/png;base64,' + b64;
        await img.decode();
        const c = document.getElementById('c');
        c.width = img.naturalWidth; c.height = img.naturalHeight;
        c.getContext('2d').drawImage(img, 0, 0);
        return c.toDataURL('image/webp', 0.8);
      }, png.toString('base64'));
      fs.mkdirSync(path.dirname(j.path), { recursive: true });
      const tmp = j.path + '.tmp';
      fs.writeFileSync(tmp, Buffer.from(dataUrl.split(',')[1], 'base64'));
      fs.renameSync(tmp, j.path);
      out.push({ path: j.path, ok: true });
    } catch (e) {
      out.push({ path: j.path, ok: false, error: String(e).slice(0, 200) });
    }
    await p.close();
  }
  await b.close();
  process.stdout.write(JSON.stringify(out));
})();
