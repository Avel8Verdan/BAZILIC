import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'vitest';
import { JSDOM } from 'jsdom';
import { PHOTO_DATA, allGalleryItems } from '../photo-data.js';
import imageVariants from '../assets/responsive/manifest.js';
import { galleryShapeFixture } from './gallery-fixture.js';

let window, document, media, frames, frameId, dialogOpens, now, listeners, cancelledFrames;
const OriginalDate = Date;
const OriginalFormData = FormData;
const scenarios = [];
const html = readFileSync(new URL('../index.html', import.meta.url), 'utf8');

async function initialize() {
  ({ window } = new JSDOM(html, { url: 'https://preview.example/', pretendToBeVisual: true }));
  ({ document } = window);
  now = '2030-01-31T21:15:00Z';
  globalThis.Date = class extends OriginalDate {
    constructor(...args) { super(...(args.length ? args : [now])); }
  };
  Object.assign(globalThis, { document, window, FormData: window.FormData });
  window.scrollY = 41;
  listeners = [];
  const addEventListener = window.addEventListener.bind(window);
  window.addEventListener = (name, callback, options) => {
    listeners.push([name, options]);
    addEventListener(name, callback, options);
  };

  dialogOpens = 0;
  window.HTMLDialogElement.prototype.showModal = function () {
    dialogOpens += 1;
    this.open = true;
  };
  window.HTMLDialogElement.prototype.close = function () {
    this.open = false;
    this.dispatchEvent(new window.Event('close'));
  };
  media = new window.EventTarget();
  media.matches = true;
  window.matchMedia = (query) => {
    assert.equal(query, '(min-width: 1121px) and (prefers-reduced-motion: no-preference)');
    return media;
  };
  frames = new Map();
  frameId = 0;
  window.requestAnimationFrame = (callback) => {
    frameId += 1;
    frames.set(frameId, callback);
    return frameId;
  };
  cancelledFrames = [];
  window.cancelAnimationFrame = (id) => {
    cancelledFrames.push(id);
    return frames.delete(id);
  };
  const captionFallback = document.createElement('figure');
  captionFallback.id = 'captionFallback';
  captionFallback.dataset.lightboxSrc = '/assets/10_pool_luxury_glossy.webp';
  const firstHousePhoto = document.createElement('figure');
  firstHousePhoto.id = 'firstHousePhoto';
  firstHousePhoto.dataset.lightboxSrc = PHOTO_DATA.house2[0].src;
  firstHousePhoto.dataset.lightboxCaption = 'Расширенное описание первой фотографии';
  const firstHouseCaption = document.createElement('figcaption');
  firstHouseCaption.textContent = '  Гостиная  ';
  firstHousePhoto.append(firstHouseCaption);
  document.querySelector('[data-house-slider="house2"]').closest('.house-showcase').append(captionFallback, firstHousePhoto);
  const shortGallery = document.createElement('button');
  shortGallery.dataset.openHouseGallery = 'shortGallery';
  document.body.append(shortGallery);
  await import('../app.js');
  const photo = document.querySelector('[data-house-slider=house3] .slider-main-img');
  assert.equal(photo.style.getPropertyValue('--parallax-y'), '22.00px');
  media.matches = false;
  fire(media, 'change');
  assert.deepEqual(cancelledFrames, []);
}

function scenario(name, run) {
  scenarios.push({ name, run });
}

const el = (selector) => document.querySelector(selector);
const all = (selector) => [...document.querySelectorAll(selector)];
const key = (element, value) => element.dispatchEvent(new window.KeyboardEvent('keydown', { key: value, bubbles: true, cancelable: true }));
const fire = (element, type) => element.dispatchEvent(new window.Event(type, { bubbles: true, cancelable: true }));
const scrollTo = (y) => { window.scrollY = y; fire(window, 'scroll'); };
const lightboxCaption = () => el('#lightboxCaption').textContent;
const closeLightbox = () => el('#lightboxClose').click();
const booking = () => el('#bookingForm');
const bookingElements = () => booking().elements;

function clickOpenBooking(selector = '.hero [data-open-booking]') {
  el(selector).click();
  assert.equal(el('#bookingDialog').open, true);
  assert.equal(booking().hidden, false);
}

function submitBooking() {
  // Authors can dispatch submit programmatically. The handler also validates in this case.
  const event = new window.Event('submit', { bubbles: true, cancelable: true });
  assert.equal(booking().dispatchEvent(event), false);
}

function assertMediaButton(element, caption) {
  assert.equal(element.tabIndex, 0);
  assert.equal(element.getAttribute('role'), 'button');
  assert.equal(element.getAttribute('aria-label'), `Открыть фото: ${caption}`);
}

scenario('header and menu respond to scroll, links, toggle, and Escape', () => {
  const header = el('#siteHeader');
  const burger = el('#burgerBtn');
  const nav = el('#mobileNav');
  assert.equal(header.classList.contains('is-scrolled'), true);
  assert.deepEqual(listeners.filter(([name]) => name === 'scroll' || name === 'resize'), [
    ['scroll', { passive: true }], ['scroll', { passive: true }], ['resize', { passive: true }],
  ]);
  scrollTo(40);
  assert.equal(header.classList.contains('is-scrolled'), false);
  scrollTo(41);
  assert.equal(header.classList.contains('is-scrolled'), true);
  scrollTo(0);
  assert.equal(header.classList.contains('is-scrolled'), false);
  burger.click();
  assert.equal(nav.hidden, false);
  assert.equal(burger.getAttribute('aria-expanded'), 'true');
  key(nav, 'ArrowRight');
  assert.equal(nav.hidden, false);
  el('#mobileNav a[href="#spa"]').click();
  assert.equal(nav.hidden, true);
  assert.equal(burger.getAttribute('aria-expanded'), 'false');
  burger.click();
  burger.click();
  assert.equal(nav.hidden, true);
  burger.click();
  key(nav, 'Escape');
  assert.equal(nav.hidden, true);
  assert.equal(document.activeElement, burger);
  const otherControl = el('.hero [data-open-booking]');
  otherControl.focus();
  key(otherControl, 'Escape');
  assert.equal(document.activeElement, otherControl);
  burger.click();
  el('#mobileNav button[data-open-booking]').click();
  assert.equal(nav.hidden, true);
  assert.equal(el('#bookingDialog').open, true);
  el('#closeBooking').click();
});

scenario('galleries preserve photo order, accessible controls, labels, and filters', () => {
  const waterScenes = new Map([
    ['assets/10_pool_luxury_glossy.webp', 'pool'],
    ['assets/18_pool_sunset.webp', 'pool-sunset'],
  ]);
  for (const [key, photos] of Object.entries({ all: allGalleryItems, ...PHOTO_DATA })) {
    el(`[data-filter=${key}]`).click();
    const figures = all('#galleryGrid figure');
    assert.equal(figures.length, photos.length);
    assert.equal(all('.filter-pill.is-active').length, 1);
    assert.equal(el(`[data-filter=${key}]`).classList.contains('is-active'), true);
    for (const filter of all('.filter-pill')) assert.equal(filter.getAttribute('aria-pressed'), String(filter.dataset.filter === key));
    const shapes = { F: 'is-feature', T: 'is-tall', W: 'is-wide', '.': '' };
    const layout = galleryShapeFixture[photos.length];
    for (const [index, figure] of figures.entries()) {
      const image = figure.querySelector('img');
      const { webp, sourceWidth, sourceHeight } = imageVariants[photos[index].src];
      assert(figure.classList.contains('gallery-item'));
      assert(figure.classList.contains('clickable-media'));
      const shape = shapes[layout[index]];
      assert.equal(figure.className, ['gallery-item', 'clickable-media', shape].filter(Boolean).join(' '));
      assert.equal(image.getAttribute('loading'), 'lazy');
      assert.equal(image.getAttribute('decoding'), 'async');
      assert.equal(image.width, sourceWidth);
      assert.equal(image.height, sourceHeight);
      assert.equal(image.getAttribute('src'), `/${webp[0].path}`);
      assert.equal(image.srcset, webp.filter(({ width }) => width <= 960).map(({ path, width }) => `/${path} ${width}w`).join(', '));
      const wide = shape === 'is-feature' || shape === 'is-wide';
      assert.equal(image.sizes, wide ? '(max-width: 1120px) 100vw, 50vw' : '(max-width: 720px) 100vw, (max-width: 1120px) 50vw, 25vw');
      assert.equal(image.alt, photos[index].caption);
      assert.equal(figure.querySelector('figcaption').textContent, image.alt);
      assert.equal(figure.dataset.waterMotion, waterScenes.get(photos[index].src));
      assertMediaButton(figure, image.alt);
    }
  }
  assert.equal(all('#galleryGrid .is-feature').length > 0, true);
  const galleryItem = el('#galleryGrid figure:last-child');
  key(galleryItem, 'a');
  assert.equal(el('#lightboxDialog').open, false);
  assert.equal(key(galleryItem, ' '), false);
  assert.match(lightboxCaption(), /13 \/ 13/);
  const item = PHOTO_DATA.territory.at(-1);
  assert.equal(el('#lightboxImg').getAttribute('src'), `/${imageVariants[item.src].webp.at(-1).path}`);
  closeLightbox();
  assert.equal(key(galleryItem, 'Enter'), false);
  assert.match(lightboxCaption(), /13 \/ 13/);
  closeLightbox();
});

scenario('lightbox supports carousel wraps, keys, a single photo, and backdrop', () => {
  const lightbox = el('#lightboxDialog');
  const previous = el('#lightboxPrev');
  const next = el('#lightboxNext');
  key(window, 'ArrowLeft');
  el('[data-open-house-gallery=house3]').click();
  assert.equal(lightbox.open, true);
  assert.equal(previous.disabled, false);
  assert.equal(next.disabled, false);
  assert.match(lightboxCaption(), /1 \/ 9/);
  previous.click();
  assert.match(lightboxCaption(), /9 \/ 9/);
  next.click();
  assert.match(lightboxCaption(), /1 \/ 9/);
  key(lightbox, 'ArrowRight');
  assert.match(lightboxCaption(), /2 \/ 9/);
  key(lightbox, 'ArrowLeft');
  assert.match(lightboxCaption(), /1 \/ 9/);
  key(lightbox, 'a');
  assert.match(lightboxCaption(), /1 \/ 9/);
  el('#lightboxImg').click();
  assert.equal(lightbox.open, true);
  const before = dialogOpens;
  el('[data-open-house-gallery=house2]').click();
  assert.equal(dialogOpens, before);
  assert.match(lightboxCaption(), /1 \/ 14/);
  lightbox.click();
  assert.equal(lightbox.open, false);
  const previousCaption = lightboxCaption();
  key(window, 'ArrowRight');
  assert.equal(lightboxCaption(), previousCaption);
  el('.spa-media').click();
  assert.equal(previous.disabled, true);
  assert.equal(next.disabled, true);
  assert.match(lightboxCaption(), /1 \/ 1/);
  assert.match(el('#lightboxImg').src, /10_pool_luxury_glossy/);
  closeLightbox();
  assert.equal(lightbox.open, false);
  PHOTO_DATA.shortGallery = PHOTO_DATA.house2.slice(0, 2);
  try {
    el('[data-open-house-gallery=shortGallery]').click();
    assert.equal(previous.disabled, false);
    assert.equal(next.disabled, false);
    assert.match(lightboxCaption(), /1 \/ 2/);
    closeLightbox();
  } finally {
    delete PHOTO_DATA.shortGallery;
  }
});

scenario('both house sliders and strip photos open the corresponding photo collection', () => {
  for (const [key, size, motion] of [['house2', 14, 'in'], ['house3', 9, 'rise']]) {
    const prefix = `[data-house-slider=${key}]`;
    const current = el(`${prefix} img`);
    const counter = el(`${prefix} .slider-counter`);
    assertMediaButton(current, current.alt);
    el(`${prefix} [data-dir="-1"]`).click();
    assert.equal(current.alt, PHOTO_DATA[key].at(-1).caption);
    assert.equal(current.hasAttribute('data-photo-motion'), false);
    assert.equal(current.sizes, '(max-width: 1120px) 100vw, 56vw');
    const variants = imageVariants[PHOTO_DATA[key].at(-1).src].webp;
    assert.match(current.srcset, new RegExp(` ${variants.at(-1).width}w$`));
    assertMediaButton(current, current.alt);
    assert.equal(counter.textContent, `${size} / ${size}`);
    current.click();
    assert.equal(lightboxCaption(), `${current.alt} (${size} / ${size})`);
    closeLightbox();
    el(`${prefix} [data-dir="1"]`).click();
    assert.equal(current.alt, PHOTO_DATA[key][0].caption);
    assert.equal(current.dataset.photoMotion, motion);
    assert.equal(counter.textContent, `1 / ${size}`);
  }
  const strip = el('.strip-card[data-lightbox-src*="04_house2_bedroom"]');
  assertMediaButton(strip, strip.querySelector('figcaption').textContent.trim());
  strip.click();
  assert.equal(lightboxCaption(), `${PHOTO_DATA.house2[1].caption} (2 / 14)`);
  closeLightbox();
  el('#captionFallback').click();
  assert.equal(lightboxCaption(), 'БАЗИЛИК (1 / 1)');
  closeLightbox();
  const firstHousePhoto = el('#firstHousePhoto');
  assertMediaButton(firstHousePhoto, 'Гостиная');
  firstHousePhoto.click();
  assert.equal(lightboxCaption(), `${PHOTO_DATA.house2[0].caption} (1 / 14)`);
  closeLightbox();
});

scenario('parallax coalesces frames, clamps offsets, and stops when reduced motion takes precedence', () => {
  const slider = el('[data-house-slider=house3]');
  const image = slider.querySelector('img');
  const offset = () => image.style.getPropertyValue('--parallax-y');
  const flush = () => {
    const callbacks = [...frames.values()];
    frames.clear();
    for (const callback of callbacks) callback();
  };
  const switchMotion = (matches) => { media.matches = matches; fire(media, 'change'); };
  assert.equal(offset(), '');
  fire(window, 'scroll');
  assert.equal(frames.size, 0);
  window.innerHeight = 1000;
  slider.getBoundingClientRect = () => ({ top: 600, height: 200 });
  switchMotion(true);
  assert.equal(offset(), '-7.33px');
  fire(window, 'resize');
  fire(window, 'scroll');
  assert.equal(frames.size, 1);
  slider.getBoundingClientRect = () => ({ top: -1500, height: 200 });
  flush();
  assert.equal(offset(), '22.00px');
  fire(window, 'scroll');
  slider.getBoundingClientRect = () => ({ top: 1500, height: 200 });
  flush();
  assert.equal(offset(), '-22.00px');
  fire(window, 'scroll');
  assert.equal(frames.size, 1);
  switchMotion(false);
  assert.equal(frames.size, 0);
  assert.equal(offset(), '');
  assert.deepEqual(cancelledFrames, [3]);
});

scenario('booking opens fresh with Samara dates, the correct property and no selected add-on', () => {
  const preset = el('[data-open-booking]:not([data-open-booking=""])').dataset.openBooking;
  const { house, checkin, checkout, guestName, phone } = bookingElements();
  // Browsers can restore form values before the visitor opens the dialog.
  guestName.value = 'Заполнено браузером';
  phone.value = '+7 (999) 000-00-00';
  el('[name=addon]').checked = true;
  assert.equal(el('#bookingForm button[type=submit]').disabled, false);
  clickOpenBooking('[data-open-booking]:not([data-open-booking=""])');
  assert.equal(house.value, preset);
  assert.equal(checkin.min, '2030-02-01');
  assert.equal(checkin.value, '2030-02-02');
  assert.equal(checkout.value, '2030-02-04');
  assert.equal(checkout.min, '2030-02-03');
  assert.equal(guestName.value, '');
  assert.equal(phone.value, '');
  assert.equal(all('[name=addon]:checked').length, 0);
  guestName.value = 'Предыдущий гость';
  phone.value = '+7 (999) 000-00-00';
  guestName.setCustomValidity('Ошибка предыдущего ввода');
  phone.setCustomValidity('Ошибка предыдущего ввода');
  el('#bookingDialog h2').click();
  assert.equal(el('#bookingDialog').open, true);
  el('#bookingDialog').click();
  assert.equal(el('#bookingDialog').open, false);
  assert.equal(guestName.value, '');
  assert.equal(phone.value, '');
  assert.equal(guestName.validity.customError, false);
  assert.equal(phone.validity.customError, false);
  clickOpenBooking();
  assert.equal(house.value, [...house.options].find(option => option.defaultSelected).value);
  assert.equal(guestName.value, '');
  assert.equal(guestName.validity.customError, false);
  assert.equal(phone.validity.customError, false);
  el('#closeBooking').click();
});

scenario('booking rejects invalid dates, names and phones and does not create a handoff', () => {
  clickOpenBooking();
  const { checkin, checkout, guestName, phone } = bookingElements();
  guestName.value = '  ';
  phone.value = ' 123x4567 ';
  checkin.value = '2030-02-04';
  fire(checkin, 'input');
  assert.equal(checkout.min, '2030-02-05');
  assert.equal(checkout.checkValidity(), false);
  submitBooking();
  assert.equal(guestName.validationMessage, 'Введите имя.');
  assert.equal(phone.validationMessage, 'Введите номер телефона из 7–15 цифр.');
  assert.equal(el('#bookingSuccess').hidden, true);
  assert.equal(el('#waSendLink').hasAttribute('href'), false);
  guestName.value = 'Тест';
  phone.value = '1234567';
  fire(guestName, 'input');
  fire(phone, 'input');
  assert.equal(guestName.validationMessage, '');
  assert.equal(phone.validationMessage, '');
  checkin.value = '2030-01-31';
  checkout.value = '2030-02-05';
  fire(checkin, 'input');
  assert.equal(checkin.checkValidity(), false);
  assert.equal(checkout.min, '2030-02-02');
  submitBooking();
  assert.equal(el('#bookingSuccess').hidden, true);
  now = '2030-02-05T00:00:00Z';
  checkin.value = '2030-02-04';
  submitBooking();
  assert.equal(checkin.min, '2030-02-05');
  assert.equal(el('#bookingSuccess').hidden, true);
  now = '2030-01-31T21:15:00Z';
  el('#closeBooking').click();
});

scenario('booking encodes a handoff only after validation and clears it on close', () => {
  for (const addons of [[], ['Банный чан на дровах', 'Отчётные документы']]) {
    clickOpenBooking();
    const { house, checkin, checkout, guestName, phone } = bookingElements();
    guestName.value = '  Тест +&  ';
    phone.value = ' +7 (999) 000-00-00 ';
    for (const checkbox of all('[name=addon]')) checkbox.checked = addons.includes(checkbox.value);
    const expectedSummary = `${house.value} · Даты: ${checkin.value} — ${checkout.value}${addons.length ? ` · Дополнительно: ${addons.join(', ')}` : ''}.`;
    let review;
    booking().addEventListener('booking:review', (event) => { review = event.detail; }, { once: true });
    submitBooking();
    assert.deepEqual(review, {
      details: { house: house.value, checkin: checkin.value, checkout: checkout.value, name: 'Тест +&', phone: '+7 (999) 000-00-00', addons },
      summary: expectedSummary,
    });
    const link = el('#waSendLink');
    assert.equal(document.activeElement, link);
    assert.equal(booking().hidden, true);
    assert.equal(el('#bookingSuccess').hidden, false);
    const url = new URL(link.href);
    assert.equal(url.origin, 'https://wa.me');
    assert.equal(url.pathname, '/79276881500');
    assert.equal(url.searchParams.get('text'), [
      'Здравствуйте! Хочу забронировать отдых в «БАЗИЛИК»:',
      `• Вариант: ${house.value}`,
      `• Даты: ${checkin.value} — ${checkout.value}`,
      ...(addons.length ? [`• Дополнительно: ${addons.join(', ')}`] : []),
      '• Гость: Тест +& (+7 (999) 000-00-00)',
    ].join('\n'));
    assert.equal(el('#bookingSummaryText').textContent, `${expectedSummary} Нажмите кнопку ниже, чтобы отправить готовую заявку напрямую администратору.`);
    el('#closeBooking').click();
    assert.equal(link.hasAttribute('href'), false);
    assert.equal(el('#bookingSummaryText').textContent, '');
    assert.equal(guestName.value, '');
    assert.equal(phone.value, '');
    assert.equal(all('[name=addon]:checked').length, 0);
  }
});

// The entry module and the DOM scenarios share one browser session. Keep the
// dynamic import in the test so the mutation runner records initialization.
test('booking, navigation, galleries, keyboard controls, media and parallax', async () => {
  try {
    await initialize();
    for (const { name, run } of scenarios) {
      try {
        run();
      } catch (error) {
        throw new Error(name, { cause: error });
      }
    }
  } finally {
    globalThis.Date = OriginalDate;
    globalThis.FormData = OriginalFormData;
    delete globalThis.window;
    delete globalThis.document;
    window?.close();
  }
});
