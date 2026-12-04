import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { readdir, readFile } from 'node:fs/promises';
import { JSDOM } from 'jsdom';

const production = new URL('../dist/', import.meta.url);
const staging = new URL('../dist-staging/', import.meta.url);
const canonicalOrigin = 'https://bazilic63.ru';
const pages = {
  'index.html': '/',
  'doma/index.html': '/doma/',
  'doma/35-m2/index.html': '/doma/35-m2/',
  'doma/75-m2/index.html': '/doma/75-m2/',
  'basseyn-i-banya/index.html': '/basseyn-i-banya/',
  'kak-dobratsya/index.html': '/kak-dobratsya/',
  '404.html': null,
};

const read = (root, path) => readFile(new URL(path, root), 'utf8');

async function assertAssetVersions(document, root, versions) {
  for (const element of document.querySelectorAll('script[src], link[rel=stylesheet], img[src], source[srcset]')) {
    const urls = [element.src || element.href, ...(element.srcset ?? '').split(',').map((entry) => entry.trim().split(/\s+/)[0])].filter(Boolean);
    for (const url of urls) {
      const { pathname, searchParams } = new URL(url, canonicalOrigin);
      const version = searchParams.get('v');
      assert.match(version ?? '', /^[a-f0-9]{16}$/, url);
      if (!/\.(?:css|js)$/.test(pathname)) {
        if (!versions.has(pathname)) {
          const bytes = await readFile(new URL(pathname.slice(1), root));
          versions.set(pathname, createHash('sha256').update(bytes).digest('hex').slice(0, 16));
        }
        assert.equal(version, versions.get(pathname), pathname);
      }
    }
  }
}

async function assertHeaders(root, stage) {
  const headers = await read(root, '.htaccess');
  for (const directive of ["default-src 'none'", "frame-ancestors 'none'", "form-action 'none'", "object-src 'none'"]) {
    assert.ok(headers.includes(directive), directive);
  }
  assert.equal(headers.match(/\bconnect-src ([^;]+);/)?.[1], stage ? "'self'" : 'https://telegram.bazilic63.ru/booking.php', 'Outbound request policy');
  assert.match(headers, /Referrer-Policy "strict-origin-when-cross-origin"/);
  if (stage) {
    assert.match(headers, /X-Robots-Tag "noindex, nofollow"/);
    assert.match(await read(root, 'robots.txt'), /^Disallow:\s*\/\s*$/m);
  } else {
    assert.doesNotMatch(headers, /X-Robots-Tag[^\n]*noindex/i);
    assert.match(await read(root, 'robots.txt'), /^Sitemap: https:\/\/bazilic63\.ru\/sitemap\.xml$/m);
  }
}

async function assertPage(root, file, path, stage, versions) {
  const { window } = new JSDOM(await read(root, file));
  try {
    const { document } = window;
    const robots = [...document.querySelectorAll('meta[name=robots]')].map((tag) => tag.content);
    if (stage) assert.deepEqual(robots, ['noindex, nofollow'], file);
    else if (!path) assert.deepEqual(robots, ['noindex, follow'], file);
    else assert.ok(!robots.some((value) => /noindex/i.test(value)), file);
    await assertAssetVersions(document, root, versions);
    if (!path) return;

    assert.equal(document.querySelector('link[rel=canonical]')?.href, `${canonicalOrigin}${path}`);
    const graph = JSON.parse(document.querySelector('script[type="application/ld+json"]').textContent)['@graph'];
    assert.equal(graph.find((node) => node['@type'] === 'WebPage')?.url, `${canonicalOrigin}${path}`);
    if (path === '/') {
      assert.equal(document.querySelector('#about').firstElementChild.classList.contains('split-media'), true);
      const houses = [...document.querySelectorAll('.house-showcase .chip:first-child')].map((chip) => chip.textContent.trim());
      assert.deepEqual(houses, ['75 м²', '35 м²']);
      assert.equal(document.querySelector('#bookingForm').method, 'post');
      assert.ok(document.querySelector('#waSendLink').relList.contains('noreferrer'));
      assert.equal(document.querySelector('#bookingForm button[type=submit]').disabled, true, 'Client enables safe submission after initialization');
      assert.equal(Boolean(document.querySelector('script[src^="/booking-submit.js"]')), !stage);
      assert.ok(document.querySelector('#contacts a[href="https://t.me/Bazismrbot?start=site"]'));
      assert.ok(document.querySelector('#contacts a[href="https://t.me/+79276881500"]'));
    } else {
      assert.equal(document.querySelector('.landing-hero').firstElementChild.classList.contains('landing-media'), true);
      const trail = graph.find((node) => node['@type'] === 'BreadcrumbList').itemListElement;
      assert.equal(trail[0].item, `${canonicalOrigin}/`);
      assert.equal(trail.at(-1).item, `${canonicalOrigin}${path}`);
      const house = { '/doma/35-m2/': [35, 4], '/doma/75-m2/': [75, 6] }[path];
      if (house) {
        const accommodation = graph.find((node) => node['@type'] === 'Accommodation');
        assert.deepEqual([accommodation?.floorSize?.value, accommodation?.occupancy?.maxValue], house);
        assert.equal(trail[1].item, `${canonicalOrigin}/doma/`);
      }
    }
    for (const script of document.querySelectorAll('script[src], link[rel=stylesheet]')) {
      const address = new URL(script.src || script.href, canonicalOrigin);
      assert.equal(address.origin, canonicalOrigin, 'Local runtime avoids third-party requests');
      if (!stage) assert.ok(!address.pathname.startsWith('/staging/'), 'Production excludes staging features');
    }
    if (stage) {
      const theme = document.querySelector('script[src^="/staging/theme.js"]');
      assert.ok(theme && !theme.hasAttribute('defer') && !theme.hasAttribute('async'), 'Theme is applied before first paint');
      assert.equal(Boolean(document.querySelector('script[src^="/staging/lead.js"]')), path === '/');
    }
  } finally {
    window.close();
  }
}

for (const [root, stage] of [[production, false], [staging, true]]) {
  const files = await readdir(root, { recursive: true });
  assert.deepEqual(files.filter((file) => file.endsWith('.html')).sort(), Object.keys(pages).sort());
  assert.equal(files.includes('api/booking.php'), stage);
  assert.equal(files.includes('api/leads.php'), stage);
  assert.equal(files.includes('site-preview-asset.php'), stage);
  assert.equal(files.includes('booking-submit.js'), !stage);
  assert.ok(!files.some((file) => /(?:^|\/)(?:config(?:\.example)?\.php|booking\.sqlite|deliver-leads\.php|sheets-webhook\.gs)$/.test(file)), 'Secrets and worker stay outside the web root');
  await assertHeaders(root, stage);
  const versions = new Map();
  for (const [file, path] of Object.entries(pages)) await assertPage(root, file, path, stage, versions);
  console.log(`${stage ? 'Staging' : 'Production'}: ${Object.keys(pages).length} pages, layout, indexing, asset versions and release isolation verified`);
}
