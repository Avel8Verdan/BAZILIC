import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { setTimeout as delay } from 'node:timers/promises';

const siteUrl = process.argv[2];
assert(siteUrl, 'Supply a preview URL as the first argument');
const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const browser = await chromium.launch({ channel: 'chrome', headless: true });

function check(value, description) {
  assert(value, description);
}

async function waitForDialog(page, id, open) {
  await page.waitForFunction(([selector, open]) => document.querySelector(selector).open === open, [id, open]);
}

try {
  for (const viewport of [{ width: 1440, height: 900 }, { width: 390, height: 844 }]) {
    const context = await browser.newContext({ viewport, locale: 'ru-RU', timezoneId: 'Europe/Samara' });
    const page = await context.newPage();
    page.setDefaultTimeout(12000);
    const errors = [];
    await page.addInitScript(() => {
      window.smokeCWV = { lcpMs: null, cumulativeLayoutShift: 0 };
      new PerformanceObserver((list) => {
        window.smokeCWV.lcpMs = list.getEntries().at(-1)?.startTime ?? null;
      }).observe({ type: 'largest-contentful-paint', buffered: true });
      new PerformanceObserver((list) => {
        for (const entry of list.getEntries()) {
          if (!entry.hadRecentInput) window.smokeCWV.cumulativeLayoutShift += entry.value;
        }
      }).observe({ type: 'layout-shift', buffered: true });
    });
    page.on('pageerror', error => errors.push(`JavaScript: ${error.message}`));
    page.on('response', response => {
      if (new URL(response.url()).origin === new URL(siteUrl).origin && response.status() >= 400) {
        errors.push(`${response.status()} ${new URL(response.url()).pathname}`);
      }
    });

    const response = await page.goto(siteUrl, { waitUntil: 'load', timeout: 30000 });
    assert.equal(response.status(), 200);
    assert.equal(await page.locator('h1').count(), 1);
    await page.locator('.hero img').evaluate(image => image.decode());
    await delay(500);
    const initial = await page.evaluate(() => ({
      ...window.smokeCWV,
      horizontalOverflow: document.documentElement.scrollWidth > innerWidth,
      heroUrl: new URL(document.querySelector('.hero img').currentSrc).pathname,
      transferBytes: performance.getEntriesByType('resource').reduce((total, entry) => total + entry.transferSize, 0),
    }));
    check(!initial.horizontalOverflow, 'Page fits viewport');

    if (viewport.width < 600) {
      await page.locator('#burgerBtn').click();
      assert.equal(await page.locator('#burgerBtn').getAttribute('aria-expanded'), 'true');
      await page.locator('#mobileNav a[href="#spa"]').click();
      assert.equal(await page.locator('#burgerBtn').getAttribute('aria-expanded'), 'false');
      assert.equal(new URL(page.url()).hash, '#spa');
      await page.locator('#burgerBtn').click();
      await page.keyboard.press('Escape');
      assert.equal(await page.locator('#burgerBtn').getAttribute('aria-expanded'), 'false');
    }

    const counts = { all: 33, house2: 14, house3: 9, territory: 13 };
    for (const [group, count] of Object.entries(counts)) {
      const filter = page.locator(`[data-filter=${group}]`);
      await filter.click();
      assert.equal(await page.locator('#galleryGrid figure').count(), count, `Gallery group ${group}`);
      check(await filter.evaluate(el => el.classList.contains('is-active')), `Active marker ${group}`);
      assert.equal(await filter.getAttribute('aria-pressed'), 'true');
    }
    await page.locator('[data-filter=house2]').click();
    await page.locator('#galleryGrid figure').first().focus();
    await page.keyboard.press('Enter');
    await waitForDialog(page, '#lightboxDialog', true);
    await page.locator('#lightboxImg').evaluate(image => image.decode());
    assert.match(await page.locator('#lightboxCaption').textContent(), /1 \/ 14/);
    await page.keyboard.press('ArrowLeft');
    assert.match(await page.locator('#lightboxCaption').textContent(), /14 \/ 14/);
    await page.keyboard.press('ArrowRight');
    assert.match(await page.locator('#lightboxCaption').textContent(), /1 \/ 14/);
    await page.keyboard.press('Escape');
    await waitForDialog(page, '#lightboxDialog', false);
    await page.locator('[data-open-house-gallery=house3]').click();
    assert.match(await page.locator('#lightboxCaption').textContent(), /1 \/ 9/);
    await page.locator('#lightboxNext').click();
    assert.match(await page.locator('#lightboxCaption').textContent(), /2 \/ 9/);
    await page.locator('#lightboxPrev').click();
    assert.match(await page.locator('#lightboxCaption').textContent(), /1 \/ 9/);
    await page.locator('#lightboxClose').click();
    await waitForDialog(page, '#lightboxDialog', false);

    const slider = page.locator('[data-house-slider=house2]');
    const counter = slider.locator('.slider-counter');
    assert.match((await counter.textContent()).trim(), /1\s*\/\s*14/);
    await slider.locator('[data-dir="-1"]').click();
    assert.match(await counter.textContent(), /14\s*\/\s*14/);
    await slider.locator('[data-dir="1"]').click();
    assert.match(await counter.textContent(), /1\s*\/\s*14/);

    const bookingButton = page.locator('button[data-open-booking]:not([data-open-booking=""])').first();
    const preset = await bookingButton.getAttribute('data-open-booking');
    await bookingButton.click();
    await waitForDialog(page, '#bookingDialog', true);
    assert.equal(await page.locator('#bookingHouse').inputValue(), preset);
    const booking = page.locator('#bookingForm');
    const dates = await booking.evaluate(form => [form.elements.checkin.value, form.elements.checkout.value]);
    check(dates[0] && dates[1] > dates[0], 'Default dates have positive length');
    assert.equal(await booking.locator('input[name=addon]:checked').count(), 0);
    await booking.locator('input[name=guestName]').fill('Проверка БАЗИЛИК');
    await booking.locator('input[name=phone]').fill('+7 (999) 000-00-00');
    const checkout = booking.locator('input[name=checkout]');
    await checkout.fill(dates[0]);
    assert.equal(await checkout.evaluate(field => field.validity.rangeUnderflow), true);
    await booking.locator('button[type=submit]').click({ noWaitAfter: true });
    assert.equal(await page.locator('#bookingSuccess').isHidden(), true);
    await checkout.fill(dates[1]);
    await booking.locator('button[type=submit]').click({ noWaitAfter: true });
    await page.locator('#bookingSuccess').waitFor({ state: 'visible' });
    const href = new URL(await page.locator('#waSendLink').getAttribute('href'));
    assert.equal(href.origin, 'https://wa.me');
    assert.equal(href.pathname, '/79276881500');
    const message = href.searchParams.get('text');
    check(message.includes('Проверка БАЗИЛИК') && message.includes(dates[0]) && message.includes(dates[1]), 'Booking displays and encodes guest data');
    await page.locator('#closeBooking').click();
    await waitForDialog(page, '#bookingDialog', false);
    await page.locator('.hero [data-open-booking]').click();
    await booking.waitFor({ state: 'visible' });
    await page.locator('#bookingSuccess').waitFor({ state: 'hidden' });
    await page.keyboard.press('Escape');
    await waitForDialog(page, '#bookingDialog', false);

    assert.deepEqual(errors, [], 'No page errors or failed first-party responses');
    console.log(JSON.stringify({ viewport, response: response.status(), ...initial, status: 'passed' }));
    await context.close();
  }
} finally {
  await browser.close();
}
