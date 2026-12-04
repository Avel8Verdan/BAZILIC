<?php

declare(strict_types=1);

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('X-Robots-Tag: noindex, nofollow, noarchive');

function bazilic_booking_call_json(int $status, array $response): never
{
    header('Content-Type: application/json; charset=utf-8');
    header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
    http_response_code($status);
    echo json_encode($response, JSON_THROW_ON_ERROR);
    exit;
}

$secure = strtolower((string) ($_SERVER['HTTPS'] ?? '')) === 'on' || ($_SERVER['HTTP_X_HTTPS'] ?? '') === '1';
if (!$secure) {
    bazilic_booking_call_json(403, ['error' => 'https']);
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($method === 'POST') {
    if (($_SERVER['HTTP_ORIGIN'] ?? '') !== 'https://telegram.bazilic63.ru') {
        bazilic_booking_call_json(403, ['error' => 'origin']);
    }
    $contentType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''), 2)[0]));
    if ($contentType !== 'application/json') {
        bazilic_booking_call_json(415, ['error' => 'content_type']);
    }
    $raw = file_get_contents('php://input', false, null, 0, 257);
    if ($raw === false || $raw === '') {
        bazilic_booking_call_json(400, ['error' => 'json']);
    }
    if (strlen($raw) > 256) {
        bazilic_booking_call_json(413, ['error' => 'size']);
    }
    try {
        $body = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        bazilic_booking_call_json(400, ['error' => 'json']);
    }
    $token = $body['token'] ?? null;
    if (!is_string($token)) {
        bazilic_booking_call_json(400, ['error' => 'token']);
    }

    try {
        $directory = dirname(__DIR__) . '/.bazilic-telegram';
        $runtime = $directory . '/app/runtime.php';
        $library = $directory . '/app/booking-call.php';
        if (!is_readable($runtime) || !is_readable($library)) {
            throw new RuntimeException('Booking call application is missing');
        }
        require_once $runtime;
        require_once $library;
        $config = bazilic_telegram_config($directory);
        $phone = bazilic_booking_call_phone($token, $config);
    } catch (Throwable) {
        error_log('BAZILIC booking call: service unavailable');
        bazilic_booking_call_json(503, ['error' => 'unavailable']);
    }
    if ($phone === null) {
        bazilic_booking_call_json(404, ['error' => 'invalid_link']);
    }
    bazilic_booking_call_json(200, ['phone' => $phone]);
}
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD, POST');
    bazilic_booking_call_json(405, ['error' => 'method']);
}

$nonce = base64_encode(random_bytes(18));
header('Content-Type: text/html; charset=utf-8');
header("Content-Security-Policy: default-src 'none'; script-src 'nonce-$nonce'; style-src 'nonce-$nonce'; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
if ($method === 'HEAD') {
    exit;
}
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Звонок по заявке · БАЗИЛИК</title>
    <style nonce="<?= $nonce ?>">
        * { box-sizing: border-box; }
        body {
            min-height: 100vh;
            display: grid;
            place-items: center;
            margin: 0;
            padding: 1rem;
            color: #272c24;
            background: #f5f3ec;
            font: 1rem/1.5 system-ui, sans-serif;
        }
        main {
            width: min(100%, 25rem);
            padding: clamp(1.25rem, 6vw, 2.5rem);
            border: 1px solid #d6d9cd;
            border-radius: 1.25rem;
            background: #fff;
        }
        h1 { margin: 0 0 1rem; font-size: clamp(1.5rem, 7vw, 2rem); line-height: 1.15; }
        p { margin: 0.75rem 0 0; }
        label { display: block; margin-bottom: 0.25rem; }
        input, a, button {
            width: 100%;
            padding: 0.65rem 0.75rem;
            border: 1px solid #526b47;
            border-radius: 0.5rem;
            font: inherit;
            color: inherit;
        }
        input { font-size: 1.125rem; }
        a, button { display: block; margin-top: 0.75rem; text-align: center; text-decoration: none; }
        a { color: #fff; background: #365333; }
        button { background: #fff; cursor: pointer; }
        :focus-visible { outline: 3px solid #526b47; outline-offset: 3px; }
    </style>
</head>
<body>
    <main>
        <h1>Звонок по заявке</h1>
        <div id="details" hidden>
            <label for="phone">Номер телефона</label>
            <input id="phone" type="text" readonly>
            <a id="call">Позвонить</a>
            <button id="copy" type="button">Скопировать номер</button>
        </div>
        <p id="status" role="status"></p>
        <noscript><p>Номер указан в сообщении с заявкой в Telegram.</p></noscript>
    </main>
    <script nonce="<?= $nonce ?>">
        const statusMessage = document.querySelector('#status');
        const phoneInput = document.querySelector('#phone');
        const expiredMessage = 'Ссылка устарела или повреждена. Номер указан в сообщении с заявкой в Telegram.';

        async function showNumber() {
            const token = location.hash.slice(1);
            if (!/^[A-Za-z0-9_-]{64}$/.test(token)) {
                statusMessage.textContent = expiredMessage;
                return;
            }
            statusMessage.textContent = 'Открываем номер…';
            try {
                const response = await fetch('/call.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ token }),
                    cache: 'no-store',
                    credentials: 'omit',
                    referrerPolicy: 'no-referrer',
                    redirect: 'error'
                });
                if (response.status === 404) {
                    statusMessage.textContent = expiredMessage;
                    return;
                }
                if (!response.ok) {
                    throw new Error();
                }
                const { phone } = await response.json();
                if (typeof phone !== 'string' || !/^\+?[0-9]{7,15}$/.test(phone)) {
                    throw new Error();
                }
                phoneInput.value = phone;
                document.querySelector('#call').href = 'tel:' + phone;
                document.querySelector('#details').hidden = false;
                statusMessage.textContent = '';
            } catch {
                statusMessage.textContent = 'Номер не загрузился. Обновите страницу или возьмите его из сообщения с заявкой в Telegram.';
            }
        }

        document.querySelector('#copy').addEventListener('click', async () => {
            try {
                await navigator.clipboard.writeText(phoneInput.value);
                statusMessage.textContent = 'Номер скопирован.';
            } catch {
                phoneInput.focus();
                phoneInput.select();
                statusMessage.textContent = 'Номер выделен. Скопируйте его вручную.';
            }
        });

        window.addEventListener('hashchange', () => location.reload());
        showNumber();
    </script>
</body>
</html>
