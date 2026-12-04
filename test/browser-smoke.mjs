import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { setTimeout as delay } from 'node:timers/promises';

const siteUrl = process.argv[2];
const stagingUrl = process.argv[3];
assert(siteUrl, 'Supply a production preview URL, followed optionally by a staging preview URL');
const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const browser = await chromium.launch({ channel: 'chrome', headless: true });
const viewports = [{ width: 1440, height: 900 }, { width: 390, height: 844 }];

function check(value, description) {
  assert(value, description);
}

async function waitForDialog(page, id, open) {
  await page.waitForFunction(([selector, open]) => document.querySelector(selector).open === open, [id, open]);
}

async function assertBookingCleared(page) {
  await page.waitForFunction(() => !document.getElementById('waSendLink').hasAttribute('href'));
  assert.equal(await page.locator('#bookingForm [name=guestName]').inputValue(), '');
  assert.equal(await page.locator('#bookingForm [name=phone]').inputValue(), '');
}

async function assertPhotoOrder(page, section, photo, copy) {
  const block = page.locator(section);
  const [image, description] = await Promise.all([
    block.locator(photo).boundingBox(),
    block.locator(copy).boundingBox(),
  ]);
  check(image?.width && description?.width, `${section}: photo and description are visible`);
  if (page.viewportSize().width > 1120) {
    check(image.x + image.width <= description.x + 1, `${section}: photo is on the left`);
  } else {
    check(image.y + image.height <= description.y + 1, `${section}: photo is above the description`);
  }
}

async function assertLandings(page, baseUrl) {
  for (const path of ['/doma/', '/doma/35-m2/', '/doma/75-m2/', '/basseyn-i-banya/', '/kak-dobratsya/']) {
    assert.equal((await page.goto(new URL(path, baseUrl).href)).status(), 200, path);
    await assertPhotoOrder(page, '.landing-hero', '.landing-media', ':scope > div');
    await page.locator('.landing-photo').evaluate((image) => image.decode());
    assert.equal(await page.locator('link[rel=canonical]').getAttribute('href'), `https://bazilic63.ru${path}`);
    check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), `${path}: fits viewport`);
  }
}

async function assertScenicMotion(page) {
  const landscape = page.locator('#about');
  const photo = landscape.locator('.split-media img');
  const running = (image) => image.getAnimations().some((animation) => animation.playState === 'running');
  check(!(await photo.evaluate(running)), 'Below-fold photo does not animate before scrolling');
  await photo.scrollIntoViewIfNeeded();
  await page.waitForFunction(() => document.querySelector('#about [data-photo-motion-visible]') !== null);
  check(await photo.evaluate(running), 'Visible landscape starts slow camera movement');
  await page.emulateMedia({ reducedMotion: 'reduce' });
  check(!(await photo.evaluate(running)), 'Reduced motion disables camera movement');
  await page.emulateMedia({ reducedMotion: 'no-preference' });
  const pool = page.locator('#spa [data-water-motion=pool]');
  await pool.scrollIntoViewIfNeeded();
  await pool.locator('img').evaluate((image) => image.decode());
  const waterAlpha = ([x, y]) => document.querySelector('#spa [data-water-motion=pool] canvas')
    .getContext('2d').getImageData(x, y, 1, 1).data[3];
  await page.waitForFunction((point) => document.querySelector('#spa [data-water-motion=pool] canvas')
    .getContext('2d').getImageData(...point, 1, 1).data[3] > 15, [500, 400]);
  assert.equal(await page.evaluate(waterAlpha, [100, 100]), 0, 'Water motion stays inside the pool');
  await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'instant' }));
  await page.waitForFunction((point) => document.querySelector('#spa [data-water-motion=pool] canvas')
    .getContext('2d').getImageData(...point, 1, 1).data[3] === 0, [500, 400]);

  const sky = page.locator('#contacts [data-cloud-motion]');
  await sky.scrollIntoViewIfNeeded();
  const clouds = sky.locator('.cloud-motion');
  await clouds.waitFor({ state: 'visible' });
  const cloudPhoto = clouds.locator('img');
  check(await cloudPhoto.evaluate(running), 'Clouds move when their photo is visible');
  await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'instant' }));
  await page.waitForFunction(() => document.querySelector('#contacts .cloud-motion img').getAnimations()
    .every((animation) => animation.playState === 'paused'));
}

async function assertDuskReplay(page) {
  const phase = page.locator('.hero-scene');
  const replay = page.locator('[data-hero-replay]');
  await page.waitForFunction(() => document.querySelector('.hero-scene').dataset.phase === 'night');
  assert.equal(await replay.isEnabled(), true, 'The replay star appears at night');
  await replay.click();
  await page.waitForFunction(() => document.querySelector('.hero-scene').dataset.phase === 'dusk');
  assert.equal(await replay.isEnabled(), false, 'Dusk plays once until completion');
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.reload();
  assert.equal(await phase.getAttribute('data-phase'), 'day', 'Reduced motion starts with a still daylight photo');
  assert.equal(await replay.isEnabled(), false);
}

async function assertStagingBooking(page) {
  const requests = [];
  await page.route('**/api/booking.php', async (route) => {
    const request = route.request();
    assert.equal(request.method(), 'POST');
    requests.push(request.postDataJSON());
    if (requests.length === 1) {
      await route.fulfill({ status: 503, json: { ok: false, error: 'unavailable' } });
    } else {
      await route.fulfill({ status: 202, json: { ok: true, status: 'accepted' } });
    }
  });
  const popupTrigger = page.getByRole('button', { name: /Уточнить свободные даты/ });
  const popup = page.locator('#availabilityDialog');
  assert.equal(await popup.evaluate((dialog) => dialog.open), false);
  await popupTrigger.click();
  await waitForDialog(page, '#availabilityDialog', true);
  await popup.getByRole('button', { name: 'Закрыть' }).click();
  await waitForDialog(page, '#availabilityDialog', false);
  await popupTrigger.click();
  await popup.getByRole('button', { name: 'Выбрать дом и даты' }).click();
  await waitForDialog(page, '#availabilityDialog', false);
  await waitForDialog(page, '#bookingDialog', true);

  const form = page.locator('#bookingForm');
  const name = 'Проверка БАЗИЛИК';
  const phone = '+7 (999) 000-00-00';
  const phoneLink = 'tel:+79276881500';
  const review = page.locator('#bookingSuccess');
  const callback = form.getByRole('checkbox', { name: 'Перезвоните мне' });
  const immediateCall = form.getByRole('link', { name: 'Позвонить сейчас' });
  const reviewCall = review.getByRole('link', { name: 'Позвонить сейчас' });
  const reviewButton = form.getByRole('button', { name: 'Проверить заявку' });
  const send = review.getByRole('button', { name: 'Отправить заявку' });
  const fillContact = async () => {
    await form.locator('input[name=guestName]').fill(name);
    await form.locator('input[name=phone]').fill(phone);
  };

  assert.equal(await immediateCall.isVisible(), true);
  assert.equal(await immediateCall.getAttribute('href'), phoneLink);
  assert.equal(await callback.isChecked(), false);
  await fillContact();
  await callback.check();
  await form.locator('input[name=addon]').first().check();
  await reviewButton.click();
  await review.waitFor({ state: 'visible' });
  assert.equal(requests.length, 0, 'Review does not send guest details');
  assert.match(await review.locator('#bookingSummaryText').textContent(), /Перезвоните мне/);
  assert.equal(await reviewCall.getAttribute('href'), phoneLink);
  const fallback = review.locator('#waSendLink');
  const whatsapp = new URL(await fallback.getAttribute('href'));
  assert.equal(whatsapp.origin, 'https://wa.me');
  assert.ok(whatsapp.searchParams.get('text').includes(name));
  assert.match(whatsapp.searchParams.get('text'), /перезвоните мне/i);

  await send.click();
  const retry = review.getByRole('button', { name: 'Повторить отправку' });
  await retry.waitFor({ state: 'visible' });
  assert.equal(await fallback.isVisible(), true);
  assert.equal(await reviewCall.isVisible(), true);
  assert.match(await review.getByRole('status').textContent(), /WhatsApp/);
  await retry.click();
  await review.getByRole('heading', { name: 'Заявка принята' }).waitFor();
  assert.equal(requests.length, 2);
  assert.deepEqual(requests[0], requests[1], 'A retry sends the same data with the same request ID');
  assert.equal(requests[1].contactMethod, 'callback');
  assert.equal(requests[1].name, name);
  assert.equal(requests[1].phone, phone);
  assert.deepEqual(requests[1].addons, ['Банный чан на дровах']);
  assert.equal(new URL(page.url()).search, '');
  assert.deepEqual(await page.evaluate(() => [Object.keys(localStorage), Object.keys(sessionStorage)]), [['bazilic-theme'], []]);
  await page.locator('#closeBooking').click();
  await waitForDialog(page, '#bookingDialog', false);
  await assertBookingCleared(page);

  await page.locator('.hero [data-open-booking]').click();
  assert.equal(await callback.isChecked(), false, 'A new booking defaults to a regular submission');
  await fillContact();
  await reviewButton.click();
  assert.doesNotMatch(await review.locator('#bookingSummaryText').textContent(), /Перезвоните мне/);
  assert.doesNotMatch(new URL(await fallback.getAttribute('href')).searchParams.get('text'), /перезвоните мне/i);
  await send.click();
  await review.getByRole('heading', { name: 'Заявка принята' }).waitFor();
  assert.equal(requests.length, 3);
  assert.deepEqual(Object.keys(requests[2]).sort(), ['addons', 'checkin', 'checkout', 'house', 'name', 'phone', 'requestId']);
  await page.locator('#closeBooking').click();
  await waitForDialog(page, '#bookingDialog', false);
  await assertBookingCleared(page);
}

async function assertStaging(page) {
  await page.emulateMedia({ colorScheme: 'dark', reducedMotion: 'reduce' });
  const response = await page.goto(stagingUrl);
  assert.equal(response.status(), 200);
  await assertPhotoOrder(page, '#about', '.split-media', '.split-copy');
  const root = page.locator('html');
  const toggle = page.getByRole('button', { name: 'Тёмная тема' });
  const photos = page.locator('.hero-bg, #about img, .slider-main-img, #galleryGrid img, #lightboxImg');
  const assertColorPhotos = async () => {
    const filters = await photos.evaluateAll((images) => images.map((image) => getComputedStyle(image).filter));
    assert.ok(filters.length > 10, 'The page includes the photo galleries');
    for (const filter of filters) assert.doesNotMatch(filter, /grayscale\(/, 'Photos retain color in the current theme');
  };
  assert.equal(await toggle.count(), 2);
  assert.equal(await root.getAttribute('data-theme'), 'dark');
  await assertColorPhotos();
  await toggle.first().click();
  assert.equal(await root.getAttribute('data-theme'), 'light');
  assert.deepEqual(await toggle.evaluateAll((buttons) => buttons.map((button) => button.getAttribute('aria-pressed'))), ['false', 'false']);
  await assertColorPhotos();
  await toggle.last().click();
  assert.equal(await root.getAttribute('data-theme'), 'dark');
  await page.reload();
  await page.emulateMedia({ colorScheme: 'light', reducedMotion: 'reduce' });
  assert.equal(await root.getAttribute('data-theme'), 'dark', 'Explicit choice survives reload and system theme change');
  await assertStagingBooking(page);
  await assertLandings(page, stagingUrl);
  assert.equal(await toggle.count(), 2, 'Internal pages have header and footer theme controls');
  assert.equal(await root.getAttribute('data-theme'), 'dark');
}

try {
  for (const viewport of viewports) {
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
    await assertPhotoOrder(page, '#about', '.split-media', '.split-copy');
    if (viewport.width > 1120) await assertScenicMotion(page);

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
    const requests = [];
    let finishFirstRequest;
    const firstRequestResult = new Promise((resolve) => { finishFirstRequest = resolve; });
    await page.route('https://telegram.bazilic63.ru/booking.php', async (route) => {
      assert.equal(route.request().method(), 'POST');
      requests.push(route.request().postDataJSON());
      const first = requests.length === 1;
      if (first) await firstRequestResult;
      await route.fulfill({
        status: first ? 422 : 202,
        json: first ? { ok: false } : { ok: true, status: 'accepted', requestId: requests[0].requestId },
        headers: { 'access-control-allow-origin': new URL(siteUrl).origin },
      });
    });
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
    await booking.locator('input[name=addon]').first().check();
    await booking.locator('button[type=submit]').click({ noWaitAfter: true });
    const review = page.locator('#bookingSuccess');
    await review.waitFor({ state: 'visible' });
    assert.equal(requests.length, 0, 'Review does not send guest details');
    const href = new URL(await page.locator('#waSendLink').getAttribute('href'));
    assert.equal(href.origin, 'https://wa.me');
    assert.equal(href.pathname, '/79276881500');
    const message = href.searchParams.get('text');
    check(message.includes('Проверка БАЗИЛИК') && message.includes(dates[0]) && message.includes(dates[1]), 'Booking displays and encodes guest data');
    const whatsapp = page.locator('#waSendLink');
    assert.match(await whatsapp.getAttribute('rel'), /\bnoreferrer\b/);
    assert.equal(await review.locator('a[href^="tel:"]').getAttribute('href'), 'tel:+79276881500');
    const send = review.getByRole('button', { name: 'Отправить заявку' });
    assert.equal(await send.evaluate((button) => document.activeElement === button), true);
    await send.click();
    assert.equal(await send.isDisabled(), true);
    await send.evaluate((button) => button.click());
    finishFirstRequest();
    const retry = review.getByRole('button', { name: 'Повторить отправку' });
    await retry.waitFor({ state: 'visible' });
    assert.match(await review.getByRole('status').textContent(), /WhatsApp/);
    assert.equal(requests.length, 1, 'While a submission is pending, another click does not send');
    assert.match(requests[0].requestId, /^[\da-f]{8}-[\da-f]{4}-4[\da-f]{3}-[89ab][\da-f]{3}-[\da-f]{12}$/i);
    assert.deepEqual(requests[0], {
      requestId: requests[0].requestId,
      house: preset,
      checkin: dates[0],
      checkout: dates[1],
      name: 'Проверка БАЗИЛИК',
      phone: '+7 (999) 000-00-00',
      addons: ['Банный чан на дровах'],
    });
    await retry.click();
    await review.getByRole('heading', { name: 'Заявка принята' }).waitFor({ state: 'visible' });
    assert.match(await review.getByRole('status').textContent(), /подтвердит администратор/);
    assert.equal(await retry.isHidden(), true);
    assert.equal(await whatsapp.getAttribute('href'), 'https://wa.me/79276881500');
    assert.deepEqual(requests, [requests[0], requests[0]], 'A retry keeps the same request ID and data');
    assert.equal(await page.evaluate(() => localStorage.length + sessionStorage.length), 0);
    await page.locator('#closeBooking').click();
    await waitForDialog(page, '#bookingDialog', false);
    await assertBookingCleared(page);
    await page.locator('.hero [data-open-booking]').click();
    await booking.waitFor({ state: 'visible' });
    await page.locator('#bookingSuccess').waitFor({ state: 'hidden' });
    await page.keyboard.press('Escape');
    await waitForDialog(page, '#bookingDialog', false);

    if (viewport.width > 1120) {
      await page.goto(siteUrl, { waitUntil: 'domcontentloaded' });
      await assertDuskReplay(page);
    }
    await assertLandings(page, siteUrl);
    assert.deepEqual(errors, [], 'No page errors or failed first-party responses');
    console.log(JSON.stringify({ viewport, response: response.status(), ...initial, status: 'passed' }));
    await context.close();
  }
  if (stagingUrl) {
    for (const viewport of viewports) {
      const context = await browser.newContext({ viewport, locale: 'ru-RU', timezoneId: 'Europe/Samara' });
      const page = await context.newPage();
      const errors = [];
      page.on('pageerror', (error) => errors.push(error.message));
      await assertStaging(page);
      assert.deepEqual(errors, [], 'No staging JavaScript errors');
      console.log(JSON.stringify({ viewport, target: 'staging', status: 'passed' }));
      await context.close();
    }
  }
} finally {
  await browser.close();
}
