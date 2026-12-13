const { chromium } = require('playwright');
const fs = require('fs');
const OUT = '/home/claude/whastappsender/docs/screenshots/';
const CDN = '/tmp/cdn/node_modules/';
(async () => {
  const browser = await chromium.launch();
  const mk = async (email, locale = 'en') => {
    const ctx = await browser.newContext({ viewport: { width: 1600, height: 900 }, deviceScaleFactor: 1.5, locale: 'en-US' });
    await ctx.route(/cdn\.jsdelivr\.net\/npm\/bootstrap-icons@1\.10\.3\/(.*?)(\?.*)?$/, r => {
      const f = CDN + 'bootstrap-icons/' + r.request().url().match(/bootstrap-icons@1\.10\.3\/(.*?)(\?.*)?$/)[1];
      fs.existsSync(f) ? r.fulfill({ path: f, contentType: f.endsWith('.css') ? 'text/css' : 'font/woff2', headers: { 'access-control-allow-origin': '*' } }) : r.abort();
    });
    await ctx.route(/cdn\.jsdelivr\.net\/npm\/chart\.js.*/, r => r.fulfill({ path: CDN + 'chart.js/dist/chart.umd.js', contentType: 'application/javascript' }));
    await ctx.route(/fonts\.(googleapis|gstatic)\.com.*/, r => r.fulfill({ body: '', contentType: 'text/css' }));
    await ctx.addInitScript(() => document.addEventListener('DOMContentLoaded', () => { const st = document.createElement('style'); st.textContent = '.navbar,.sticky-top,.fixed-top{position:static !important}'; document.head.appendChild(st); }));
    const page = await ctx.newPage();
    await page.goto('http://127.0.0.1:8099/login');
    await page.fill('input[name=username]', email).catch(async () => page.fill('input[name=email]', email));
    await page.fill('input[name=password]', 'demo1234');
    await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
    if (locale) { await page.goto('http://127.0.0.1:8099/language/' + locale); }
    return page;
  };
  const el = async (page, sel, name) => { const e = page.locator(sel).first(); await e.scrollIntoViewIfNeeded(); await e.screenshot({ path: OUT + name }); console.log('ok', name); };

  let p = await mk('demo@sama.demo');
  await p.goto('http://127.0.0.1:8099/weekly-review'); await p.waitForTimeout(600);
  await p.screenshot({ path: OUT + 'weekly-review.png', fullPage: true }); console.log('ok weekly');
  await p.goto('http://127.0.0.1:8099/'); await p.waitForTimeout(800);
  await p.locator('summary', { hasText: 'Customize dashboard' }).click();
  await p.screenshot({ path: OUT + 'dashboard-customize.png', clip: { x: 0, y: 0, width: 1600, height: 900 } }); console.log('ok customize');
  await p.goto('http://127.0.0.1:8099/reports?days=30&compare=previous'); await p.waitForTimeout(500);
  for (const k of ['messages', 'products', 'bottlenecks', 'source_roi', 'topics', 'stage_forecast', 'repurchase', 'quality', 'sellers']) {
    const card = p.locator(`.rep-card[data-key="${k}"]`);
    await card.scrollIntoViewIfNeeded(); await card.locator('.rep-toggle').click(); await p.waitForTimeout(1100);
    await card.screenshot({ path: OUT + `report-${k.replace('_', '-')}.png` }); console.log('ok', k);
  }
  await browser.close();
})().catch(e => { console.error(e); process.exit(1); });
