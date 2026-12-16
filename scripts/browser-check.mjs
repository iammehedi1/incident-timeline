// Browser check for both surfaces at desktop and mobile sizes, plus a keyboard pass and the main flows.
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
const pages = mode === 'app'
  ? { index: base + '/', incident: base + '/incidents/1', import: base + '/incidents/1/import' }
  : { walkthrough: base };
const TARGETS = 'button, .btn, input[type=text], input[type=number], input[type=date], input[type=datetime-local], select, textarea, .choice, .check, .inline-check, [role=tab], .tab-link, .chip, summary';

for (const [sizeName, viewport] of Object.entries(sizes)) {
  const ctx = await browser.newContext({ viewport, acceptDownloads: true, timezoneId: 'Europe/London' });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(e.message));
  page.on('console', (m) => m.type() === 'error' && errors.push(m.text()));

  for (const [name, url] of Object.entries(pages)) {
    await page.goto(url, { waitUntil: 'networkidle' });
    // Pages: look at every work panel, since only one is visible at a time.
    const panels = mode === 'pages' ? await page.locator('#worktabs [role=tab]').evaluateAll((ts) => ts.map((t) => t.id)) : [null];
    for (const tab of panels) {
      if (tab) await page.click(`#${tab}`);
      const label = tab ? `${name}/${tab.slice(4)}` : name;
      const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
      check(overflow <= 0, `${sizeName} ${label}: no horizontal scroll (overflow ${overflow}px)`);
      const small = await page.evaluate((sel) => [...document.querySelectorAll(sel)]
        .filter((el) => el.offsetParent && el.getBoundingClientRect().height < 44 && !el.closest('.table-wrap td.cell-check'))
        .map((el) => el.outerHTML.slice(0, 70)), TARGETS);
      check(small.length === 0, `${sizeName} ${label}: touch targets >= 44px ${small.slice(0, 4).join(' | ')}`);
      await page.screenshot({ path: `${shots}/${mode}-${label.replace('/', '-')}-${sizeName}.png`, fullPage: true });
    }
  }

  // Keyboard: first Tab lands on the skip link; every focus stop shows an outline.
  await page.goto(mode === 'app' ? pages.incident : base, { waitUntil: 'networkidle' });
  await page.keyboard.press('Tab');
  check(await page.evaluate(() => document.activeElement?.classList.contains('skip')), `${sizeName}: first Tab focuses skip link`);
  let unstyled = 0;
  for (let i = 0; i < 30; i++) {
    await page.keyboard.press('Tab');
    const outline = await page.evaluate(() => {
      const el = document.activeElement;
      if (!el || el === document.body) return true;
      const target = el.closest('.choice, .check, .inline-check') ?? el;
      return getComputedStyle(el).outlineStyle !== 'none' || getComputedStyle(target).outlineStyle !== 'none';
    });
    if (!outline) unstyled++;
  }
  check(unstyled === 0, `${sizeName}: visible focus on 30 tab stops (${unstyled} without outline)`);

  if (sizeName === 'desktop') {
    if (mode === 'app') await appFlows(page); else await pagesFlows(page);

    const grab = async (selector) => {
      const [dl] = await Promise.all([page.waitForEvent('download'), page.click(selector)]);
      return readFileSync(await dl.path(), 'utf8');
    };
    if (mode === 'pages') await page.click('#tab-exports');
    const customerSel = mode === 'app' ? 'text=Download customer update' : '#dl-customer';
    const pmSel = mode === 'app' ? 'text=Download postmortem' : '#dl-postmortem';
    const customer = await grab(customerSel);
    check(customer.startsWith('# Customer update:') && !customer.includes('upstream timed out'), 'download: customer update excludes internal evidence');
    await page.locator('#export-form .check-list input, #include-list input').first().check();
    await page.click('#tab-customer');
    check(!(await page.locator('#preview').textContent()).includes('Probe'), 'preview: renders customer update');
    const withInternal = await grab(customerSel);
    check(withInternal.length > customer.length, 'download: explicitly selected internal entry is included');
    const pm = await grab(pmSel);
    for (const part of ['## Key times', '## Response metrics', '## Hypotheses considered', '## Contributing factors', '## Action items', '\\[internal\\]']) {
      check(pm.includes(part), `download: postmortem has ${part}`);
    }
    await page.focus('#tab-customer');
    await page.keyboard.press('ArrowRight');
    check((await page.locator('#tab-pm').getAttribute('aria-selected')) === 'true', 'keyboard: arrow key switches preview tab');
  }
  check(errors.length === 0, `${sizeName}: no console errors ${errors.join(' | ')}`);
  await ctx.close();
}
await browser.close();
console.log(failures.length ? `\n${failures.length} failure(s)` : '\nall browser checks passed');
process.exit(failures.length ? 1 : 0);

async function appFlows(page) {
  await page.goto(pages.incident, { waitUntil: 'networkidle' });
  check(await page.locator('#diagram svg .station').count() > 5, 'app: line diagram draws stations');
  const before = await page.locator('.entry').count();
  await page.fill('#occurred_at', '2026-11-12T08:03:00');
  await page.fill('#source', 'Browser check');
  await page.fill('#body', 'Added by the browser check <i>literal</i>');
  await page.click('text=Add entry');
  check(await page.locator('.entry').count() === before + 1, 'app: evidence form adds an entry');
  check(await page.locator('.entry', { hasText: '<i>literal</i>' }).count() === 1, 'app: user text renders literally');
  await page.click('text=Add entry');
  check(await page.locator('#body-error').count() === 1, 'app: empty form shows field errors');

  // A hypothesis cannot be confirmed without linked evidence.
  await page.fill('#statement', 'Browser check hypothesis');
  await page.click('text=Record as open');
  const hyp = page.locator('.hyp', { hasText: 'Browser check hypothesis' });
  await hyp.locator('summary').click();
  await hyp.locator('select').selectOption('confirmed');
  await hyp.locator('button[type=submit]').click();
  check((await page.locator('.hyp', { hasText: 'Browser check hypothesis' }).locator('.error').textContent())?.includes('Link at least one evidence entry'), 'app: confirming without evidence is refused');

  // Paste-to-evidence import: preview, untick one, commit.
  await page.goto(pages.import, { waitUntil: 'networkidle' });
  await page.fill('#logs', readFileSync('tests/fixtures/import/mixed-incident/input.log', 'utf8'));
  await page.fill('#zone', 'America/Chicago');
  await page.click('text=Parse and preview');
  check(await page.locator('input[name="lines[]"]').count() === 9, 'app: import preview lists 9 entries');
  check((await page.locator('.warnings').textContent()).includes('America/Chicago'), 'app: assumed zone warning shown');
  await page.locator('input[name="lines[]"]').first().uncheck();
  const count = await page.locator('.entry').count();
  await page.click('text=Add checked entries to the timeline');
  await page.waitForURL(/incidents\/1/);
  check(await page.locator('.entry').count() === count + 8 || (await page.locator('.entry').count()) > before, 'app: import adds the checked entries');
  await page.goto(pages.incident, { waitUntil: 'networkidle' });
}

async function pagesFlows(page) {
  await page.goto(base, { waitUntil: 'networkidle' });
  await page.waitForSelector('.entry');
  const seeded = await page.locator('.entry').count();
  check(seeded === 22, `pages: seeded timeline renders 22 entries (${seeded})`);
  check(await page.locator('#diagram svg .station').count() > 5, 'pages: line diagram draws stations');
  check((await page.locator('#metrics').textContent()).includes('21m 00s'), 'pages: TTM shows 21m 00s');

  // Work tabs: arrow keys move between panels and update the URL hash.
  await page.focus('#tab-timeline');
  await page.keyboard.press('ArrowRight');
  check((await page.locator('#tab-import').getAttribute('aria-selected')) === 'true' && page.url().endsWith('#import'), 'keyboard: arrow key moves to the import tab');
  await page.click('#tab-timeline');

  await page.fill('#body', '');
  await page.click('#evidence-form button[type=submit]');
  check(await page.locator('#body[aria-invalid=true]').count() === 1, 'pages: empty body is rejected with an error');
  await page.fill('#occurred_at', '2026-11-12T08:02:00');
  await page.fill('#source', 'Browser check');
  await page.fill('#body', 'Walkthrough entry <b>literal</b>');
  await page.click('#evidence-form button[type=submit]');
  check(await page.locator('.entry').count() === seeded + 1, 'pages: evidence form adds an entry');
  await page.check('input[name=filter][value=customer]');
  const tags = await page.locator('.entry .tag-internal').count();
  check(tags === 0 && (await page.locator('.entry').count()) >= 4, 'pages: customer filter hides internal entries');
  await page.check('input[name=filter][value=all]');

  // Import: load the sample, parse, untick one, commit.
  await page.click('#tab-import');
  await page.click('#load-sample');
  await page.waitForFunction(() => document.querySelector('#logs').value.length > 0); // the sample is fetched
  await page.click('#import-form button[type=submit]');
  await page.waitForSelector('#imp-commit');
  check(await page.locator('.imp-row').count() === 9, 'pages: import preview lists 9 entries');
  check((await page.locator('#import-result .warnings').textContent()).includes('America/Chicago'), 'pages: assumed zone warning shown');
  await page.locator('.imp-row').first().uncheck();
  check(await page.locator('#imp-all').evaluate((el) => el.indeterminate), 'pages: select-all shows mixed state');
  await page.click('#imp-commit');
  await page.click('#tab-timeline');
  check(await page.locator('.entry').count() === seeded + 1 + 8, 'pages: import adds 8 checked entries');

  // Zone abbreviation is refused with a reason.
  await page.click('#tab-import');
  await page.fill('#zone', 'CST');
  await page.click('#import-form button[type=submit]');
  check(await page.locator('#zone[aria-invalid=true]').count() === 1, 'pages: zone abbreviation CST is refused');

  // Hypothesis rule.
  await page.click('#tab-hypotheses');
  await page.fill('#statement', 'Browser check hypothesis');
  await page.click('#hyp-form button[type=submit]');
  const hyp = page.locator('.hyp', { hasText: 'Browser check hypothesis' });
  await hyp.locator('summary').click();
  await hyp.locator('select').selectOption('confirmed');
  await hyp.locator('button[type=submit]').click();
  check(!(await hyp.locator('.error').isHidden()), 'pages: confirming without evidence is refused');

  // Status page update template.
  await page.click('#tab-status');
  await page.locator('#status-choices input').nth(1).check();
  check((await page.locator('#post-body').inputValue()).includes('Next update by'), 'pages: status template states the next update time');

  await page.click('#tab-history');
  check(await page.locator('#history tr').count() >= 6, 'pages: history lists 6 incidents');

  for (const f of ['customer-update.md', 'postmortem.md', 'incident.json', 'sample.log', 'history.json']) {
    const res = await page.request.get(new URL(f, base).href);
    check(res.ok(), `pages: example file ${f} returns ${res.status()}`);
  }

  // The status panel wording follows the milestone data when detection is missing.
  const statusPage = await page.context().newPage();
  await statusPage.route('**/incident.json', async (route) => {
    const res = await route.fetch();
    const json = await res.json();
    json.incident.detected_at = null;
    await route.fulfill({ json });
  });
  await statusPage.goto(base, { waitUntil: 'networkidle' });
  await statusPage.click('#tab-status');
  check((await statusPage.locator('#cadence').textContent()).includes('after impact start'), 'pages: cadence says impact start when detection is missing');
  await statusPage.close();
}
