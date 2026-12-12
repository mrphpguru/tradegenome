// Rule pictures for the public lab (doc 111 §8.7): the lab's own trade page in shot mode, saved as WebP.
// stdin {w, h, jobs: [{url, path} | {html, path (.jpg | .webp), w, h, q?}]} → stdout [{path, ok, error?}]. Called by publiclab/gallery.py, low priority.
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
  const flat = await b.newContext({ deviceScaleFactor: 1 });  // covers / weekly images: exact pixel sizes
  for (const j of jobs) {
    const p = await (j.html ? flat : ctx).newPage();
    try {
      if (j.html) {  // a cover or weekly image from gallery.py's own template
        await p.setViewportSize({ width: j.w, height: j.h });
        await p.setContent(j.html, { waitUntil: 'load' });
        await p.evaluate(() => document.fonts.ready);
        if (j.path.endsWith('.jpg')) {
          fs.mkdirSync(path.dirname(j.path), { recursive: true });
          await p.screenshot({ type: 'jpeg', quality: 82, path: j.path + '.tmp.jpg' });
          fs.renameSync(j.path + '.tmp.jpg', j.path);
          out.push({ path: j.path, ok: true });
          await p.close();
          continue;
        }
      } else {
        await p.goto(j.url, { waitUntil: 'networkidle', timeout: 60000 });
        await p.waitForSelector('body[data-shot-ready="1"]', { timeout: 60000 });
        await p.waitForTimeout(300);
      }
      const png = await p.screenshot({ type: 'png' });
      // Chromium encodes WebP from a canvas; Playwright screenshots are PNG / JPEG only
      const dataUrl = await enc.evaluate(async ([b64, q]) => {
        const img = new Image();
        img.src = 'data:image/png;base64,' + b64;
        await img.decode();
        const c = document.getElementById('c');
        c.width = img.naturalWidth; c.height = img.naturalHeight;
        c.getContext('2d').drawImage(img, 0, 0);
        return c.toDataURL('image/webp', q);
      }, [png.toString('base64'), j.q || 0.8]);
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
