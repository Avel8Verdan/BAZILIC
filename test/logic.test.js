import assert from 'node:assert/strict';
import { test } from 'vitest';
import { galleryShapeFixture } from './gallery-fixture.js';

test('Samara calendar date advances at 20:00 UTC, including during year rollover', async () => {
  const DateTimeFormat = Intl.DateTimeFormat;
  const zones = [];
  Intl.DateTimeFormat = function (locale, options) {
    zones.push(options.timeZone);
    return new DateTimeFormat(locale, options);
  };
  const { addNights, samaraDate } = await import('../booking.js').finally(() => {
    Intl.DateTimeFormat = DateTimeFormat;
  });
  assert.deepEqual(zones, ['Europe/Samara']);
  assert.equal(samaraDate(new Date('2030-12-31T19:59:59Z')), '2030-12-31');
  assert.equal(samaraDate(new Date('2030-12-31T20:00:00Z')), '2031-01-01');
  assert.equal(addNights('2028-02-28', 1), '2028-02-29');
  assert.equal(addNights('2028-02-28', 2), '2028-03-01');
  assert.equal(addNights('2030-12-31', 1), '2031-01-01');
});

test('phone accepts only 7 to 15 digits with usual punctuation and an optional plus', async () => {
  const { validGuestPhone } = await import('../booking.js');
  for (const number of ['1234567', '+123456789012345', '+7 (999) 123-45-67', '8 927 000 00 00']) {
    assert.equal(validGuestPhone(number), true, number);
  }
  for (const number of ['', '123456', '1234567890123456', '1234567x', '++1234567', '123+4567']) {
    assert.equal(validGuestPhone(number), false, number);
  }
});

test('gallery preserves composition and chooses sizes for wide and regular tiles', async () => {
  const { galleryPreviewSizes, planGalleryShapes } = await import('../gallery-layout.js');
  for (const shape of ['is-feature', 'is-wide']) {
    assert.equal(galleryPreviewSizes(shape), '(max-width: 1120px) 100vw, 50vw');
  }
  for (const shape of ['is-tall', '']) {
    assert.equal(galleryPreviewSizes(shape), '(max-width: 720px) 100vw, (max-width: 1120px) 50vw, 25vw');
  }
  const letters = new Map([['is-feature', 'F'], ['is-tall', 'T'], ['is-wide', 'W'], ['', '.']]);
  for (const [length, expectedLayout] of galleryShapeFixture.entries()) {
    const actual = planGalleryShapes(length);
    assert.equal(actual.length, length);
    assert.equal(actual.map((shape) => letters.get(shape)).join(''), expectedLayout, `${length} photos`);
  }
});
