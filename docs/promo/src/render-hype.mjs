// Renders the Season 1 hype poster (src/posters/hype.html) at @2x:
//   posters/x/hype-x-<lang>.png (1600×900) and posters/feed/hype-feed-<lang>.png (1080×1350).
// A poster is only written when its probe passes: no console error, no page error, no failed
// request, every probed part inside the poster, no two top-level parts overlapping, no text
// clipped by an ellipsis or spilling out of its box.
// Usage (repo root): node docs/promo/src/render-hype.mjs [x|feed ...]
import { createRequire } from 'module';
import { fileURLToPath, pathToFileURL } from 'url';
import path from 'path';
import fs from 'fs';

const require = createRequire(import.meta.url);
const { chromium } = require(path.join(process.env.HOME, '.npm-global/lib/node_modules/playwright'));
const here = path.dirname(fileURLToPath(import.meta.url));
const out = path.resolve(here, '..', 'posters');
const formats = { x: [1600, 900], feed: [1080, 1350] };
const wanted = process.argv.slice(2).filter((a) => formats[a]);
const list = (wanted.length ? wanted : Object.keys(formats)).flatMap((f) => ['de', 'en'].map((lang) => ({ f, lang })));

const browser = await chromium.launch({ executablePath: '/usr/bin/chromium' });
let failed = 0;
for (const { f, lang } of list) {
  const [w, h] = formats[f];
  const page = await browser.newPage({ viewport: { width: w, height: h }, deviceScaleFactor: 2 });
  const problems = [];
  page.on('console', (m) => { if (m.type() === 'error' || m.type() === 'warning') problems.push(`console ${m.type()}: ${m.text()}`); });
  page.on('pageerror', (e) => problems.push(`pageerror: ${e.message}`));
  page.on('requestfailed', (r) => problems.push(`request failed: ${r.url()}`));
  page.on('response', (r) => { if (r.status() >= 400) problems.push(`HTTP ${r.status()}: ${r.url()}`); });
  const url = pathToFileURL(path.join(here, 'posters', 'hype.html')).href + `?f=${f}&lang=${lang}`;
  await page.goto(url, { waitUntil: 'networkidle' });
  await page.waitForSelector('body[data-ready="1"]');
  const probe = await page.evaluate(() => {
    const P = document.getElementById('poster').getBoundingClientRect();
    const issues = [];
    const parts = [...document.querySelectorAll('[data-probe]')];
    for (const el of parts) {
      const r = el.getBoundingClientRect();
      if (r.left < P.left - 0.5 || r.top < P.top - 0.5 || r.right > P.right + 0.5 || r.bottom > P.bottom + 0.5) {
        issues.push(`${el.dataset.probe} outside poster (${Math.round(r.left)},${Math.round(r.top)})–(${Math.round(r.right)},${Math.round(r.bottom)})`);
      }
    }
    // top-level parts (direct grid areas) must not overlap
    const top = [...document.querySelectorAll('.frame > [data-probe]')].map((el) => [el.dataset.probe, el.getBoundingClientRect()]);
    for (let i = 0; i < top.length; i++) for (let j = i + 1; j < top.length; j++) {
      const [a, A] = top[i], [b, B] = top[j];
      if (A.left < B.right - 1 && B.left < A.right - 1 && A.top < B.bottom - 1 && B.top < A.bottom - 1) issues.push(`${a} overlaps ${b}`);
    }
    // pool children must not overlap each other
    const kids = [...document.querySelectorAll('.pool [data-probe]')].map((el) => [el.dataset.probe, el.getBoundingClientRect()]);
    for (let i = 0; i < kids.length; i++) for (let j = i + 1; j < kids.length; j++) {
      const [a, A] = kids[i], [b, B] = kids[j];
      if (A.left < B.right - 1 && B.left < A.right - 1 && A.top < B.bottom - 1 && B.top < A.bottom - 1) issues.push(`${a} overlaps ${b}`);
    }
    // clipped or spilling text
    for (const el of document.querySelectorAll('.nm, .sats, .md, .jack, .val, .url, .cta, .h, .g, .r, .m, .ghead b, .live, .lab')) {
      if (el.scrollWidth > el.clientWidth + 1 && getComputedStyle(el).overflow !== 'visible') issues.push(`clipped: "${el.textContent.trim()}" (${el.scrollWidth} > ${el.clientWidth})`);
      const r = el.getBoundingClientRect(), box = el.closest('.tile, .mc, .paid, .bk, .hero, .head');
      if (box) { const B = box.getBoundingClientRect(); if (r.right > B.right + 1 || r.left < B.left - 1) issues.push(`spills: "${el.textContent.trim()}"`); }
    }
    const jack = document.getElementById('jack');
    return { issues, jackPx: parseFloat(jack.style.fontSize || getComputedStyle(jack).fontSize) };
  });
  const all = [...problems, ...probe.issues];
  const dir = path.join(out, f);
  fs.mkdirSync(dir, { recursive: true });
  const file = path.join(dir, `hype-${f}-${lang}${all.length ? '.FAIL' : ''}.png`);
  await page.locator('#poster').screenshot({ path: file });
  console.log(`${all.length ? 'FAIL' : 'ok  '} ${path.relative(process.cwd(), file)} (jackpot ${probe.jackPx}px)`);
  for (const p of all) console.log('     - ' + p);
  if (all.length) failed++;
  await page.close();
}
await browser.close();
process.exit(failed ? 1 : 0);
