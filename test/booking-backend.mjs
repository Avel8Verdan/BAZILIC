import assert from 'node:assert/strict';
import { execFile, spawn } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { once } from 'node:events';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';
import { createContext, runInContext } from 'node:vm';

const exec = promisify(execFile);
const php = process.env.PHP_BINARY || 'php';
const privateDir = await mkdtemp(join(tmpdir(), 'bazilic-booking-test-'));
const publicRoot = fileURLToPath(new URL('../dist-staging/', import.meta.url));
const worker = fileURLToPath(new URL('../staging/server/deliver-leads.php', import.meta.url));
const origin = 'https://staging.bazilic63.ru';
const testConfig = `<?php return [
    'origin' => '${origin}', 'rate_key' => '${'a'.repeat(64)}',
    'telegram' => ['token' => '123456:synthetic_test_credentials', 'chat_id' => '-1001234567890'],
    'sheets' => ['url' => 'https://script.google.com/macros/s/test_release/exec', 'secret' => '${'b'.repeat(64)}'],
];`;
let server;

try {
  await writeFile(join(privateDir, 'config.php'), testConfig, { mode: 0o600 });
  server = spawn(php, ['-S', '127.0.0.1:0', '-t', publicRoot], {
    env: { ...process.env, BAZILIC_LEAD_DIRECTORY: privateDir },
    stdio: ['ignore', 'ignore', 'pipe'],
  });
  const base = await new Promise((resolve, reject) => {
    const timer = setTimeout(() => reject(new Error('PHP preview did not start')), 5000);
    const fail = (error) => { clearTimeout(timer); reject(error); };
    let output = '';
    server.once('error', fail);
    server.once('exit', (code) => fail(new Error(`PHP preview exited with code ${code}`)));
    server.stderr.on('data', (data) => {
      output = (output + data.toString()).slice(-1024);
      const match = output.match(/\(http:\/\/127\.0\.0\.1:(\d+)\) started/);
      if (match) {
        clearTimeout(timer);
        resolve(`http://127.0.0.1:${match[1]}`);
      }
    });
  });

  const lead = {
    requestId: randomUUID(), house: 'Дом 01 — с двумя спальнями для семьи (75 м²) — от 12 900 ₽',
    checkin: '2090-06-08', checkout: '2090-06-11',
    name: 'Проверка БАЗИЛИК', phone: '+7 (999) 000-00-00', addons: ['Банный чан на дровах'],
  };
  const path = `${base}/api/booking.php`;
  async function post(data, headers = {}) {
    return fetch(path, {
      method: 'POST', headers: { 'Content-Type': 'application/json', 'X-HTTPS': '1', Origin: origin, ...headers },
      body: JSON.stringify(data), signal: AbortSignal.timeout(5000),
    });
  }
  async function expectStatus(response, status, result) {
    assert.equal(response.status, status);
    assert.equal(response.headers.get('cache-control'), 'no-store');
    assert.equal(response.headers.get('x-robots-tag'), 'noindex, nofollow');
    assert.deepEqual(await response.json(), result);
  }

  await expectStatus(await fetch(path), 405, { ok: false, error: 'method' });
  await expectStatus(await post(lead, { 'Content-Type': 'text/plain' }), 415, { ok: false, error: 'content_type' });
  await expectStatus(await post(lead, { 'X-HTTPS': '0' }), 403, { ok: false, error: 'https' });
  await expectStatus(await post(lead, { Origin: 'https://preview.example' }), 403, { ok: false, error: 'origin' });
  await expectStatus(await post({ ...lead, checkout: lead.checkin }), 422, { ok: false, error: 'dates' });
  await expectStatus(await post({ ...lead, phone: '123' }), 422, { ok: false, error: 'phone' });
  for (const contactMethod of [null, 'phone', ['callback']]) {
    await expectStatus(await post({ ...lead, contactMethod }), 422, { ok: false, error: 'contactMethod' });
  }
  await expectStatus(await post(lead), 202, { ok: true, status: 'accepted' });
  await expectStatus(await post({ ...lead, contactMethod: 'message' }), 202, { ok: true, status: 'accepted' });
  await expectStatus(await post({ ...lead, name: 'Другой гость' }), 409, { ok: false, error: 'conflict' });
  await expectStatus(await post({ ...lead, contactMethod: 'callback' }), 409, { ok: false, error: 'conflict' });
  const callback = { ...lead, requestId: randomUUID(), contactMethod: 'callback' };
  await expectStatus(await post(callback), 202, { ok: true, status: 'accepted' });
  await expectStatus(await post(callback), 202, { ok: true, status: 'accepted' });
  assert.equal((await fetch(`${base}/api/leads.php`)).status, 404);

  const { stdout } = await exec(php, ['-r', `
    require $argv[1];
    $directory = $argv[2];
    $db = bazilic_lead_db($directory);
    $config = bazilic_lead_config($directory);
    $received = (int) $db->query('SELECT COUNT(*) FROM leads')->fetchColumn();
    $messages = [];
    $first = bazilic_process_queue($db, $config, function ($url, $body, $redirects) use (&$messages) {
      $host = parse_url($url, PHP_URL_HOST);
      if ($host !== 'api.telegram.org') return false;
      $messages[] = [$body['text'], $redirects];
      return true;
    });
    $pendingPayloads = (int) $db->query('SELECT COUNT(*) FROM leads WHERE payload IS NOT NULL')->fetchColumn();
    $duringBackoff = bazilic_process_queue($db, $config, fn() => throw new RuntimeException('Unexpected retry'));
    $db->exec('UPDATE deliveries SET due = 0');
    $sheetsRequests = [];
    $retry = bazilic_process_queue($db, $config, function ($url, $body, $redirects) use (&$sheetsRequests) {
      $sheetsRequests[] = [parse_url($url, PHP_URL_HOST), $body, $redirects];
      return true;
    });
    $retainedPayloads = (int) $db->query('SELECT COUNT(*) FROM leads WHERE payload IS NOT NULL')->fetchColumn();
    echo json_encode([$received, $first, $pendingPayloads, $duringBackoff, $retry, $messages, $sheetsRequests, $retainedPayloads], JSON_THROW_ON_ERROR);
  `, worker, privateDir], { timeout: 5000 });
  const [received, first, pending, backoff, retry, messages, sheetsRequests, retained] = JSON.parse(stdout);
  assert.deepEqual([received, first, pending, backoff, retry, retained], [
    2, { sent: 2, retry: 2 }, 2, { sent: 0, retry: 0 }, { sent: 2, retry: 0 }, 0,
  ]);
  assert.equal(messages.length, 2);
  assert.ok(messages.every(([message, redirects]) => message.includes('+79990000000') && !redirects));
  assert.match(messages.find(([message]) => message.includes(callback.requestId))[0], /перезвонить/i);
  assert.doesNotMatch(messages.find(([message]) => message.includes(lead.requestId))[0], /перезвонить/i);
  assert.equal(sheetsRequests.length, 2);
  assert.ok(sheetsRequests.every(([host, body, redirects]) => host === 'script.google.com'
    && body.lead.phone === '+79990000000' && redirects));
  const sheetsPayloads = new Map(sheetsRequests.map(([, body]) => [body.lead.requestId, body]));
  assert.equal(sheetsPayloads.get(callback.requestId).lead.contactMethod, 'callback');
  assert.equal(sheetsPayloads.get(lead.requestId).lead.contactMethod, undefined);
  await verifySheetsRows(sheetsPayloads, lead.requestId, callback.requestId);
  console.log('Booking API: validation, same-origin receipts, callback delivery, idempotency, retry and personal-data cleanup verified');
} finally {
  if (server?.pid && server.exitCode === null && server.signalCode === null) {
    const exit = once(server, 'exit');
    server.kill();
    await exit;
  }
  await rm(privateDir, { recursive: true, force: true });
}

async function verifySheetsRows(payloads, originalId, callbackId) {
  const existingHeaders = ['ID', 'Дата заявки (UTC)', 'Дом', 'Заезд', 'Выезд', 'Имя', 'Телефон', 'Дополнительно', 'Заметки'];
  const existingRow = ['existing', '', '', '', '', '', '', '', 'Вручную добавленная заметка'];
  const rows = [[...existingHeaders], [...existingRow]];
  let maxColumns = existingHeaders.length;
  const sheet = {
    getLastRow: () => rows.length,
    getLastColumn: () => Math.max(...rows.map((row) => row.length)),
    getMaxColumns: () => maxColumns,
    insertColumnsAfter(column, count) {
      assert.equal(column, maxColumns);
      maxColumns += count;
    },
    getRange(row, column, height = 1, width = 1) {
      assert.ok(column + width - 1 <= maxColumns);
      return {
        createTextFinder(value) {
          return {
            matchEntireCell: () => ({ findNext: () => rows.slice(row - 1, row - 1 + height)
              .find((entry) => entry[column - 1] === value) }),
          };
        },
        getDisplayValues: () => [rows[row - 1].slice(column - 1, column - 1 + width)],
        setValue(value) { rows[row - 1][column - 1] = value; },
        setNumberFormat: () => ({ setValues([values]) { rows[row - 1] = [...values]; } }),
      };
    },
  };
  const context = createContext({
    PropertiesService: { getScriptProperties: () => ({ getProperty: (key) => key === 'BAZILIC_SECRET' ? 'b'.repeat(64) : 'fixture' }) },
    LockService: { getScriptLock: () => ({ waitLock() {}, releaseLock() {} }) },
    SpreadsheetApp: { openById: () => ({ getSheetByName: () => sheet }), flush() {} },
    ContentService: { MimeType: { JSON: 'json' }, createTextOutput: (output) => ({ setMimeType: () => output }) },
  });
  const source = await readFile(new URL('../staging/server/sheets-webhook.gs', import.meta.url), 'utf8');
  runInContext(source, context);
  for (const requestId of [originalId, callbackId, callbackId]) {
    context.event = { postData: { contents: JSON.stringify(payloads.get(requestId)) } };
    assert.deepEqual(JSON.parse(runInContext('doPost(event)', context)), { ok: true });
  }
  assert.deepEqual(rows[0], [...existingHeaders, 'Способ связи']);
  assert.deepEqual(rows[1], existingRow);
  assert.equal(rows[2][0], originalId);
  assert.equal(rows[2][9], '');
  assert.equal(rows[3][0], callbackId);
  assert.equal(rows[3][8], '');
  assert.equal(rows[3][9], 'Перезвонить');
  assert.equal(rows.length, 4);
}
