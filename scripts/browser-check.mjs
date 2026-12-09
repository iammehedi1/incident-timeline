// Browser check for both surfaces at desktop and mobile sizes, plus a keyboard pass.
// Usage: node scripts/browser-check.mjs app   http://127.0.0.1:10700
//        node scripts/browser-check.mjs pages http://127.0.0.1:10703/
import { chromium } from 'playwright';
import { mkdirSync, readFileSync } from 'node:fs';

const [mode = 'app', base = 'http://127.0.0.1:10700'] = process.argv.slice(2);
const shots = process.env.SHOTS_DIR ?? '.tmp/shots';
mkdirSync(shots, { recursive: true });
const sizes = { desktop: { width: 1440, height: 900 }, mobile: { width: 390, height: 844 } };
const failures = [];
const check = (ok, msg) => { console.log(`${ok ? 'ok  ' : 'FAIL'} ${msg}`); if (!ok) failures.push(msg); };

const browser = await chromium.launch();
const pages = mode === 'app' ? { index: base + '/', incident: base + '/incidents/1' } : { walkthrough: base };

for (const [sizeName, viewport] of Object.entries(sizes)) {
  const ctx = await browser.newContext({ viewport, acceptDownloads: true, timezoneId: 'Europe/London' });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(e.message));
  page.on('console', (m) => m.type() === 'error' && errors.push(m.text()));

  for (const [name, url] of Object.entries(pages)) {
    await page.goto(url, { waitUntil: 'networkidle' });
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    check(overflow <= 0, `${sizeName} ${name}: no horizontal scroll (overflow ${overflow}px)`);
    const small = await page.evaluate(() => [...document.querySelectorAll('button, .btn, input[type=text], select, textarea, .choice, .check, .tab')]
      .filter((el) => el.offsetParent && el.getBoundingClientRect().height < 44).map((el) => el.outerHTML.slice(0, 60)));
    check(small.length === 0, `${sizeName} ${name}: touch targets >= 44px ${small.join(' | ')}`);
    await page.screenshot({ path: `${shots}/${mode}-${name}-${sizeName}.png`, fullPage: true });
  }

  // Keyboard: first Tab lands on the skip link; every focus stop shows an outline.
  await page.keyboard.press('Tab');
  check(await page.evaluate(() => document.activeElement?.classList.contains('skip')), `${sizeName}: first Tab focuses skip link`);
  let unstyled = 0;
  for (let i = 0; i < 25; i++) {
    await page.keyboard.press('Tab');
    const outline = await page.evaluate(() => {
      const el = document.activeElement; const s = el && getComputedStyle(el);
      const target = el?.closest('.choice, .check') ?? el;
      return s && (s.outlineStyle !== 'none' || getComputedStyle(target).outlineStyle !== 'none' || el.matches('input[type=radio], input[type=checkbox]'));
    });
    if (!outline) unstyled++;
  }
  check(unstyled === 0, `${sizeName}: visible focus on 25 tab stops (${unstyled} without outline)`);

  if (sizeName === 'desktop') {
    if (mode === 'app') {
      await page.goto(pages.incident);
      await page.fill('#occurred_at', '2026-11-12T08:03:00');
      await page.fill('#source', 'Browser check');
      await page.fill('#body', 'Added by the browser check <i>literal</i>');
      await page.click('text=Add evidence >> nth=-1');
      await page.waitForURL(/#timeline/);
      check(await page.locator('.entry', { hasText: 'Added by the browser check' }).count() === 1, 'app: evidence form adds an entry');
      check((await page.locator('.flash').textContent()).includes('Evidence added'), 'app: success message shown');
      await page.click('text=Add evidence >> nth=-1');
      check(await page.locator('#body-error').count() === 1, 'app: empty form shows field errors');
    } else {
      await page.waitForSelector('.entry');
      check((await page.locator('.entry').count()) === 10, 'pages: seeded timeline renders 10 entries');
      await page.fill('#body', '');
      await page.click('#evidence-form button[type=submit]');
      check(await page.locator('#body[aria-invalid=true]').count() === 1, 'pages: empty body is rejected with an error');
      await page.fill('#occurred_at', '2026-11-12T08:02:00');
      await page.fill('#body', 'Walkthrough entry at the same second');
      await page.click('#evidence-form button[type=submit]');
      const texts = await page.locator('.entry .body').allTextContents();
      check(texts.indexOf('Walkthrough entry at the same second') === 2, 'pages: same-second entry sorts after older ids');
      await page.check('input[name=filter][value=customer]');
      check((await page.locator('.entry').count()) === 3, 'pages: customer filter shows 3 entries');
    }

    const grab = async (selector) => {
      const [dl] = await Promise.all([page.waitForEvent('download'), page.click(selector)]);
      return readFileSync(await dl.path(), 'utf8');
    };
    const customerSel = mode === 'app' ? 'text=Download customer update' : '#dl-customer';
    const pmSel = mode === 'app' ? 'text=Download postmortem' : '#dl-postmortem';
    const customer = await grab(customerSel);
    check(customer.startsWith('# Customer update:') && !customer.includes('nginx'), 'download: customer update excludes internal evidence');
    await page.locator('.check-list input').first().check();
    const preview = await page.locator('#preview').textContent();
    check(preview.includes('nginx error log') === false && preview.includes('upstream timed out'), 'preview: ticked internal entry appears in customer update');
    const withInternal = await grab(customerSel);
    check(withInternal.includes('upstream timed out'), 'download: explicitly selected internal entry is included');
    const pm = await grab(pmSel);
    check(pm.includes('\\[internal\\]') && pm.includes('## Hypotheses'), 'download: postmortem includes internal evidence and hypotheses');

    // Tabs with arrow keys.
    await page.focus('#tab-customer');
    await page.keyboard.press('ArrowRight');
    check((await page.locator('#tab-postmortem').getAttribute('aria-selected')) === 'true', 'keyboard: arrow key switches preview tab');

    if (mode === 'pages') {
      for (const f of ['customer-update.md', 'postmortem.md', 'incident.json']) {
        const res = await page.request.get(new URL(f, base).href);
        check(res.ok(), `pages: example download ${f} returns ${res.status()}`);
      }
    }
  }
  check(errors.length === 0, `${sizeName}: no console errors ${errors.join(' | ')}`);
  await ctx.close();
}
await browser.close();
console.log(failures.length ? `\n${failures.length} failure(s)` : '\nall browser checks passed');
process.exit(failures.length ? 1 : 0);
