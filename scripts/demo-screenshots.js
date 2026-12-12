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

  // owner, English
  let p = await mk('demo@sama.demo');
  await p.goto('http://127.0.0.1:8099/'); await p.waitForTimeout(800);
  await p.screenshot({ path: OUT + 'dashboard.png', fullPage: true }); console.log('ok dashboard');
  await el(p, '#insights', 'dashboard-briefing.png');
  const rows = p.locator('.mc > .row');
  const n = await rows.count(); console.log('rows', n);
  await rows.nth(1).screenshot({ path: OUT + 'dashboard-kpis.png' });
  await rows.nth(2).screenshot({ path: OUT + 'dashboard-month.png' });
  await rows.nth(3).screenshot({ path: OUT + 'dashboard-agenda.png' });

  // reports page: open the ten new cards
  await p.goto('http://127.0.0.1:8099/reports'); await p.waitForTimeout(500);
  const keys = ['campaigns', 'health', 'window', 'base', 'cold', 'lost', 'cycle', 'sellers', 'ai', 'revenue'];
  for (const k of keys) {
    const card = p.locator(`.rep-card[data-key="${k}"]`);
    await card.scrollIntoViewIfNeeded();
    await card.locator('.rep-toggle').click();
    await p.waitForTimeout(1100);
    await card.screenshot({ path: OUT + `report-${k}.png` }); console.log('ok report', k);
  }
  await p.close();

  // attendant: reduced dashboard
  p = await mk('fernanda@sama.demo');
  await p.goto('http://127.0.0.1:8099/'); await p.waitForTimeout(800);
  await p.screenshot({ path: OUT + 'dashboard-attendant.png', clip: { x: 0, y: 0, width: 1600, height: 900 } }); console.log('ok attendant');
  await p.close();

  // owner, Portuguese
  p = await mk('demo@sama.demo', 'pt_BR');
  await p.goto('http://127.0.0.1:8099/'); await p.waitForTimeout(800);
  await el(p, '#insights', 'dashboard-briefing-pt.png');
  await browser.close();
})().catch(e => { console.error(e); process.exit(1); });
