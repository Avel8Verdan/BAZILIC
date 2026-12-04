import { PHOTO_DATA, allGalleryItems } from './photo-data.js';
import { galleryPreviewSizes, planGalleryShapes } from './gallery-layout.js';
import { addNights, bookingMessage, samaraDate, validGuestPhone } from './booking.js';
import imageVariants from './assets/responsive/manifest.js';

const siteHeader = document.getElementById('siteHeader');
const burgerBtn = document.getElementById('burgerBtn');
const mobileNav = document.getElementById('mobileNav');

function updateHeader() {
  siteHeader.classList.toggle('is-scrolled', window.scrollY > 40);
}

function setMenuOpen(open) {
  mobileNav.hidden = !open;
  burgerBtn.setAttribute('aria-expanded', String(open));
}

updateHeader();
window.addEventListener('scroll', updateHeader, { passive: true });
burgerBtn.addEventListener('click', () => setMenuOpen(mobileNav.hidden));
mobileNav.querySelectorAll('a, button').forEach((item) => {
  item.addEventListener('click', () => setMenuOpen(false));
});

function wireMediaTrigger(element, label, action) {
  element.tabIndex = 0;
  element.setAttribute('role', 'button');
  element.setAttribute('aria-label', label);
  element.addEventListener('click', action);
  element.addEventListener('keydown', (event) => {
    if (event.key === 'Enter' || event.key === ' ') {
      event.preventDefault();
      action();
    }
  });
}

function wrapIndex(index, direction, length) {
  return (index + direction + length) % length;
}

function assignPhoto(image, item, sizes, maxWidth = Infinity) {
  const { webp, sourceWidth, sourceHeight } = imageVariants[item.src];
  image.alt = item.caption;
  image.width = sourceWidth;
  image.height = sourceHeight;
  if (sizes) {
    image.sizes = sizes;
    image.srcset = webp.filter(({ width }) => width <= maxWidth).map(({ path, width }) => `/${path} ${width}w`).join(', ');
    image.src = `/${webp[0].path}`;
  } else {
    image.src = `/${webp.at(-1).path}`;
  }
}

const lightboxDialog = document.getElementById('lightboxDialog');
const lightboxImage = document.getElementById('lightboxImg');
const lightboxCaption = document.getElementById('lightboxCaption');
const lightboxPrevious = document.getElementById('lightboxPrev');
const lightboxNext = document.getElementById('lightboxNext');
let lightboxItems;
let lightboxIndex;

function renderLightbox() {
  assignPhoto(lightboxImage, lightboxItems[lightboxIndex]);
  lightboxCaption.textContent = `${lightboxImage.alt} (${lightboxIndex + 1} / ${lightboxItems.length})`;
}

function openLightbox(items, index) {
  lightboxItems = items;
  lightboxIndex = index;
  lightboxPrevious.disabled = items.length < 2;
  lightboxNext.disabled = lightboxPrevious.disabled;
  renderLightbox();
  if (!lightboxDialog.open) lightboxDialog.showModal();
}

function moveLightbox(direction) {
  lightboxIndex = wrapIndex(lightboxIndex, direction, lightboxItems.length);
  renderLightbox();
}

function closeOnBackdrop(dialog) {
  dialog.addEventListener('click', (event) => {
    if (event.target === dialog) dialog.close();
  });
}

document.getElementById('lightboxClose').addEventListener('click', () => lightboxDialog.close());
lightboxPrevious.addEventListener('click', () => moveLightbox(-1));
lightboxNext.addEventListener('click', () => moveLightbox(1));
closeOnBackdrop(lightboxDialog);

window.addEventListener('keydown', (event) => {
  if (lightboxDialog.open) {
    if (event.key === 'ArrowLeft') moveLightbox(-1);
    if (event.key === 'ArrowRight') moveLightbox(1);
  }
  if (!mobileNav.hidden && event.key === 'Escape') {
    setMenuOpen(false);
    burgerBtn.focus();
  }
});

document.querySelectorAll('[data-house-slider]').forEach((slider) => {
  const slides = PHOTO_DATA[slider.dataset.houseSlider];
  const image = slider.querySelector('.slider-main-img');
  const counter = slider.querySelector('.slider-counter');
  const photoMotion = image.dataset.photoMotion;
  let index = 0;

  wireMediaTrigger(image, `Открыть фото: ${image.alt}`, () => openLightbox(slides, index));
  slider.querySelectorAll('.slider-arrow').forEach((button) => {
    button.addEventListener('click', () => {
      index = wrapIndex(index, Number(button.dataset.dir), slides.length);
      assignPhoto(image, slides[index], '(max-width: 1120px) 100vw, 56vw');
      if (photoMotion && index === 0) image.dataset.photoMotion = photoMotion;
      else delete image.dataset.photoMotion;
      image.setAttribute('aria-label', `Открыть фото: ${image.alt}`);
      counter.textContent = `${index + 1} / ${slides.length}`;
    });
  });
});

const largeHouseSlider = document.querySelector('[data-house-slider="house3"]');
const largeHouseImage = largeHouseSlider.querySelector('.slider-main-img');
const parallaxMedia = window.matchMedia('(min-width: 1121px) and (prefers-reduced-motion: no-preference)');
let parallaxFrame;

function renderParallax() {
  parallaxFrame = undefined;
  if (!parallaxMedia.matches) {
    largeHouseImage.style.removeProperty('--parallax-y');
    return;
  }
  const { top, height } = largeHouseSlider.getBoundingClientRect();
  const viewport = window.innerHeight;
  const progress = (top + (height - viewport) / 2) / ((height + viewport) / 2);
  const clamped = Math.max(-1, Math.min(1, progress));
  largeHouseImage.style.setProperty('--parallax-y', `${(-clamped * 22).toFixed(2)}px`);
}

function scheduleParallax() {
  if (parallaxMedia.matches) parallaxFrame ??= window.requestAnimationFrame(renderParallax);
}

window.addEventListener('scroll', scheduleParallax, { passive: true });
window.addEventListener('resize', scheduleParallax, { passive: true });
parallaxMedia.addEventListener('change', () => {
  if (parallaxFrame !== undefined) window.cancelAnimationFrame(parallaxFrame);
  renderParallax();
});
renderParallax();

document.querySelectorAll('[data-lightbox-src]').forEach((element) => {
  const src = element.dataset.lightboxSrc.replace(/^\//, '');
  const caption = element.dataset.lightboxCaption || 'БАЗИЛИК';
  const visibleCaption = element.querySelector('figcaption')?.textContent.trim();
  const slider = element.closest('.house-showcase')?.querySelector('[data-house-slider]');
  const housePhotos = slider && PHOTO_DATA[slider.dataset.houseSlider];
  const index = housePhotos ? housePhotos.findIndex((item) => item.src === src) : -1;
  wireMediaTrigger(element, `Открыть фото: ${visibleCaption || caption}`, () => {
    if (index >= 0) openLightbox(housePhotos, index);
    else openLightbox([{ src, caption }], 0);
  });
});

document.querySelectorAll('[data-open-house-gallery]').forEach((button) => {
  button.addEventListener('click', () => openLightbox(PHOTO_DATA[button.dataset.openHouseGallery], 0));
});

const galleryGrid = document.getElementById('galleryGrid');
const filters = document.querySelectorAll('.filter-pill');

function renderGallery(filter) {
  const items = filter === 'all' ? allGalleryItems : PHOTO_DATA[filter];
  const shapes = planGalleryShapes(items.length);
  const cards = items.map((item, index) => {
    const figure = document.createElement('figure');
    const image = document.createElement('img');
    const caption = document.createElement('figcaption');
    figure.className = 'gallery-item clickable-media';
    if (item.src === 'assets/10_pool_luxury_glossy.webp') figure.dataset.waterMotion = 'pool';
    if (item.src === 'assets/18_pool_sunset.webp') figure.dataset.waterMotion = 'pool-sunset';
    if (shapes[index]) figure.classList.add(shapes[index]);
    image.setAttribute('loading', 'lazy');
    image.setAttribute('decoding', 'async');
    assignPhoto(image, item, galleryPreviewSizes(shapes[index]), 960);
    caption.textContent = item.caption;
    figure.append(image, caption);
    wireMediaTrigger(figure, `Открыть фото: ${item.caption}`, () => openLightbox(items, index));
    return figure;
  });
  galleryGrid.replaceChildren(...cards);
  filters.forEach((button) => {
    const active = button.dataset.filter === filter;
    button.classList.toggle('is-active', active);
    button.setAttribute('aria-pressed', String(active));
  });
}

filters.forEach((button) => {
  button.addEventListener('click', () => renderGallery(button.dataset.filter));
});
renderGallery('all');

const bookingDialog = document.getElementById('bookingDialog');
const bookingForm = document.getElementById('bookingForm');
const bookingSuccess = document.getElementById('bookingSuccess');
const bookingSummary = document.getElementById('bookingSummaryText');
const whatsappLink = document.getElementById('waSendLink');
const { house, checkin, checkout, guestName, phone } = bookingForm.elements;
const defaultHouse = house.value;

function updateBookingConstraints() {
  const today = samaraDate();
  checkin.min = today;
  // Stryker disable next-line EqualityOperator: > and >= select the same date when both dates match.
  checkout.min = addNights(checkin.value >= today ? checkin.value : today, 1);
}

function startBooking(preset) {
  bookingForm.reset();
  const today = samaraDate();
  house.value = preset || defaultHouse;
  checkin.value = addNights(today, 1);
  checkout.value = addNights(today, 3);
  updateBookingConstraints();
  guestName.setCustomValidity('');
  phone.setCustomValidity('');
  bookingForm.hidden = false;
  bookingSuccess.hidden = true;
  bookingDialog.showModal();
}

document.querySelectorAll('[data-open-booking]').forEach((button) => {
  button.addEventListener('click', () => startBooking(button.dataset.openBooking));
});
document.getElementById('closeBooking').addEventListener('click', () => bookingDialog.close());
closeOnBackdrop(bookingDialog);
bookingDialog.addEventListener('close', () => {
  bookingForm.reset();
  guestName.setCustomValidity('');
  phone.setCustomValidity('');
  whatsappLink.removeAttribute('href');
  bookingSummary.textContent = '';
});
checkin.addEventListener('input', updateBookingConstraints);
guestName.addEventListener('input', () => guestName.setCustomValidity(''));
phone.addEventListener('input', () => phone.setCustomValidity(''));

bookingForm.addEventListener('submit', (event) => {
  event.preventDefault();
  updateBookingConstraints();
  const name = guestName.value.trim();
  const telephone = phone.value.trim();
  guestName.setCustomValidity(name ? '' : 'Введите имя.');
  phone.setCustomValidity(validGuestPhone(telephone) ? '' : 'Введите номер телефона из 7–15 цифр.');
  if (!bookingForm.reportValidity()) return;

  const addons = new FormData(bookingForm).getAll('addon');
  const details = { house: house.value, checkin: checkin.value, checkout: checkout.value, name, phone: telephone, addons };
  const summary = `${details.house} · Даты: ${details.checkin} — ${details.checkout}${addons.length ? ` · Дополнительно: ${addons.join(', ')}` : ''}.`;
  const message = bookingMessage(details);
  bookingSummary.textContent = `${summary} Нажмите кнопку ниже, чтобы отправить готовую заявку напрямую администратору.`;
  whatsappLink.href = `https://wa.me/79276881500?text=${encodeURIComponent(message)}`;
  bookingForm.hidden = true;
  bookingSuccess.hidden = false;
  whatsappLink.focus();
  bookingForm.dispatchEvent(new window.CustomEvent('booking:review', { detail: { details, summary } }));
});
bookingForm.querySelector('button[type="submit"]').disabled = false;
