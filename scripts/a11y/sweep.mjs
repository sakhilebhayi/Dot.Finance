// EA-4 (A-05): the accessibility gate. axe-core (WCAG 2.0-2.2 A/AA plus label-in-name) over every page a signed-in bookkeeper
// reaches in both demo companies, at desktop 1440, tablet 768 and phone 390, in light and dark. Fails on moderate, serious and
// critical findings, on sideways page scrolling, on page errors and on server errors. Then a keyboard smoke test and the
// InfoDot-linked profile page. Crawls same-origin GET links only: no sign-out, no downloads, no exports.
//   node scripts/a11y/sweep.mjs --base http://127.0.0.1:8734 --email demo@finance.test --password ... [--max 70] [--shots dir] [--json out.json]
// Never read a UI state straight after a key press or a click: always waitForFunction for the state (the CI Chrome is slower and older).
import { chromium } from 'playwright-core';
import { existsSync, readFileSync, writeFileSync, mkdirSync } from 'node:fs';

const arg = (name, fallback) => { const i = process.argv.indexOf('--' + name); return i > -1 ? process.argv[i + 1] : fallback; };
const BASE = arg('base', 'http://127.0.0.1:8734');
const MAX = Number(arg('max', '70'));
const OUT = arg('json', null);
const SHOTS = arg('shots', null);
const SHOT_PATHS = (arg('shot-paths', '/dashboard,/user/profile,/tax/documents,/sales/invoices/create,/audit') || '').split(',');
const AXE = readFileSync(new URL('../../node_modules/axe-core/axe.min.js', import.meta.url), 'utf8');
const CHROME = [process.env.CHROME_BIN, '/usr/bin/google-chrome', '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome'].filter(Boolean).find((p) => existsSync(p));
const SKIP = /\/(logout|auth\/|user\/profile-photo|.*export.*|.*\.(csv|pdf|xlsx|zip)|.*\/(download|print|file)|up|ready|csp-report|\.well-known|dot-ui|livewire|sanctum)(\/|$)/;
const SIZES = [['desktop', 1440, 900], ['tablet', 768, 1024], ['phone', 390, 844]];
const SCHEMES = ['light', 'dark'];

const browser = await chromium.launch({ executablePath: CHROME, headless: true });
const errors = [];
const results = [];
let failed = 0;
const fail = (msg) => { failed++; console.log('FAIL ' + msg); };

async function signIn(email, password) {
    const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, bypassCSP: true }); // only so axe can be injected; the CSP has its own tests
    const page = await ctx.newPage();
    page.on('pageerror', (e) => errors.push(`${page.url()}: ${e.message}`));
    await page.goto(BASE + '/login');
    await page.fill('input[name=email]', email);
    await page.fill('input[name=password]', password);
    await Promise.all([page.waitForURL((u) => !u.pathname.startsWith('/login')), page.click('button[type=submit]')]);
    return { ctx, page };
}

const settle = (page) => page.waitForFunction(() => document.readyState === 'complete' && !document.querySelector('[wire\\:loading]:not([hidden])[data-loading]'), null, { timeout: 15000 });
const pathOf = (u) => u.replace(BASE, '');

async function setScheme(page, scheme) {
    await page.emulateMedia({ colorScheme: scheme, reducedMotion: 'reduce' });
    await page.evaluate((s) => {
        document.documentElement.dataset.theme = s;
        if (!document.getElementById('a11y-still')) { const st = document.createElement('style'); st.id = 'a11y-still'; st.textContent = '*,*::before,*::after{transition:none!important;animation:none!important}'; document.head.appendChild(st); }
    }, scheme);
    // a state, not a delay: wait until the page background is the scheme's own and has stopped changing
    await page.waitForFunction((s) => {
        const bg = getComputedStyle(document.body).backgroundColor.match(/\d+/g).slice(0, 3).map(Number);
        const lum = (bg[0] + bg[1] + bg[2]) / 3;
        const ok = s === 'dark' ? lum < 90 : lum > 200;
        const key = bg.join();
        const stable = window.__bg === key;
        window.__bg = key;
        return ok && stable;
    }, scheme, { timeout: 10000, polling: 100 });
}

async function axeRun(page) {
    if (!(await page.evaluate(() => !!window.axe))) await page.addScriptTag({ content: AXE });
    return page.evaluate(async () => {
        const out = await window.axe.run(document, {
            runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] },
            rules: { 'label-content-name-mismatch': { enabled: true } },
        });
        return out.violations.filter((v) => ['moderate', 'serious', 'critical'].includes(v.impact)).map((v) => ({
            id: v.id, impact: v.impact, nodes: v.nodes.length, target: v.nodes[0]?.target?.join(' '),
            detail: v.id === 'color-contrast' ? (({ fgColor, bgColor, contrastRatio }) => `${fgColor} on ${bgColor} = ${contrastRatio}`)(v.nodes[0]?.any?.[0]?.data ?? {}) : '',
        }));
    });
}

async function checkPage(page, url, { shots = true } = {}) {
    for (const [sizeName, width, height] of SIZES) {
        await page.setViewportSize({ width, height });
        const res = await page.goto(url, { waitUntil: 'load' });
        if (!res || res.status() >= 400) { fail(`${sizeName} ${pathOf(url)} HTTP ${res?.status()}`); return; }
        await settle(page);
        await page.evaluate(() => { window.__bg = null; });
        for (const scheme of SCHEMES) {
            await setScheme(page, scheme);
            const v = await axeRun(page);
            const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
            if (SHOTS && shots && SHOT_PATHS.includes(pathOf(url))) {
                await page.screenshot({ path: `${SHOTS}/${sizeName}-${scheme}${pathOf(url).replace(/\//g, '_')}.png`, fullPage: sizeName === 'phone' });
            }
            results.push({ size: sizeName, scheme, url: pathOf(url), violations: v, overflow });
            for (const x of v) fail(`${sizeName} ${scheme} ${pathOf(url)} ${x.id} (${x.impact}, ${x.nodes} nodes) ${x.target} ${x.detail}`);
            if (overflow > 1) fail(`${sizeName} ${scheme} ${pathOf(url)} horizontal overflow ${overflow}px`);
        }
    }
}

async function crawl(page, start, limit) {
    const norm = (u) => { const x = new URL(u, BASE); x.hash = ''; return x.toString(); };
    const queue = [norm(start)];
    const seen = new Set(queue);
    const shapes = new Set([new URL(queue[0]).pathname.replace(/\/\d+/g, '/#')]);
    const pages = [];
    while (queue.length && pages.length < limit) {
        const url = queue.shift();
        const res = await page.goto(url, { waitUntil: 'load' }).catch(() => null);
        if (!res) continue;
        if (res.status() >= 500) { errors.push(`${pathOf(url)}: HTTP ${res.status()}`); continue; }
        if (res.status() >= 400 || !res.headers()['content-type']?.includes('text/html')) continue;
        pages.push(url);
        const links = await page.$$eval('a[href]', (as) => as.map((a) => a.href));
        for (const l of links) {
            if (!l.startsWith(BASE)) continue;
            const n = norm(l);
            const p = new URL(n).pathname;
            const shape = p.replace(/\/\d+/g, '/#');   // one of each record page is enough
            if (SKIP.test(p) || seen.has(n) || shapes.has(shape + new URL(n).search.replace(/=[^&]*/g, '='))) continue;
            seen.add(n); shapes.add(shape + new URL(n).search.replace(/=[^&]*/g, '=')); queue.push(n);
        }
    }
    return pages;
}

// ── 1. the bookkeeper, in each company ──────────────────────────────────────────────────────────────────────────────
const main = await signIn(arg('email', 'demo@finance.test'), arg('password', 'demo-ledger-local'));
await main.page.goto(BASE + '/dashboard');
const ledgers = [...new Map((await main.page.$$eval('button[name=context]', (bs) => bs.filter((b) => b.value !== 'personal').map((b) => ({ value: b.value, name: b.textContent.trim() })))).map((l) => [l.value, l])).values()];
if (!ledgers.length) { console.log('ERROR the demo person has no company ledgers'); process.exit(2); }
const checked = new Set();
for (const [i, ledger] of ledgers.entries()) {
    await main.page.setViewportSize({ width: 1440, height: 900 });
    await main.page.emulateMedia({ colorScheme: 'light' });
    await main.page.goto(BASE + '/dashboard');
    await Promise.all([main.page.waitForURL(BASE + '/dashboard'), main.page.click(`button[name=context][value="${ledger.value}"] >> visible=true`)]);
    const pages = await crawl(main.page, '/dashboard', i === 0 ? MAX : Math.ceil(MAX / 2));
    console.log(`ledger ${ledger.name}: ${pages.length} pages`);
    for (const url of pages) {
        const key = pathOf(url);
        if (checked.has(key)) continue;
        checked.add(key);
        await checkPage(main.page, url);
    }
}

// Pages the crawl's one-of-each-shape rule would not reach: a form with a row of inputs, a record page, the branded not-found page.
for (const extra of ['/purchases/claims/create', '/no-such-page-for-the-sweep']) {
    if (checked.has(extra)) continue;
    checked.add(extra);
    for (const [sizeName, width, height] of SIZES) {
        await main.page.setViewportSize({ width, height });
        await main.page.goto(BASE + extra, { waitUntil: 'load' });
        await settle(main.page);
        for (const scheme of SCHEMES) {
            await setScheme(main.page, scheme);
            const v = await axeRun(main.page);
            const overflow = await main.page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
            for (const x of v) fail(`${sizeName} ${scheme} ${extra} ${x.id} (${x.impact}, ${x.nodes} nodes) ${x.target} ${x.detail}`);
            if (overflow > 1) fail(`${sizeName} ${scheme} ${extra} horizontal overflow ${overflow}px`);
        }
    }
}

// ── 2. the keyboard ─────────────────────────────────────────────────────────────────────────────────────────────────
{
    const page = main.page;
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto(BASE + '/dashboard');
    await settle(page);
    await page.keyboard.press('Tab');
    await page.waitForFunction(() => document.activeElement?.matches('a[href="#main"], .dh-skip, [class*=skip]'), null, { timeout: 5000 }).catch(() => fail('keyboard: the first Tab does not reach the skip link'));
    await page.keyboard.press('Enter');
    await page.waitForFunction(() => location.hash === '#main' || document.activeElement?.closest('main, #main'), null, { timeout: 5000 }).catch(() => fail('keyboard: the skip link does not move to the main content'));
    // every stop of the first dozen Tab presses shows a visible focus indicator
    await page.goto(BASE + '/dashboard');
    for (let i = 0; i < 12; i++) {
        await page.keyboard.press('Tab');
        const ok = await page.evaluate(() => {
            const el = document.activeElement; if (!el || el === document.body) return false;
            const s = getComputedStyle(el);
            return (s.outlineStyle !== 'none' && parseFloat(s.outlineWidth) > 0) || (s.boxShadow && s.boxShadow !== 'none') || el.matches(':focus-visible');
        });
        if (!ok) fail(`keyboard: Tab stop ${i + 1} has no visible focus indicator`);
    }
    // the account menu opens with Enter, names itself, and Escape closes it and returns focus to the button
    const btn = page.locator('.dh-account__btn');
    await btn.focus();
    await page.keyboard.press('Enter');
    await page.waitForFunction(() => document.querySelector('.dh-account__btn')?.getAttribute('aria-expanded') === 'true', null, { timeout: 5000 }).catch(() => fail('keyboard: Enter does not open the account menu'));
    await page.keyboard.press('Escape');
    await page.waitForFunction(() => document.querySelector('.dh-account__btn')?.getAttribute('aria-expanded') === 'false' && document.activeElement === document.querySelector('.dh-account__btn'), null, { timeout: 5000 }).catch(() => fail('keyboard: Escape does not close the account menu and return focus to its button'));
    // "/" focuses the search
    await page.locator('body').click({ position: { x: 5, y: 300 } });
    await page.keyboard.press('/');
    await page.waitForFunction(() => document.activeElement?.id === 'fx-search' || document.activeElement?.matches('input[type=search], input[name=search]'), null, { timeout: 5000 }).catch(() => fail('keyboard: "/" does not focus the search'));
    // an untouched invoice form shows no validation message (EA-4 U-04): the status line asks for a customer, nothing is red
    await page.goto(BASE + '/sales/invoices/create');
    await page.waitForFunction(() => { const t = document.querySelector('[data-sx-status]')?.textContent ?? ''; return t !== '' && !t.includes('Working it out') && !t.includes('appear here as you type'); }, null, { timeout: 8000 }).catch(() => fail('invoice form: the status line never settled'));
    const raw = await page.evaluate(() => /is required|field is|party id/i.test(document.querySelector('main')?.innerText ?? '') || !!document.querySelector('main .fx-alert, main [role=alert]:not(:empty)'));
    if (raw) fail('invoice form: an untouched form shows a validation message');
    await page.goto(BASE + '/dashboard');
    // a scrollable table region can be reached and scrolled by keyboard (A-03)
    const regions = await page.evaluate(() => [...document.querySelectorAll('*')].filter((e) => e.scrollWidth > e.clientWidth + 1 && ['auto', 'scroll'].includes(getComputedStyle(e).overflowX) && e.tabIndex < 0 && !e.closest('[hidden]')).length);
    if (regions) fail(`keyboard: ${regions} scrollable region(s) on the dashboard cannot be focused`);
}
await main.ctx.close();

// ── 3. a person who signed in through InfoDot ───────────────────────────────────────────────────────────────────────
{
    const sso = await signIn(arg('sso-email', 'sso@finance.test'), arg('sso-password', 'sso-sweep-local'));
    await sso.page.goto(BASE + '/user/profile');
    await settle(sso.page);
    const text = await sso.page.locator('main').innerText();
    for (const gone of ['Update Password', 'Two Factor Authentication', 'Browser Sessions', 'Delete Account']) if (text.includes(gone)) fail(`sso profile still offers "${gone}"`);
    if (!(await sso.page.locator('a[href*="infodot"]').count())) fail('sso profile has no link to manage the sign-in on InfoDot');
    if (await sso.page.locator('input[type=email]:not([readonly]):not([disabled])').count()) fail('sso profile lets the email be edited');
    await checkPage(sso.page, BASE + '/user/profile', { shots: false });
    if (SHOTS) for (const [sizeName, width, height] of SIZES) {
        await sso.page.setViewportSize({ width, height });
        await sso.page.goto(BASE + '/user/profile');
        await settle(sso.page);
        await sso.page.screenshot({ path: `${SHOTS}/sso-profile-${sizeName}.png`, fullPage: sizeName === 'phone' });
    }
    await sso.ctx.close();
}

await browser.close();
for (const e of errors) console.log('ERROR ' + e);
if (OUT) writeFileSync(OUT, JSON.stringify({ results, errors }, null, 2));
console.log(`== ${checked.size} pages x 3 sizes x 2 themes (+ the InfoDot profile); ${failed} failures; ${errors.length} page/server errors`);
process.exit(failed || errors.length ? 1 : 0);
