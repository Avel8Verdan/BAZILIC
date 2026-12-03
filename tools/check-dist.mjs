import { strict as assert } from 'node:assert';
import { readFile, readdir, stat } from 'node:fs/promises';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { JSDOM } from 'jsdom';
import photoVariants from '../assets/responsive/manifest.js';
import { PHOTO_DATA } from '../photo-data.js';

const dist = fileURLToPath(new URL('../dist/', import.meta.url));
const origin = new URL(process.argv[2] ?? 'https://bazilic63.ru');
const files = await readdir(dist, { recursive: true });
const htmlFiles = files.filter((file) => file.endsWith('.html')).sort();
const pages = new Map();
const titles = new Set();
const descriptions = new Set();
const indexable = [];

for (const file of htmlFiles) {
  const path = '/' + file.replace(/(^|\/)index\.html$/, '$1');
  const html = await readFile(join(dist, file), 'utf8');
  const { document } = new JSDOM(html).window;
  pages.set(path, document);
  assert.equal(document.documentElement.lang, 'ru', file);
  assert.equal(document.querySelectorAll('h1').length, 1, file);
  assert.ok(!html.includes('figma.site') && !html.includes('fonts.googleapis.com'), file);
  assert.ok(!document.querySelector('[style], [onclick]'), `${file}: inline code`);
  if (file === '404.html') {
    assert.match(document.querySelector('meta[name="robots"]')?.content ?? '', /noindex/);
    continue;
  }
  assert.equal(document.querySelectorAll('title').length, 1, file);
  assert.ok(document.title.trim() && !titles.has(document.title), `${file}: title`);
  titles.add(document.title);
  const description = document.querySelectorAll('meta[name="description"]');
  assert.equal(description.length, 1, file);
  assert.ok(description[0].content.trim() && !descriptions.has(description[0].content), `${file}: description`);
  descriptions.add(description[0].content);
  const canonical = document.querySelectorAll('link[rel="canonical"]');
  assert.equal(canonical.length, 1, file);
  assert.equal(canonical[0].getAttribute('href'), new URL(path, origin).href);
  assert.ok(!/noindex/i.test(document.querySelector('meta[name="robots"]')?.content ?? ''), file);
  for (const property of ['og:url', 'og:title', 'og:description', 'og:image']) {
    assert.equal(document.querySelectorAll(`meta[property="${property}"]`).length, 1, `${file}: ${property}`);
  }
  assert.equal(document.querySelector('meta[property="og:url"]').content, canonical[0].getAttribute('href'));
  const data = [...document.querySelectorAll('script[type="application/ld+json"]')];
  assert.ok(data.length, `${file}: JSON-LD`);
  for (const node of data) assert.equal(JSON.parse(node.textContent)['@context'], 'https://schema.org');
  indexable.push(canonical[0].getAttribute('href'));
}

async function checkLocal(value, pagePath, source) {
  if (!value || /^(tel:|mailto:)/i.test(value)) return;
  const url = new URL(value, new URL(pagePath, origin));
  if (url.origin !== origin.origin) {
    assert.equal(url.protocol, 'https:', `${source} → ${value}`);
    return;
  }
  const page = pages.get(url.pathname);
  if (page) {
    if (url.hash) assert.ok(page.getElementById(decodeURIComponent(url.hash.slice(1))), `${source} → ${value}`);
    return;
  }
  const target = await stat(join(dist, decodeURIComponent(url.pathname))).catch(() => null);
  assert.ok(target?.isFile(), `${source} → ${value}`);
  if (/\.(?:css|js|avif|webp|png|jpe?g|woff2|svg)$/.test(url.pathname) && value.startsWith('/')) {
    assert.match(url.searchParams.get('v') ?? '', /^[a-f0-9]{16}$/, `${source} → ${value}: asset version`);
  }
}

for (const [path, document] of pages) {
  const ids = [...document.querySelectorAll('[id]')].map((element) => element.id);
  assert.equal(new Set(ids).size, ids.length, `${path}: duplicate IDs`);
  for (const element of document.querySelectorAll('[href], [src], [srcset], meta[property="og:image"]')) {
    for (const attribute of ['href', 'src', 'content']) {
      await checkLocal(element.getAttribute(attribute), path, `${path} ${element.tagName}[${attribute}]`);
    }
    const srcset = element.getAttribute('srcset');
    if (srcset) {
      for (const src of srcset.split(',')) await checkLocal(src.trim().split(/\s+/)[0], path, `${path} srcset`);
    }
  }
  for (const image of document.images) {
    assert.ok(image.hasAttribute('alt'), `${path}: missing alt`);
    if (image.hasAttribute('src')) {
      assert.ok(image.getAttribute('width') && image.getAttribute('height'), `${path}: missing image size`);
    }
  }
}

const activeKeys = new Set(Object.values(PHOTO_DATA).flat().map((item) => item.src));
for (const key of activeKeys) assert.ok(photoVariants[key]?.webp.length, `Missing variants: ${key}`);
let mediaFiles = 0;
for (const { webp, avif } of Object.values(photoVariants)) {
  for (const variant of [...webp, ...avif]) {
    mediaFiles++;
    assert.equal((await stat(join(dist, variant.path))).size, variant.bytes, variant.path);
  }
}

const hero = pages.get('/').querySelector('.hero');
const heroPhoto = hero.querySelector('.hero-bg');
const heroShadows = hero.querySelector('canvas.hero-shadows');
const heroLights = hero.querySelector('canvas.hero-lights');
for (const layer of [heroLights, heroShadows]) {
  assert.ok(layer, 'Missing hero lighting layer');
  assert.equal(layer.width, heroPhoto.width);
  assert.equal(layer.height, heroPhoto.height);
}
assert.equal(heroPhoto.closest('.hero-scene').dataset.phase, 'day');
const replayControls = hero.querySelectorAll('[data-hero-replay]');
assert.equal(replayControls.length, 1, 'The star must be the only replay control');
const [replay] = replayControls;
assert.ok(replay.matches('button.hero-evening-star:disabled'), 'The star must start disabled');
assert.ok(replay.getAttribute('aria-label') && !replay.textContent.trim(), 'The star needs an accessible label only');
assert.ok(!hero.querySelector('video, .hero-scrim'), 'Hero must use the still photo with localized shadows');
const waterPhotos = [...pages.get('/').querySelectorAll('[data-water-motion]')];
assert.deepEqual(waterPhotos.map((figure) => figure.dataset.waterMotion).sort(), ['lake', 'pool']);
for (const figure of waterPhotos) {
  const photo = figure.querySelector('img');
  const surface = figure.querySelector('canvas.water-motion[aria-hidden="true"]');
  assert.ok(surface, 'Missing decorative water layer');
  assert.equal(surface.width, photo.width);
  assert.equal(surface.height, photo.height);
}

const robots = await readFile(join(dist, 'robots.txt'), 'utf8');
assert.doesNotMatch(robots, /^Disallow:\s*\/\s*$/m);
assert.ok(robots.includes(`Sitemap: ${new URL('/sitemap.xml', origin).href}`));
const xml = await readFile(join(dist, 'sitemap.xml'), 'utf8');
const { document: sitemap } = new JSDOM(xml, { contentType: 'application/xml' }).window;
assert.equal(sitemap.documentElement.namespaceURI, 'http://www.sitemaps.org/schemas/sitemap/0.9');
assert.deepEqual([...sitemap.getElementsByTagName('loc')].map((node) => node.textContent).sort(), indexable.sort());
assert.ok(!files.some((file) => /(^|\/)(?:\.figma|\.git|node_modules|test|reports|\.DS_Store)(\/|$)|\.map$|\.mp4$/.test(file)));
console.log(`Проверено: ${indexable.length} страниц для индексации, 404, sitemap, robots, ссылки и ${mediaFiles} вариантов для ${Object.keys(photoVariants).length} фотографий.`);
