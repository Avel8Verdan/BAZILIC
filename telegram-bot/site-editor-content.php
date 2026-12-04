<?php
declare(strict_types=1);

const BAZILIC_SITE_EDITOR_SECTIONS = [
    'hero' => 'class="hero"',
    'about' => 'id="about"',
    'house3' => 'id="houses"',
    'house2' => 'class="house-showcase bg-surface"',
    'spa' => 'id="spa"',
    'gallery' => 'id="gallery"',
    'faq' => 'id="faq"',
    'contacts' => 'id="contacts"',
    'final' => 'class="final-cta"',
];
const BAZILIC_SITE_EDITOR_ALBUMS = ['house3_photos' => 'house3', 'house2_photos' => 'house2'];
const BAZILIC_SITE_EDITOR_ASSET = 'assets/[a-zA-Z0-9_./-]+\.webp';

function bazilicSiteEditorRead(string $root, string $path): string
{
    $file = $root . '/' . $path;
    if (!is_file($file) || is_link($file) || filesize($file) > 2_000_000) {
        throw new RuntimeException('Не удалось прочитать файлы текущей версии сайта.');
    }
    $data = file_get_contents($file);
    if ($data === false) {
        throw new RuntimeException('Не удалось прочитать файлы текущей версии сайта.');
    }
    return $data;
}

function bazilicSiteEditorMatch(string $pattern, string $source): array
{
    if (preg_match_all($pattern, $source, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) !== 1) {
        throw new RuntimeException('Разметка текущей версии сайта изменилась. Откройте новый черновик после проверки.');
    }
    return $matches[0];
}

function bazilicSiteEditorReplaceMatch(string $source, array $match, string $value): string
{
    return substr_replace($source, $value, $match[1], strlen($match[0]));
}

function bazilicSiteEditorEntryPoint(string $html): array
{
    return bazilicSiteEditorMatch(
        '~<script\s+type="module"\s+src="(?<url>/(?<file>app\.js|site-editor-app-[a-f0-9]{24}\.js)(?:\?v=[a-f0-9]{16})?)"></script>~',
        $html,
    );
}

function bazilicSiteEditorImports(string $app): array
{
    $photos = bazilicSiteEditorMatch(
        "~import \\{ PHOTO_DATA, allGalleryItems \\} from '(?<url>\\./(?<file>photo-data\\.js|site-editor-photos-[a-f0-9]{24}\\.js)(?:\\?v=[a-f0-9]{16})?)';~",
        $app,
    );
    $images = bazilicSiteEditorMatch(
        "~import imageVariants from '(?<url>\\./(?<file>assets/responsive/manifest\\.js|site-editor-images-[a-f0-9]{24}\\.js)(?:\\?v=[a-f0-9]{16})?)';~",
        $app,
    );
    return [$photos, $images];
}

function bazilicSiteEditorFiles(string $root): array
{
    $app = bazilicSiteEditorEntryPoint(bazilicSiteEditorRead($root, 'index.html'))['file'][0];
    [$photos, $images] = bazilicSiteEditorImports(bazilicSiteEditorRead($root, $app));
    return ['index.html', $app, $photos['file'][0], $images['file'][0]];
}

function bazilicSiteEditorSection(string $html, string $target): array
{
    $attribute = BAZILIC_SITE_EDITOR_SECTIONS[$target] ?? null;
    if ($attribute === null) {
        throw new InvalidArgumentException('Выберите раздел главной страницы.');
    }
    return bazilicSiteEditorMatch('~<section\b(?=[^>]*\s' . preg_quote($attribute, '~') . '(?:\s|>))[^>]*>.*?</section>~s', $html)[0];
}

function bazilicSiteEditorItems(string $section): array
{
    preg_match_all('~<(?<tag>h[1-3]|p)\b(?<attributes>[^>]*)>(?<body>.*?)</\k<tag>>~s', $section, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
    return array_values(array_filter($matches, static function (array $match): bool {
        $body = $match['body'][0];
        return !preg_match('~<(?!/?(?:strong|em|b|i|br)\b)[a-z/]~i', $body)
            && trim(strip_tags($body)) !== '';
    }));
}

function bazilicSiteEditorPlain(string $html): string
{
    $value = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
}

function bazilicSiteEditorTextValue(mixed $value, int $limit): string
{
    if (!is_string($value) || strlen($value) > $limit * 4 || preg_match('//u', $value) !== 1
        || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\p{Cf}]/u', $value) === 1) {
        throw new InvalidArgumentException('Текст содержит недопустимые символы или превышает допустимую длину.');
    }
    $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    if ($value === '' || preg_match('/^.{1,' . $limit . '}$/usD', $value) !== 1) {
        throw new InvalidArgumentException('Введите текст длиной от 1 до ' . $limit . ' символов.');
    }
    return $value;
}

function bazilicSiteEditorEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function bazilicSiteEditorHtmlPatch(string $html, array $patch): array
{
    $section = bazilicSiteEditorSection($html, $patch['target']);
    $items = bazilicSiteEditorItems($section[0]);
    $operation = $patch['op'];
    $position = $patch['position'] ?? count($items) + 1;
    if (!is_int($position) || $position < 1) {
        throw new InvalidArgumentException('Выберите позицию в разделе.');
    }
    $item = $items[$position - 1] ?? null;
    $before = $item === null ? '' : bazilicSiteEditorPlain($item['body'][0]);

    switch ($operation) {
        case 'text_replace':
            if ($item === null) {
                throw new InvalidArgumentException('Выберите текст для замены.');
            }
            $after = bazilicSiteEditorTextValue($patch['text'] ?? null, 1000);
            $updated = bazilicSiteEditorReplaceMatch($section[0], $item['body'], bazilicSiteEditorEscape($after));
            break;

        case 'text_add':
            $after = bazilicSiteEditorTextValue($patch['text'] ?? null, 1000);
            if ($position === count($items) + 1) {
                $anchor = end($items);
                // If a heading follows the last paragraph, leave it with its existing content.
                if ($anchor === false || $anchor['tag'][0] !== 'p') {
                    $paragraphs = array_values(array_filter($items, static fn(array $entry): bool => $entry['tag'][0] === 'p'));
                    $anchor = end($paragraphs);
                }
                if ($anchor === false) {
                    throw new InvalidArgumentException('В этом разделе нет места для добавления абзаца.');
                }
                $offset = $anchor[0][1] + strlen($anchor[0][0]);
                $separator = "\n" . bazilicSiteEditorIndent($section[0], $anchor[0][1]);
                $insert = $separator . bazilicSiteEditorParagraph($anchor, $after);
            } elseif ($item !== null && $item['tag'][0] === 'p') {
                $offset = $item[0][1];
                $separator = "\n" . bazilicSiteEditorIndent($section[0], $offset);
                $insert = bazilicSiteEditorParagraph($item, $after) . $separator;
            } else {
                throw new InvalidArgumentException('Новый абзац можно поставить перед существующим абзацем или добавить в конец.');
            }
            $before = '';
            $updated = substr_replace($section[0], $insert, $offset, 0);
            break;

        case 'text_reorder':
            $destination = $patch['destination'] ?? null;
            if ($item === null || !is_int($destination) || !isset($items[$destination - 1]) || $position === $destination) {
                throw new InvalidArgumentException('Выберите два разных абзаца в разделе.');
            }
            $first = min($position, $destination) - 1;
            $last = max($position, $destination) - 1;
            for ($index = $first; $index <= $last; $index++) {
                [$htmlFragment, $offset] = $items[$index][0];
                $nextOffset = $items[$index + 1][0][1] ?? 0;
                if ($items[$index]['tag'][0] !== 'p' || ($index !== $last
                    && trim(substr($section[0], $offset + strlen($htmlFragment), $nextOffset - $offset - strlen($htmlFragment))) !== '')) {
                    throw new InvalidArgumentException('Менять порядок можно у соседних абзацев внутри одного текстового блока.');
                }
            }
            $ordered = array_slice($items, $first, $last - $first + 1);
            $moved = array_splice($ordered, $position - 1 - $first, 1);
            array_splice($ordered, $destination - 1 - $first, 0, $moved);
            $updated = $section[0];
            for ($index = $last; $index >= $first; $index--) {
                $updated = bazilicSiteEditorReplaceMatch($updated, $items[$index][0], $ordered[$index - $first][0][0]);
            }
            $after = 'Позиция ' . $destination . ' · ' . $before;
            $before = 'Позиция ' . $position . ' · ' . $before;
            break;

        default:
            throw new InvalidArgumentException('Эта операция не поддерживается.');
    }

    return ['files' => ['index.html' => bazilicSiteEditorReplaceMatch($html, $section, $updated)], 'before' => $before, 'after' => $after];
}

function bazilicSiteEditorIndent(string $section, int $offset): string
{
    preg_match('/[\t ]*$/D', substr($section, 0, $offset), $indent);
    return $indent[0] ?? '';
}

function bazilicSiteEditorParagraph(array $anchor, string $value): string
{
    preg_match('/\s(class="[a-zA-Z0-9 _-]*")/', $anchor['attributes'][0], $class);
    return '<p' . (isset($class[1]) ? ' ' . $class[1] : '') . '>' . bazilicSiteEditorEscape($value) . '</p>';
}

function bazilicSiteEditorJson(mixed $value): string
{
    return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function bazilicSiteEditorPhotoData(string $source): array
{
    $parts = bazilicSiteEditorMatch('~\A\s*export const PHOTO_DATA\s*=\s*\{(?<albums>.*?)\};\s*export const allGalleryItems\s*=\s*\[(?<all>.*?)\];\s*\z~s', $source);
    $albumPattern = '~^[ \t]*(house2|house3|territory):[ \t]*\[\R(.*?)^[ \t]*\],[ \t]*$~ms';
    preg_match_all($albumPattern, $parts['albums'][0], $albums, PREG_SET_ORDER);
    if (count($albums) !== 3 || trim(preg_replace($albumPattern, '', $parts['albums'][0]) ?? '!') !== '') {
        throw new RuntimeException('Не удалось прочитать альбомы текущей версии.');
    }
    $data = [];
    $rowPattern = <<<'REGEX'
~\s*\{\s*src:\s*("(?:[^"\\]|\\.)*"),\s*caption:\s*("(?:[^"\\]|\\.)*"),\s*cat:\s*("(?:house2|house3|territory)")(?:,\s*landscape:\s*(true|false))?\s*\},~u
REGEX;
    foreach ($albums as [, $key, $list]) {
        preg_match_all($rowPattern, $list, $rows, PREG_SET_ORDER);
        if ($rows === [] || isset($data[$key]) || trim(preg_replace($rowPattern, '', $list) ?? '!') !== '') {
            throw new RuntimeException('Альбом текущей версии имеет неизвестный формат.');
        }
        foreach ($rows as $row) {
            $entry = [
                'src' => json_decode($row[1], true, 32, JSON_THROW_ON_ERROR),
                'caption' => json_decode($row[2], true, 32, JSON_THROW_ON_ERROR),
                'cat' => json_decode($row[3], true, 32, JSON_THROW_ON_ERROR),
            ];
            if ($entry['cat'] !== $key || !bazilicSiteEditorValidAsset($entry['src'])) {
                throw new RuntimeException('Фотография альбома имеет неизвестный формат.');
            }
            if (isset($row[4])) {
                $entry['landscape'] = $row[4] === 'true';
            }
            $data[$key][] = $entry;
        }
    }

    $referencePattern = '~\s*PHOTO_DATA\.(house2|house3|territory)\[(\d+)\],~';
    preg_match_all($referencePattern, $parts['all'][0], $references, PREG_SET_ORDER);
    if ($references === [] || trim(preg_replace($referencePattern, '', $parts['all'][0]) ?? '!') !== '') {
        throw new RuntimeException('Общая галерея имеет неизвестный формат.');
    }
    $all = [];
    foreach ($references as [, $album, $index]) {
        $index = (int)$index;
        if (!isset($data[$album][$index])) {
            throw new RuntimeException('Фотография общей галереи не найдена.');
        }
        $all[] = [$album, $index];
    }
    return [$data, $all];
}

function bazilicSiteEditorPhotoModule(array $albums, array $all): string
{
    $source = "export const PHOTO_DATA = {\n";
    foreach ($albums as $album => $photos) {
        $source .= '  ' . $album . ": [\n";
        foreach ($photos as $photo) {
            $row = '    { src: ' . bazilicSiteEditorJson($photo['src'])
                . ', caption: ' . bazilicSiteEditorJson($photo['caption']) . ', cat: ' . bazilicSiteEditorJson($photo['cat']);
            if (isset($photo['landscape'])) {
                $row .= ', landscape: ' . bazilicSiteEditorJson($photo['landscape']);
            }
            $source .= $row . " },\n";
        }
        $source .= "  ],\n";
    }
    $source .= "};\n\nexport const allGalleryItems = [\n";
    foreach ($all as [$album, $index]) {
        $source .= '  PHOTO_DATA.' . $album . '[' . $index . "],\n";
    }
    return $source . "];\n";
}

function bazilicSiteEditorValidAsset(string $path): bool
{
    return preg_match('~^' . BAZILIC_SITE_EDITOR_ASSET . '(?:\?v=[a-f0-9]{16})?$~D', $path) === 1
        && !str_contains($path, '..') && !str_contains($path, '//');
}

function bazilicSiteEditorManifest(string $source): array
{
    $object = bazilicSiteEditorMatch('~\A(?:\s*//[^\n]*\n)*\s*export default\s*(?<object>\{.*\});\s*\z~s', $source)['object'][0];
    $object = preg_replace('/,\s*}\z/', '}', $object);
    $manifest = json_decode((string)$object, true, 64, JSON_THROW_ON_ERROR);
    if (!is_array($manifest)) {
        throw new RuntimeException('Не удалось прочитать каталог размеров фотографий.');
    }
    return $manifest;
}

function bazilicSiteEditorImage(array $manifest, string $src): array
{
    $image = $manifest[$src] ?? null;
    if (!is_array($image) || !is_int($image['sourceWidth'] ?? null) || !is_int($image['sourceHeight'] ?? null)
        || $image['sourceWidth'] < 1 || $image['sourceHeight'] < 1 || empty($image['webp']) || !is_array($image['webp'])) {
        throw new RuntimeException('Для этой фотографии не найдены размеры.');
    }
    $previousWidth = 0;
    foreach ($image['webp'] as $variant) {
        if (!is_string($variant['path'] ?? null) || !bazilicSiteEditorValidAsset($variant['path'])
            || !is_int($variant['width'] ?? null) || $variant['width'] <= $previousWidth) {
            throw new RuntimeException('Для этой фотографии найдены некорректные размеры.');
        }
        $previousWidth = $variant['width'];
    }
    return $image;
}

function bazilicSiteEditorPreferredImage(array $image): string
{
    foreach ($image['webp'] as $variant) {
        if ($variant['width'] >= 640) {
            return $variant['path'];
        }
    }
    return $image['webp'][array_key_last($image['webp'])]['path'];
}

function bazilicSiteEditorImageAttribute(string $tag, string $name, string $value): string
{
    $match = bazilicSiteEditorMatch('~\s' . preg_quote($name, '~') . '="(?<value>[^"]*)"~', $tag)['value'];
    return bazilicSiteEditorReplaceMatch($tag, $match, bazilicSiteEditorEscape($value));
}

function bazilicSiteEditorImageTag(string $tag, array $photo, array $image): string
{
    $variants = array_map(static fn(array $variant): string => '/' . $variant['path'] . ' ' . $variant['width'] . 'w', $image['webp']);
    foreach ([
        'src' => '/' . bazilicSiteEditorPreferredImage($image),
        'srcset' => implode(', ', $variants),
        'alt' => $photo['caption'],
        'width' => (string)$image['sourceWidth'],
        'height' => (string)$image['sourceHeight'],
    ] as $attribute => $value) {
        $tag = bazilicSiteEditorImageAttribute($tag, $attribute, $value);
    }
    return $tag;
}

function bazilicSiteEditorAlbumHtml(string $html, string $house, array $oldFirst, array $photos, array $manifest, ?array $replace): string
{
    $section = bazilicSiteEditorSection($html, $house);
    $updated = $section[0];
    if ($oldFirst !== $photos[0]) {
        $image = bazilicSiteEditorImage($manifest, $photos[0]['src']);
        $tag = bazilicSiteEditorMatch('~<img\b(?=[^>]*\sclass="slider-main-img")[^>]*>~s', $updated)[0];
        $updated = bazilicSiteEditorReplaceMatch($updated, $tag, bazilicSiteEditorImageTag($tag[0], $photos[0], $image));
    }
    $count = count($photos);
    $counter = bazilicSiteEditorMatch('~<span class="slider-counter">(?<value>1 / [0-9]+)</span>~', $updated)['value'];
    $updated = bazilicSiteEditorReplaceMatch($updated, $counter, '1 / ' . $count);
    $button = bazilicSiteEditorMatch('~<button\b(?=[^>]*\sdata-open-house-gallery="' . $house . '")[^>]*>(?<value>Все фото дома \([0-9]+\))</button>~s', $updated)['value'];
    $updated = bazilicSiteEditorReplaceMatch($updated, $button, 'Все фото дома (' . $count . ')');

    if ($replace !== null && $replace['before'] !== $replace['after']) {
        $oldSrc = preg_quote($replace['before']['src'], '~');
        $pattern = '~<figure\b(?=[^>]*\sdata-lightbox-src="' . $oldSrc . '")[^>]*>.*?</figure>~s';
        $updated = preg_replace_callback($pattern, static function (array $match) use ($replace, $manifest): string {
            $photo = $replace['after'];
            $figure = bazilicSiteEditorImageAttribute($match[0], 'data-lightbox-src', $photo['src']);
            $figure = bazilicSiteEditorImageAttribute($figure, 'data-lightbox-caption', $photo['caption']);
            $tag = bazilicSiteEditorMatch('~<img\b[^>]*>~s', $figure)[0];
            $figure = bazilicSiteEditorReplaceMatch($figure, $tag, bazilicSiteEditorImageTag($tag[0], $photo, bazilicSiteEditorImage($manifest, $photo['src'])));
            if ($replace['before']['caption'] !== $photo['caption']) {
                $caption = bazilicSiteEditorMatch('~<figcaption>(?<value>.*?)</figcaption>~s', $figure)['value'];
                $figure = bazilicSiteEditorReplaceMatch($figure, $caption, bazilicSiteEditorEscape($photo['caption']));
            }
            return $figure;
        }, $updated);
        if ($updated === null) {
            throw new RuntimeException('Не удалось обновить миниатюру фотографии.');
        }
    }
    return bazilicSiteEditorReplaceMatch($html, $section, $updated);
}

function bazilicSiteEditorPhotoPatch(string $root, string $html, array $patch, ?array $upload): array
{
    $house = BAZILIC_SITE_EDITOR_ALBUMS[$patch['target']] ?? null;
    if ($house === null) {
        throw new InvalidArgumentException('Выберите галерею дома 35 или 75 м².');
    }
    [, $appPath, $photosPath, $imagesPath] = bazilicSiteEditorFiles($root);
    [$albums, $all] = bazilicSiteEditorPhotoData(bazilicSiteEditorRead($root, $photosPath));
    $app = bazilicSiteEditorRead($root, $appPath);
    $manifest = bazilicSiteEditorManifest(bazilicSiteEditorRead($root, $imagesPath));
    $photos = $albums[$house];
    $originalFirst = $photos[0];
    $order = array_keys($photos);
    $count = count($photos);
    $operation = $patch['op'];
    $position = $patch['position'] ?? ($operation === 'photo_add' ? $count + 1 : null);
    if (!is_int($position) || $position < 1 || $position > $count + (int)($operation === 'photo_add')) {
        throw new InvalidArgumentException('Укажите позицию фотографии в галерее.');
    }
    $index = $position - 1;
    $replace = null;

    if ($operation === 'photo_reorder') {
        $destination = $patch['destination'] ?? null;
        if (!is_int($destination) || $destination < 1 || $destination > $count || $destination === $position) {
            throw new InvalidArgumentException('Выберите две разные позиции в галерее.');
        }
        $photo = $photos[$index];
        array_splice($photos, $destination - 1, 0, array_splice($photos, $index, 1));
        array_splice($order, $destination - 1, 0, array_splice($order, $index, 1));
        $before = 'Позиция ' . $position . ' · ' . $photo['caption'];
        $after = 'Позиция ' . $destination . ' · ' . $photo['caption'];
    } elseif ($operation === 'photo_add' || $operation === 'photo_replace') {
        $src = $upload['src'] ?? null;
        if (!is_string($src) || preg_match('~^assets/site-editor/[a-f0-9]{24,64}\.webp$~D', $src) !== 1) {
            throw new InvalidArgumentException('Фотография ещё не подготовлена к публикации.');
        }
        $candidate = $upload;
        unset($candidate['src']);
        foreach (($candidate['webp'] ?? []) as $variant) {
            if (!is_string($variant['path'] ?? null)
                || preg_match('~^' . preg_quote(substr($src, 0, -5), '~') . '(?:-[0-9]{1,4})?\.webp$~D', $variant['path']) !== 1) {
                throw new InvalidArgumentException('Размеры фотографии ещё не готовы.');
            }
        }
        $manifest[$src] = $candidate;
        bazilicSiteEditorImage($manifest, $src);
        $old = $operation === 'photo_replace' ? $photos[$index] : null;
        foreach ($photos as $existingIndex => $existing) {
            if ($existing['src'] === $src && ($old === null || $existingIndex !== $index)) {
                throw new InvalidArgumentException('Эта фотография уже есть в галерее на позиции ' . ($existingIndex + 1) . '.');
            }
        }
        $caption = $patch['caption'] ?? '';
        if ($caption === '' && $old !== null) {
            $caption = $old['caption'];
        } else {
            $caption = bazilicSiteEditorTextValue($caption, 120);
        }
        $photo = ['src' => $src, 'caption' => $caption, 'cat' => $house];
        if ($old !== null) {
            $replace = ['before' => $old, 'after' => $photo];
            $photos[$index] = $photo;
        } else {
            if ($count >= 50) {
                throw new InvalidArgumentException('В галерею помещается до 50 фотографий.');
            }
            array_splice($photos, $index, 0, [$photo]);
            array_splice($order, $index, 0, [$count]);
        }
        $before = $old['caption'] ?? '';
        $after = 'Позиция ' . $position . ' · ' . $caption;
    } else {
        throw new InvalidArgumentException('Эта операция не поддерживается.');
    }

    $newIndexes = array_flip($order);
    foreach ($all as &$reference) {
        if ($reference[0] === $house) {
            $reference[1] = $newIndexes[$reference[1]];
        }
    }
    unset($reference);
    if ($operation === 'photo_add') {
        $all[] = [$house, $index];
    }
    $albums[$house] = $photos;
    $html = bazilicSiteEditorAlbumHtml($html, $house, $originalFirst, $photos, $manifest, $replace);

    [$photoImport, $imageImport] = bazilicSiteEditorImports($app);
    $files = [];
    $photoModule = bazilicSiteEditorPhotoModule($albums, $all);
    $photoPath = bazilicSiteEditorModulePath('photos', $photoModule);
    $files[$photoPath] = $photoModule;
    if ($upload !== null) {
        $manifestSource = 'export default ' . bazilicSiteEditorJson($manifest) . ";\n";
        $newManifest = bazilicSiteEditorModulePath('images', $manifestSource);
        $files[$newManifest] = $manifestSource;
        $app = bazilicSiteEditorReplaceMatch($app, $imageImport['url'], './' . $newManifest);
    }
    $app = bazilicSiteEditorReplaceMatch($app, $photoImport['url'], './' . $photoPath);
    $activeApp = bazilicSiteEditorModulePath('app', $app);
    $files[$activeApp] = $app;
    $files['index.html'] = bazilicSiteEditorReplaceMatch($html, bazilicSiteEditorEntryPoint($html)['url'], '/' . $activeApp);
    return [
        'files' => $files,
        'before' => $before,
        'after' => $after,
        'preview_image' => bazilicSiteEditorPreferredImage(bazilicSiteEditorImage($manifest, $photo['src'])),
        'preview_caption' => $photo['caption'],
    ];
}

function bazilicSiteEditorModulePath(string $role, string $content): string
{
    return 'site-editor-' . $role . '-' . substr(hash('sha256', $content), 0, 24) . '.js';
}

function bazilicSiteEditorCatalog(string $root): array
{
    [$indexPath, , $photosPath, $manifestPath] = bazilicSiteEditorFiles($root);
    $html = bazilicSiteEditorRead($root, $indexPath);
    $text = [];
    foreach (array_keys(BAZILIC_SITE_EDITOR_SECTIONS) as $target) {
        $items = bazilicSiteEditorItems(bazilicSiteEditorSection($html, $target)[0]);
        foreach ($items as $index => $item) {
            $text[$target][] = [
                'position' => $index + 1,
                'text' => bazilicSiteEditorPlain($item['body'][0]),
                'type' => $item['tag'][0] === 'p' ? 'paragraph' : 'heading',
            ];
        }
    }
    [$albums] = bazilicSiteEditorPhotoData(bazilicSiteEditorRead($root, $photosPath));
    $manifest = bazilicSiteEditorManifest(bazilicSiteEditorRead($root, $manifestPath));
    $photo = [];
    foreach (BAZILIC_SITE_EDITOR_ALBUMS as $target => $house) {
        foreach ($albums[$house] as $index => $entry) {
            $photo[$target][] = [
                'position' => $index + 1,
                'caption' => $entry['caption'],
                'src' => $entry['src'],
                'preview_image' => bazilicSiteEditorPreferredImage(bazilicSiteEditorImage($manifest, $entry['src'])),
            ];
        }
    }
    return ['text' => $text, 'photo' => $photo];
}

function bazilicSiteEditorApply(string $root, array $patch, ?array $image = null): array
{
    if (!is_string($patch['op'] ?? null) || !is_string($patch['target'] ?? null)) {
        throw new InvalidArgumentException('Выберите раздел сайта и действие.');
    }
    $html = bazilicSiteEditorRead($root, 'index.html');
    return str_starts_with($patch['op'], 'text_')
        ? bazilicSiteEditorHtmlPatch($html, $patch)
        : bazilicSiteEditorPhotoPatch($root, $html, $patch, $image);
}
