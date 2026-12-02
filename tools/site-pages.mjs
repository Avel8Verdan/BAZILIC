import { mkdir, writeFile } from 'node:fs/promises';
import { dirname, join } from 'node:path';
import photos from '../assets/responsive/manifest.js';

export const site = 'https://bazilic63.ru';
const map = 'https://yandex.ru/maps/org/bazilik/114920761862/';
const travel = 'https://travel.yandex.ru/hotels/samara-oblast/bazilik/';
const address = 'Самарская область, посёлок Власть Труда, КП «Булгари Парк», 106';
const phone = '+7 (927) 688-15-00';
const social = '/share-bazilic-photo.jpg';
const localBusiness = {
  '@type': 'LodgingBusiness', '@id': `${site}/#bazilic`, name: 'БАЗИЛИК', url: `${site}/`,
  description: 'Два загородных дома с открытым бассейном с подогревом у протоки Волги в Самарской области.',
  image: [`${site}${social}`], telephone: '+79276881500', checkoutTime: '12:00',
  address: { '@type': 'PostalAddress', addressCountry: 'RU', addressRegion: 'Самарская область', addressLocality: 'посёлок Власть Труда', streetAddress: 'КП Булгари Парк, 106' },
  geo: { '@type': 'GeoCoordinates', latitude: 53.438473, longitude: 50.048846 },
  hasMap: map,
  amenityFeature: ['Открытый бассейн с подогревом', 'Мангальная зона', 'Парковка', 'Wi-Fi'].map((name) => ({ '@type': 'LocationFeatureSpecification', name, value: true })),
};

export const home = {
  path: '/', title: 'БАЗИЛИК — загородные дома у Волги в Самарской области',
  h1: 'БАЗИЛИК — загородные дома у Волги',
  description: 'Аренда домов 35 и 75 м² у Волги в Самарской области. Подогреваемый открытый бассейн, баня, чан и барбекю. Посёлок Власть Труда. Бронирование напрямую и онлайн.',
  nav: 'БАЗИЛИК', intent: 'Бренд и аренда загородного дома посуточно', coverage: 'Комплекс, два дома, условия, галерея, бронирование, контакты',
};

const pages = [
  {
    path: '/doma/', nav: 'Дома', title: 'Дома посуточно у Волги рядом с Самарой | БАЗИЛИК',
    h1: 'Два загородных дома для отдыха у Волги',
    description: 'Сравните дома БАЗИЛИК 35 и 75 м² в Самарской области. Для пары, семьи или поездки с близкими. Подогреваемый бассейн, кухни в домах и зона барбекю.',
    intent: 'Сравнить варианты аренды', coverage: 'Дома 35 и 75 м², вместимость, выбор дома и всей территории',
    lead: 'В БАЗИЛИКе два дома с оборудованными кухнями, панорамными окнами и выходом на общую территорию у протоки Волги. Выберите дом по составу гостей и планировке.',
    image: 'assets/01_hero_bazilic_photo.webp', alt: 'Два дома БАЗИЛИКа на общей территории в посёлке Власть Труда',
    motion: { 'photo-motion': 'out' },
    sections: [
      ['Дом 02 · 35 м²', '<p>Подойдёт паре или семье до четырёх гостей. В отдельной спальне — двуспальная кровать, в гостиной — диван-кровать. Есть кухня, стиральная машина и тёплый пол в ванной.</p><p><a class="text-link" href="/doma/35-m2/">Посмотреть дом 35 м²</a></p>'],
      ['Дом 01 · 75 м²', '<p>Подойдёт семье или небольшой компании до шести гостей по условиям прямого бронирования. В доме есть второй свет, мезонин, большая гостиная, кухня и собственная терраса.</p><p><a class="text-link" href="/doma/75-m2/">Посмотреть дом 75 м²</a></p>'],
      ['Если нужны оба дома', '<p>Можно запросить аренду всей территории площадью 2 300 м². Уточните у администратора доступность обоих домов, размещение гостей и условия пользования баней и чаном на нужные даты.</p>'],
    ],
  },
  {
    path: '/doma/35-m2/', parent: '/doma/', nav: 'Дом 35 м²', title: 'Дом 35 м² для пары или семьи у Волги | БАЗИЛИК',
    h1: 'Дом 35 м² для двоих и семейного отдыха',
    description: 'Снять барнхаус 35 м² у Волги в Самарской области: до четырёх гостей, отдельная спальня, кухня и панорамные окна. Подогреваемый бассейн на территории.',
    intent: 'Выбрать дом для двоих или семьи до четырёх гостей', coverage: 'Одна спальня, спальные места, кухня, отдых пары и семьи',
    lead: 'Дом 02 расположен в посёлке Власть Труда. В отдельной спальне стоит двуспальная кровать. В гостиной у панорамных окон есть диван-кровать и кухня.',
    image: 'assets/02_house2_living_dining_glossy.webp', alt: 'Гостиная и кухня дома 35 м² в комплексе БАЗИЛИК',
    motion: { 'photo-motion': 'in' },
    accommodation: { size: 35, guests: 4 },
    sections: [
      ['Планировка и оснащение', '<p>В доме есть плита, микроволновая печь, холодильник, чайник и посуда. В ванной — тёплый пол и стиральная машина. Wi-Fi и парковка входят в условия проживания.</p>'],
      ['Территория и отдых', '<p>Гостям доступны мангальная зона и открытый бассейн с подогревом на общей территории. О работе бассейна в даты поездки и бронировании чана или бани уточняйте у администратора.</p>'],
      ['Подойдёт ли вам этот дом', '<p>Если вам достаточно одной отдельной спальни, а часть гостей может разместиться на диване в гостиной, выбирайте дом 35 м². Для семьи, которая хочет больше отдельного пространства, посмотрите <a class="text-link" href="/doma/75-m2/">дом 75 м²</a>.</p>'],
    ],
  },
  {
    path: '/doma/75-m2/', parent: '/doma/', nav: 'Дом 75 м²', title: 'Семейный дом 75 м² с террасой у Волги | БАЗИЛИК',
    h1: 'Семейный дом 75 м² с террасой',
    description: 'Посуточная аренда барнхауса 75 м² у Волги в Самарской области. Спальня, мезонин, второй свет и терраса. Подходит для семьи или компании до шести гостей.',
    intent: 'Забронировать дом для семьи или компании', coverage: 'Планировка, мезонин, терраса, вместимость и оснащение',
    lead: 'Дом 01 — просторный барнхаус со вторым светом, панорамными окнами и собственной деревянной террасой. Площадь дома — 75 м².',
    image: 'assets/gallery/05_panoramic_living_area.webp', alt: 'Светлая гостиная дома 75 м² с панорамными окнами',
    motion: { 'photo-motion': 'rise' },
    accommodation: { size: 75, guests: 6 },
    sections: [
      ['Как разместиться', '<p>На первом этаже есть спальня с двуспальной кроватью. В мезонине — две односпальные кровати, в гостиной — диван-кровать. Если приезжаете с маленькими детьми или гостями, которым неудобно подниматься наверх, уточните расположение спальных мест перед бронью.</p>'],
      ['Кухня и терраса', '<p>Гости могут пользоваться оборудованной кухней с индукционной плитой и посудой. К дому примыкает приватная терраса. Парковка, Wi-Fi и мангальная зона входят в условия проживания.</p>'],
      ['Для большой компании', '<p>Уточните максимальное размещение на выбранные даты. Если нужны два отдельных дома, предусмотрена <a class="text-link" href="/doma/">аренда обоих домов</a> с согласованием условий у администратора.</p>'],
    ],
  },
  {
    path: '/basseyn-i-banya/', nav: 'Бассейн и баня', title: 'Дома с подогреваемым бассейном и баней | БАЗИЛИК',
    h1: 'Подогреваемый бассейн, баня и банный чан',
    description: 'Загородный отдых с открытым подогреваемым бассейном в Самарской области. В БАЗИЛИКе можно отдельно заказать русскую баню и банный чан на дровах.',
    intent: 'Найти загородный отдых с бассейном, баней или чаном', coverage: 'Открытый бассейн, баня, чан на дровах и правила бронирования',
    lead: 'В БАЗИЛИКе на общей территории есть открытый бассейн с подогревом, шезлонги, русская баня и банный чан на дровах. Проживание — в двух отдельных домах у протоки Волги.',
    image: 'assets/10_pool_luxury_glossy.webp', alt: 'Открытый бассейн с подогревом и шезлонгами в комплексе БАЗИЛИК',
    motion: { 'water-motion': 'pool' },
    sections: [
      ['Бассейн для проживающих', '<p>Посещение открытого бассейна входит в условия проживания. Сезон работы и доступность на выбранные даты уточняйте при бронировании, особенно в холодное время и межсезонье.</p>'],
      ['Русская баня и чан на дровах', '<p>Баню или чан можно запросить при бронировании дома. Согласуйте с администратором доступное время и стоимость, если хотите включить их в поездку.</p>'],
      ['Какой дом выбрать', '<p><a class="text-link" href="/doma/35-m2/">Дом 35 м²</a> подойдёт паре или семье до четырёх гостей. <a class="text-link" href="/doma/75-m2/">Дом 75 м²</a> — семье или группе, которой нужна просторная гостиная и терраса.</p>'],
    ],
  },
  {
    path: '/kak-dobratsya/', nav: 'Как добраться', title: 'Как добраться до БАЗИЛИКа из Самары и Москвы',
    h1: 'Как добраться до БАЗИЛИКа у Волги',
    description: 'Адрес БАЗИЛИКа: Самарская область, посёлок Власть Труда, КП Булгари Парк, 106. Координаты и маршрут из Самары, Тольятти или Москвы.',
    intent: 'Спланировать поездку по Самарской области и из Центральной России', coverage: 'Адрес, координаты, автомобильный маршрут, пересадка в Самаре из Москвы',
    lead: `${address}. Координаты для навигатора: 53.438473, 50.048846.`,
    image: 'assets/19_location_view.webp', alt: 'Местность у комплекса БАЗИЛИК в коттеджном посёлке Булгари Парк',
    motion: { 'cloud-motion': 'location' },
    sections: [
      ['На машине из Самары или Тольятти', `<p>Постройте маршрут до карточки «БАЗИЛИК». Укажите стартовую точку и учитывайте выбранное навигатором время в пути. Если въезд в коттеджный посёлок требует уточнения, заранее свяжитесь с администратором.</p><p><a class="text-link" href="${map}">Открыть БАЗИЛИК в Яндекс Картах</a></p>`],
      ['Из Москвы и Центральной России', '<p>Если едете из Москвы или Рязани на поезде, проверьте билеты до Самары. Из Москвы также можно рассмотреть перелёт в аэропорт Курумоч. От вокзала или аэропорта отдельно постройте маршрут до посёлка Власть Труда. Согласуйте время приезда и доступность дома до покупки билетов.</p><p><a class="text-link" href="https://www.rzd.ru/">Проверить билеты и расписание у РЖД</a> · <a class="text-link" href="https://www.s7.ru/ru/flight/from/MOW/to/KUF/">Посмотреть рейсы в Курумоч</a></p>'],
      ['Перед выездом', `<p>Сохраните адрес и координаты, подтвердите время заезда и предупредите администратора, если едете поздно. Телефон <a class="text-link" href="tel:+79276881500">${phone}</a>.</p><p>Для поездки на несколько дней посмотрите <a class="text-link" href="/doma/">планировки двух домов</a> и условия отдыха <a class="text-link" href="/basseyn-i-banya/">с бассейном, баней и чаном</a>.</p>`],
    ],
  },
];

export const pageMap = [home, ...pages];
const pageByPath = Object.fromEntries(pageMap.map((page) => [page.path, page]));
const topNav = [pageByPath['/doma/'], pageByPath['/basseyn-i-banya/'], pageByPath['/kak-dobratsya/']];
const canonical = (path) => `${site}${path}`;
const escapeHtml = (value) => String(value).replace(/[&<>"']/g, (char) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[char]);

function cleanGraphScript(data) {
  return JSON.stringify({ '@context': 'https://schema.org', '@graph': data }, null, 2).replaceAll('<', '\\u003c');
}

function trail(page) {
  return [home, ...(page.parent ? [pageByPath[page.parent]] : []), page];
}

function graph(page) {
  const website = { '@type': 'WebSite', '@id': `${site}/#website`, url: `${site}/`, name: 'БАЗИЛИК', inLanguage: 'ru-RU' };
  if (page === home) return [website, localBusiness, { '@type': 'WebPage', '@id': `${site}/#page`, name: home.title, url: `${site}/`, isPartOf: { '@id': website['@id'] }, mainEntity: { '@id': localBusiness['@id'] } }];
  const url = canonical(page.path);
  const data = [
    { '@type': 'WebPage', '@id': `${url}#page`, name: page.title, url, description: page.description, inLanguage: 'ru-RU', isPartOf: { '@id': website['@id'] }, about: { '@id': localBusiness['@id'] }, breadcrumb: { '@id': `${url}#breadcrumbs` } },
    { '@type': 'BreadcrumbList', '@id': `${url}#breadcrumbs`, itemListElement: trail(page).map((item, index) => ({ '@type': 'ListItem', position: index + 1, name: item.nav, item: canonical(item.path) })) },
  ];
  if (page.accommodation) {
    data[0].mainEntity = { '@id': `${url}#house` };
    data.push({
      '@type': 'Accommodation', '@id': `${url}#house`, name: page.nav, description: page.lead,
      containedInPlace: { '@id': localBusiness['@id'] },
      floorSize: { '@type': 'QuantitativeValue', value: page.accommodation.size, unitCode: 'MTK' },
      occupancy: { '@type': 'QuantitativeValue', maxValue: page.accommodation.guests },
      image: canonical(`/${photos[page.image].webp.at(-1).path}`),
    });
  }
  return data;
}

function metadata(page) {
  const url = canonical(page.path);
  return `  <title>${escapeHtml(page.title)}</title>
  <meta name="description" content="${escapeHtml(page.description)}" />
  <link rel="canonical" href="${url}" />
  <meta property="og:type" content="website" />
  <meta property="og:locale" content="ru_RU" />
  <meta property="og:site_name" content="БАЗИЛИК" />
  <meta property="og:url" content="${url}" />
  <meta property="og:title" content="${escapeHtml(page.title)}" />
  <meta property="og:description" content="${escapeHtml(page.description)}" />
  <meta property="og:image" content="${canonical(social)}" />
  <meta property="og:image:width" content="1200" />
  <meta property="og:image:height" content="630" />
  <meta property="og:image:alt" content="Загородные дома БАЗИЛИК у Волги" />
  <meta name="twitter:card" content="summary_large_image" />
  <meta name="twitter:image" content="${canonical(social)}" />
  <script type="application/ld+json">${cleanGraphScript(graph(page))}</script>`;
}

function photo(page) {
  const { webp, sourceWidth, sourceHeight } = photos[page.image];
  const variants = webp.map(({ path, width }) => `/${path} ${width}w`).join(', ');
  const attributes = Object.entries(page.motion).map(([name, value]) => `data-${name}="${value}"`).join(' ');
  return `<figure class="landing-media" ${attributes}>
      <img class="landing-photo" src="/${webp.at(-2).path}" srcset="${variants}" sizes="(max-width: 760px) calc(100vw - 40px), (max-width: 1280px) 44vw, 565px" alt="${escapeHtml(page.alt)}" width="${sourceWidth}" height="${sourceHeight}" fetchpriority="high" decoding="async" />
    </figure>`;
}

function header() {
  return `<a class="skip-link" href="#content">К основному содержанию</a>
<header class="landing-header bg-dark-basil"><div class="landing-wrap landing-header-inner">
  <a class="landing-brand" href="/">БАЗИЛИК</a>
  <nav class="landing-nav" aria-label="Основная навигация">${topNav.map((page) => `<a href="${page.path}">${page.nav}</a>`).join('')}</nav>
</div></header>`;
}

function footer() {
  return `<footer class="landing-footer bg-dark-basil"><div class="landing-wrap">
  <p>${address} · <a href="tel:+79276881500">${phone}</a></p>
  <p><a href="${map}">Яндекс Карты</a> · <a href="${travel}">Яндекс Путешествия</a> · <a href="/#faq">Условия проживания</a></p>
</div></footer>`;
}

function render(page) {
  const [motion] = Object.keys(page.motion);
  const motionScript = motion === 'cloud-motion' ? 'clouds-motion.js' : `${motion}.js`;
  const motionVersion = motion === 'water-motion' ? '?v=scenic-1' : '';
  return `<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
${metadata(page)}
  <link rel="icon" type="image/png" sizes="96x96" href="/favicon.png" />
  <link rel="stylesheet" href="/styles.css?v=scenic-1" />
  <script type="module" src="/${motionScript}${motionVersion}"></script>
</head>
<body class="landing-page">
${header()}
<main class="landing-wrap" id="content" tabindex="-1">
  <nav class="landing-crumbs" aria-label="Путь к странице"><ol>${trail(page).map((item) => item === page ? `<li aria-current="page">${item.nav}</li>` : `<li><a href="${item.path}">${item.nav}</a></li>`).join('')}</ol></nav>
  <section class="landing-hero">
    ${photo(page)}
    <div><h1>${page.h1}</h1><p class="lead">${page.lead}</p>
      <div class="cta-row"><a class="btn btn-primary" href="tel:+79276881500">Уточнить даты</a><a class="btn btn-outline-dark" href="${travel}#hotelOffers">Посмотреть на Яндексе</a></div>
    </div>
  </section>
  <div class="landing-sections">${page.sections.map(([title, copy]) => `<section><h2>${title}</h2>${copy}</section>`).join('')}</div>
</main>
${footer()}
</body>
</html>
`;
}

const notFound = `<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <meta name="robots" content="noindex, follow" />
  <title>Страница не найдена | БАЗИЛИК</title>
  <link rel="icon" type="image/png" sizes="96x96" href="/favicon.png" />
  <link rel="stylesheet" href="/styles.css" />
</head>
<body class="landing-page">
${header()}
<main class="landing-wrap landing-not-found" id="content" tabindex="-1"><h1>Страница не найдена</h1><p class="lead">Вернитесь на главную или посмотрите, какие дома можно снять у Волги.</p><div class="cta-row"><a class="btn btn-primary" href="/">На главную</a><a class="btn btn-outline-dark" href="/doma/">Посмотреть дома</a></div></main>
${footer()}
</body>
</html>
`;

export function applyHomeMetadata(html) {
  if (!html.includes('<!-- metadata -->')) throw new Error('В index.html отсутствует место для метаданных.');
  return html.replace('<!-- metadata -->', metadata(home).trimStart());
}

export async function buildPageFiles(output) {
  const files = [
    ...pages.map((page) => [`${page.path.slice(1)}index.html`, render(page)]),
    ['404.html', notFound],
    ['robots.txt', `User-agent: *\nAllow: /\n\nSitemap: ${site}/sitemap.xml\n`],
    ['sitemap.xml', `<?xml version="1.0" encoding="UTF-8"?>\n<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">\n${pageMap.map((page) => `  <url><loc>${canonical(page.path)}</loc></url>`).join('\n')}\n</urlset>\n`],
  ];
  await Promise.all(files.map(async ([name, contents]) => {
    const path = join(output, name);
    await mkdir(dirname(path), { recursive: true });
    await writeFile(path, contents, { flag: 'wx' });
  }));
}
