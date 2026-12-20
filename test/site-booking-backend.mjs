import assert from 'node:assert/strict';
import { execFile, spawn } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { once } from 'node:events';
import { copyFile, mkdir, mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { promisify } from 'node:util';

const exec = promisify(execFile);
const php = process.env.PHP_BINARY || 'php';
const root = await mkdtemp(join(tmpdir(), 'bazilic-site-booking-'));
const web = join(root, 'public_html');
const directory = join(root, '.bazilic-telegram');
const app = join(directory, 'app');
const origin = 'https://bazilic63.ru';
const log = join(root, 'telegram.jsonl');
const actionLog = join(root, 'telegram-actions.jsonl');
const database = join(directory, 'site-booking.sqlite');
const fixture = join(root, 'telegram-fixture.php');
const modeFile = join(root, 'fixture-mode.txt');
const errorLog = join(root, 'php-errors.log');
const phpEnv = { ...process.env, BAZILIC_FIXTURE_LOG: log, BAZILIC_FIXTURE_ACTION_LOG: actionLog, BAZILIC_FIXTURE_MODE_FILE: modeFile };
const simulatedTelegram = [
  '-d', 'disable_functions=curl_init,curl_setopt_array,curl_exec,curl_getinfo',
  '-d', `auto_prepend_file=${fixture}`,
  '-d', `error_log=${errorLog}`,
];
let server;

try {
  await mkdir(web);
  await mkdir(app, { recursive: true, mode: 0o700 });
  for (const file of ['booking-actions.php', 'booking-call.php', 'booking-service.php', 'runtime.php', 'manage.php', 'conversation.php', 'service.php', 'transport.php']) {
    await copyFile(new URL(`../telegram-bot/${file}`, import.meta.url), join(app, file));
  }
  await copyFile(new URL('../staging/server/leads.php', import.meta.url), join(app, 'leads.php'));
  await copyFile(new URL('../telegram-bot/booking.php', import.meta.url), join(web, 'booking.php'));
  await copyFile(new URL('../telegram-bot/webhook.php', import.meta.url), join(web, 'webhook.php'));
  const config = {
    token: '123456:synthetic_fixture_credentials',
    webhook_secret: 'test-only-webhook-secret-000000000000',
    admin_chat_id: '-1009876543210', admin_user_id: '1234',
  };
  await writeFile(join(directory, 'config.php'), `<?php return json_decode('${JSON.stringify(config)}', true);`);
  await writeFile(fixture, `<?php
function curl_init($url) { return (object) ['url' => $url]; }
function curl_setopt_array($handle, $options) { $handle->options = $options; return true; }
function curl_exec($handle) {
    $prefix = 'https://api.telegram.org/bot123456:synthetic_fixture_credentials/';
    $method = str_starts_with($handle->url, $prefix) ? substr($handle->url, strlen($prefix)) : '';
    if (!in_array($method, ['sendMessage', 'answerCallbackQuery', 'editMessageReplyMarkup'], true)) {
        throw new RuntimeException('unexpected Telegram URL');
    }
    $payload = json_decode($handle->options[CURLOPT_POSTFIELDS], true);
    if ($method !== 'sendMessage') {
        file_put_contents(getenv('BAZILIC_FIXTURE_ACTION_LOG'), json_encode(['method' => $method, 'payload' => $payload]) . "\\n", FILE_APPEND | LOCK_EX);
        $handle->status = 200;
        return '{"ok":true,"result":true}';
    }
    $log = getenv('BAZILIC_FIXTURE_LOG');
    $attempt = count(file($log, FILE_IGNORE_NEW_LINES)) + 1;
    file_put_contents($log, json_encode($payload, JSON_UNESCAPED_UNICODE) . "\\n", FILE_APPEND | LOCK_EX);
    $modeFile = getenv('BAZILIC_FIXTURE_MODE_FILE');
    $mode = is_string($modeFile) && is_file($modeFile) ? trim((string) file_get_contents($modeFile)) : '';
    if ($mode === '500') {
        $handle->status = 500;
        return '{"ok":false,"error_code":500,"description":"Internal Server Error"}';
    }
    if ($mode === '403') {
        $handle->status = 403;
        return '{"ok":false,"error_code":403,"description":"Forbidden"}';
    }
    if ($mode === '200') {
        $handle->status = 200;
        return json_encode(['ok' => true, 'result' => ['message_id' => 500 + $attempt]]);
    }
    $handle->status = $attempt === 2 ? 429 : 200;
    usleep(120000);
    return $handle->status === 429
        ? '{"ok":false,"error_code":429,"parameters":{"retry_after":180}}'
        : json_encode(['ok' => true, 'result' => ['message_id' => 500 + $attempt]]);
}
function curl_getinfo($handle, $option) { return $handle->status; }
`);
  await writeFile(log, '');
  await writeFile(actionLog, '');

  server = spawn(php, [...simulatedTelegram, '-S', '127.0.0.1:0', '-t', web], {
    env: phpEnv,
    stdio: ['ignore', 'ignore', 'pipe'],
  });
  const endpoint = await new Promise((resolve, reject) => {
    const timeout = setTimeout(() => reject(new Error('PHP test server failed to start')), 5000);
    const stop = (error) => { clearTimeout(timeout); reject(error); };
    server.once('error', stop);
    server.once('exit', (code) => stop(new Error(`PHP test server exited with ${code}`)));
    let output = '';
    server.stderr.on('data', (chunk) => {
      output = (output + chunk).slice(-2048);
      const match = output.match(/\(http:\/\/127\.0\.0\.1:(\d+)\) started/);
      if (match) {
        clearTimeout(timeout);
        resolve(`http://127.0.0.1:${match[1]}/booking.php`);
      }
    });
  });
  const request = (body, headers = {}) => fetch(endpoint, {
    method: 'POST', body: JSON.stringify(body),
    headers: { 'Content-Type': 'application/json', 'X-HTTPS': '1', Origin: origin, ...headers },
  });
  const booking = {
    requestId: randomUUID(), house: 'Оба дома (вся территория 2 300 м²)', checkin: '2090-07-01',
    checkout: '2090-07-03', name: 'Тест Бронирования', phone: '+7 (999) 000-00-00',
    addons: ['Банный чан на дровах'], website: '', chat_id: '4321',
  };
  const manage = (...args) => exec(php, [...simulatedTelegram, join(app, 'manage.php'), ...args], { env: phpEnv });
  const status = async (id) => JSON.parse((await manage('booking-status', String(id))).stdout);
  const messages = async () => (await readFile(log, 'utf8')).trim().split('\n').filter(Boolean).map((line) => JSON.parse(line));

  const preflight = (value) => fetch(endpoint, { method: 'OPTIONS', headers: {
    'X-HTTPS': '1', Origin: value, 'Access-Control-Request-Method': 'POST',
    'Access-Control-Request-Headers': 'content-type',
  } });
  const approved = await preflight(origin);
  assert.equal(approved.status, 204);
  assert.equal(approved.headers.get('access-control-allow-origin'), origin);
  assert.equal(approved.headers.get('access-control-allow-methods'), 'POST');
  assert.match(approved.headers.get('access-control-allow-headers'), /content-type/i);
  const rejected = await preflight('https://staging.bazilic63.ru');
  assert.equal(rejected.status, 403);
  assert.equal(rejected.headers.get('access-control-allow-origin'), null);
  assert.equal((await request(booking, { 'X-HTTPS': '0' })).status, 403);
  assert.equal((await request(booking, { 'Content-Type': 'text/plain' })).status, 415);
  assert.equal((await request({ ...booking, website: 'bot' })).status, 422);
  assert.equal((await request({ ...booking, name: 'а'.repeat(3000) })).status, 413);
  assert.deepEqual(await messages(), []);

  const delivery = await request(booking);
  assert.equal(delivery.status, 202);
  assert.equal(delivery.headers.get('access-control-allow-origin'), origin);
  assert.equal(delivery.headers.get('cache-control'), 'no-store');
  assert.deepEqual(await delivery.json(), { ok: true, status: 'accepted', requestId: booking.requestId });
  assert.equal((await request({ ...booking, requestId: booking.requestId.toUpperCase() })).status, 202);
  assert.equal((await request({ ...booking, name: 'Другой тест' })).status, 409);
  const receipt = await status(booking.requestId);
  assert.equal(receipt.status, 'delivered');
  assert.equal(receipt.telegramMessageId, 501);
  assert.equal(receipt.attempts, 1);
  assert.deepEqual(await status(501), receipt);
  assert.doesNotMatch(JSON.stringify(receipt), /Бронирования|79990000000/);

  const callback = { ...booking, requestId: randomUUID(), contactMethod: 'callback' };
  assert.equal((await request(callback)).status, 202);
  const queued = await status(callback.requestId);
  assert.equal(queued.status, 'queued');
  assert.equal(queued.attempts, 1);
  assert.ok(Date.parse(queued.nextAttemptAt) - Date.now() >= 175000);
  await manage('retry');
  assert.equal((await request(callback)).status, 202);
  assert.equal((await messages()).length, 2);
  const query = async (code) => (await exec(php, ['-r', `$db = new PDO('sqlite:' . $argv[1]); ${code}`, database])).stdout;
  await query('$db->exec("UPDATE deliveries SET due = 0 WHERE sent IS NULL");');
  await Promise.all([manage('retry'), manage('retry')]);
  const sent = await messages();
  assert.equal(sent.length, 3);
  assert.equal(sent[1].text, sent[2].text);
  assert.equal(sent[1].chat_id, sent[2].chat_id);
  assert.ok(sent.every((entry) => entry.chat_id === config.admin_chat_id && !('direct_messages_topic_id' in entry)));
  assert.match(sent[0].text, /с сайта БАЗИЛИК/);
  assert.match(sent[1].text, /перезвонить/);
  assert.match(sent[1].text, /\+79990000000/);
  assert.match(sent[0].text, new RegExp(booking.requestId));
  const initialButtons = sent[0].reply_markup.inline_keyboard.flat();
  const claim = initialButtons.find((button) => button.callback_data?.startsWith('booking:claim:'));
  const call = initialButtons.find((button) => button.url);
  assert.ok(claim, 'The delivered notification contains a claim action');
  assert.match(call?.url ?? '', /^https:\/\/telegram\.bazilic63\.ru\/call\.php#[a-zA-Z0-9_-]+$/);
  assert.doesNotMatch(call.url, /79990000000/);

  const actionMessages = async () => (await readFile(actionLog, 'utf8')).trim().split('\n').filter(Boolean).map((line) => JSON.parse(line));
  let actionId = 999;
  const press = (data, actor = Number(config.admin_user_id), chat = Number(config.admin_chat_id)) => {
    const id = ++actionId;
    const update = { update_id: id, callback_query: {
      id: String(id), from: { id: actor, is_bot: false }, data,
      message: { message_id: 501, date: Math.floor(Date.now() / 1000), chat: { id: chat, type: 'supergroup' } },
    } };
    return fetch(new URL('/webhook.php', endpoint), { method: 'POST', body: JSON.stringify(update), headers: {
      'X-HTTPS': '1', 'Content-Type': 'application/json', 'X-Telegram-Bot-Api-Secret-Token': config.webhook_secret,
    } });
  };
  assert.equal((await press(claim.callback_data, 4321)).status, 204);
  assert.equal((await press(claim.callback_data, Number(config.admin_user_id), -1009999999999)).status, 204);
  assert.equal((await actionMessages()).filter(({ method }) => method === 'editMessageReplyMarkup').length, 0);
  assert.equal((await press(claim.callback_data)).status, 204);
  const edits = () => actionMessages().then((actions) => actions.filter(({ method }) => method === 'editMessageReplyMarkup').map(({ payload }) => payload));
  const claimed = (await edits()).at(-1);
  assert.equal(String(claimed?.chat_id), config.admin_chat_id);
  assert.equal(claimed?.message_id, 501);
  const actions = claimed.reply_markup.inline_keyboard.flat();
  assert.equal(actions.find((button) => button.url)?.url, call.url);
  const confirm = actions.find((button) => button.callback_data?.startsWith('booking:confirmed:'));
  const decline = actions.find((button) => button.callback_data?.startsWith('booking:declined:'));
  assert.ok(confirm && decline, 'A claimed booking exposes both explicit decisions');
  assert.equal((await press(confirm.callback_data)).status, 204);
  const confirmed = (await edits()).at(-1);
  assert.match(JSON.stringify(confirmed.reply_markup), /подтверждена/i);
  assert.equal((await press(decline.callback_data)).status, 204);
  assert.deepEqual((await edits()).at(-1), confirmed);
  assert.equal((await status(callback.requestId)).telegramMessageId, 503);
  assert.equal(await query('echo $db->query("SELECT COUNT(*) FROM leads WHERE payload IS NOT NULL")->fetchColumn();'), '0');
  const guestState = await exec(php, ['-r', 'echo (new PDO("sqlite:" . $argv[1]))->query("SELECT COUNT(*) FROM outbox")->fetchColumn();', join(directory, 'state.sqlite')]);
  assert.equal(guestState.stdout, '0');
  await query('$db->exec("UPDATE leads SET completed = 1");');
  await manage('retry');
  await assert.rejects(manage('booking-status', booking.requestId), { code: 3 });
  await assert.rejects(manage('booking-status', '501'), { code: 3 });

  const latest = { ...booking, requestId: randomUUID() };
  for (const body of [{ ...booking, requestId: randomUUID() }, { ...booking, requestId: randomUUID() }, latest]) {
    assert.equal((await request(body)).status, 202);
  }
  const limited = await request({ ...booking, requestId: randomUUID() });
  assert.equal(limited.status, 429);
  assert.equal(limited.headers.get('retry-after'), '3600');
  assert.equal((await request(latest)).status, 202);
  assert.equal((await messages()).length, 6);

  // Per-row corrupted payload isolation: malformed row dead-letters without blocking valid row in the same batch.
  await writeFile(log, '');
  await writeFile(errorLog, '');
  await query('$db->exec("DELETE FROM recent");');
  await writeFile(modeFile, '500');
  const validAfterCorrupt = { ...booking, requestId: randomUUID(), name: 'Гость Изоляции' };
  assert.equal((await request(validAfterCorrupt)).status, 202);
  const corruptId = randomUUID();
  await exec(php, ['-r', `
    $db = new PDO('sqlite:' . $argv[1]);
    $now = time();
    $db->prepare("INSERT INTO leads (id, digest, received, payload) VALUES (?, 'bad', ?, '{broken-json')")->execute([$argv[2], $now - 100]);
    $db->prepare("INSERT INTO deliveries (lead_id, channel, due) VALUES (?, 'telegram', 0)")->execute([$argv[2]]);
    $db->prepare("UPDATE deliveries SET due = 0 WHERE lead_id = ?")->execute([$argv[3]]);
  `, database, corruptId, validAfterCorrupt.requestId]);
  await writeFile(modeFile, '200');
  await manage('retry');
  const corruptStatus = await status(corruptId);
  assert.equal(corruptStatus.status, 'failed');
  assert.equal(corruptStatus.attempts, 1);
  assert.equal(await query(`echo $db->query("SELECT COALESCE(payload, 'NULL') FROM leads WHERE id = '${corruptId}'")->fetchColumn();`), 'NULL');
  assert.equal((await status(validAfterCorrupt.requestId)).status, 'delivered');
  const afterCorruptMsgs = await messages();
  assert.ok(afterCorruptMsgs.some((entry) => entry.text === `Заявка №${corruptId} не доставлена в Telegram после 1 попыток`));
  assert.ok(afterCorruptMsgs.some((entry) => entry.text.includes(validAfterCorrupt.requestId)));
  const errContent = await readFile(errorLog, 'utf8');
  assert.match(errContent, new RegExp(corruptId));
  assert.doesNotMatch(errContent, /Гость Изоляции|Бронирования|79990000000/);

  // 7-attempt transient failure cutoff wipes PII, clears open count, and sends non-PII admin alert.
  await writeFile(log, '');
  await query('$db->exec("DELETE FROM recent");');
  await writeFile(modeFile, '500');
  const exhaustedLead = { ...booking, requestId: randomUUID(), name: 'Семь Попыток', phone: '+79990000002' };
  assert.equal((await request(exhaustedLead)).status, 202);
  assert.equal((await status(exhaustedLead.requestId)).status, 'queued');
  for (let i = 2; i <= 6; i++) {
    await query(`$db->exec("UPDATE deliveries SET due = 0 WHERE lead_id = '${exhaustedLead.requestId}'");`);
    await manage('retry');
    const queuedStep = await status(exhaustedLead.requestId);
    assert.equal(queuedStep.status, 'queued');
    assert.equal(queuedStep.attempts, i);
  }
  assert.equal(await query(`echo $db->query("SELECT payload IS NOT NULL FROM leads WHERE id = '${exhaustedLead.requestId}'")->fetchColumn();`), '1');
  await query(`$db->exec("UPDATE deliveries SET due = 0 WHERE lead_id = '${exhaustedLead.requestId}'");`);
  await manage('retry');
  const failedStatus = await status(exhaustedLead.requestId);
  assert.equal(failedStatus.status, 'failed');
  assert.equal(failedStatus.attempts, 7);
  assert.equal(await query(`echo $db->query("SELECT COALESCE(payload, 'NULL') || ':' || COALESCE(completed, 0) FROM leads WHERE id = '${exhaustedLead.requestId}'")->fetchColumn();`).then((s) => s.startsWith('NULL:') && !s.endsWith(':0')), true);
  const deadMsgs = await messages();
  const alertMsg = deadMsgs.at(-1)?.text ?? '';
  assert.equal(alertMsg, `Заявка №${exhaustedLead.requestId} не доставлена в Telegram после 7 попыток`);
  assert.doesNotMatch(alertMsg, /Семь Попыток|79990000002/);

  // Permanent 403 error stops on attempt 1 and wipes PII immediately.
  await writeFile(log, '');
  await writeFile(modeFile, '403');
  const permLead = { ...booking, requestId: randomUUID(), name: 'Запрет Доступа', phone: '+79990000003' };
  assert.equal((await request(permLead)).status, 202);
  const permStatus = await status(permLead.requestId);
  assert.equal(permStatus.status, 'failed');
  assert.equal(permStatus.attempts, 1);
  assert.equal(await query(`echo $db->query("SELECT COALESCE(payload, 'NULL') FROM leads WHERE id = '${permLead.requestId}'")->fetchColumn();`), 'NULL');
  assert.equal((await messages()).at(-1)?.text, `Заявка №${permLead.requestId} не доставлена в Telegram после 1 попыток`);

  // 500 dead-lettered leads do not block intake; 500 stale uncompleted leads block until manage('retry') prunes them.
  await writeFile(modeFile, '200');
  await query('$db->exec("DELETE FROM recent");');
  await exec(php, ['-r', `
    $db = new PDO('sqlite:' . $argv[1]);
    $now = time();
    $db->beginTransaction();
    $insL = $db->prepare("INSERT INTO leads (id, digest, received, payload, completed) VALUES (?, 'd', ?, NULL, ?)");
    $insD = $db->prepare("INSERT INTO deliveries (lead_id, channel, attempts, due, failed) VALUES (?, 'telegram', 7, ?, ?)");
    for ($i = 0; $i < 500; $i++) {
      $id = sprintf('10000000-0000-4000-8000-%012d', $i);
      $insL->execute([$id, $now, $now]);
      $insD->execute([$id, $now, $now]);
    }
    $db->commit();
  `, database]);
  assert.equal((await request({ ...booking, requestId: randomUUID() })).status, 202);

  await exec(php, ['-r', `
    $db = new PDO('sqlite:' . $argv[1]);
    $stale = time() - 604801;
    $db->beginTransaction();
    $insL = $db->prepare("INSERT INTO leads (id, digest, received, payload, completed) VALUES (?, 'd', ?, '{}', NULL)");
    $insD = $db->prepare("INSERT INTO deliveries (lead_id, channel, due) VALUES (?, 'telegram', ?)");
    for ($i = 0; $i < 500; $i++) {
      $id = sprintf('20000000-0000-4000-8000-%012d', $i);
      $insL->execute([$id, $stale]);
      $insD->execute([$id, $stale]);
    }
    $db->commit();
  `, database]);
  assert.equal((await request({ ...booking, requestId: randomUUID() })).status, 503);
  await manage('retry');
  assert.equal((await request({ ...booking, requestId: randomUUID() })).status, 202);

  console.log('Production booking: HTTPS and CORS, validation, idempotency, private dispatch, receipts, retry and payload cleanup verified');
} finally {
  if (server?.pid && server.exitCode === null && server.signalCode === null) {
    const exit = once(server, 'exit');
    server.kill();
    await exit;
  }
  await rm(root, { recursive: true, force: true });
}
