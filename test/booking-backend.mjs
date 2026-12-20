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

  const exampleConfig = await readFile(new URL('../staging/server/config.example.php', import.meta.url), 'utf8');
  assert.match(exampleConfig, /'origin'\s*=>\s*'https:\/\/staging\.bazilic63\.ru'/);
  assert.doesNotMatch(exampleConfig, /bazilik/);

  // CLI worker without BAZILIC_LEAD_DIRECTORY fails cleanly (no config in staging/server/).
  await assert.rejects(
    exec(php, [worker], { env: { ...process.env, BAZILIC_LEAD_DIRECTORY: '' }, timeout: 5000 }),
    (error) => error.code === 1 && /BAZILIC delivery worker unavailable/.test(error.stderr),
  );

  // CLI worker honors BAZILIC_LEAD_DIRECTORY, isolates malformed payloads, and writes no PII to error_log.
  const cliErrLog = join(privateDir, 'cli-errors.log');
  const corruptId = randomUUID();
  const isolatedValid = { ...lead, requestId: randomUUID() };
  await exec(php, ['-r', `
    require $argv[1];
    $db = bazilic_lead_db($argv[2]);
    $now = time();
    $db->prepare("INSERT INTO leads (id, digest, received, payload) VALUES (?, 'd', ?, '{corrupt')")->execute([$argv[3], $now - 10]);
    $db->prepare("INSERT INTO deliveries (lead_id, channel, due) VALUES (?, 'telegram', 0)")->execute([$argv[3]]);
  `, worker, privateDir, corruptId], { timeout: 5000 });
  const { stderr: cliStderr } = await exec(php, ['-d', `error_log=${cliErrLog}`, worker], {
    env: { ...process.env, BAZILIC_LEAD_DIRECTORY: privateDir },
    timeout: 5000,
  });
  assert.equal(cliStderr, '');
  const cliLogContent = await readFile(cliErrLog, 'utf8');
  assert.match(cliLogContent, new RegExp(corruptId));
  assert.doesNotMatch(cliLogContent, /Проверка|79990000000/);

  // Verify bazilic_post_json HTTP 429 retry_after (<= 86400), 403 permanent, and 500 transient classification.
  const curlFixture = join(privateDir, 'curl-fixture.php');
  await writeFile(curlFixture, `<?php
function curl_init($url) { return (object) ['url' => $url, 'options' => []]; }
function curl_setopt_array($handle, $options) { $handle->options = $options; return true; }
function curl_exec($handle) {
    $case = getenv('BAZILIC_CURL_CASE');
    if ($case === '429-180') {
        $handle->status = 429;
        return '{"ok":false,"error_code":429,"parameters":{"retry_after":180}}';
    }
    if ($case === '429-huge') {
        $handle->status = 429;
        return '{"ok":false,"error_code":429,"parameters":{"retry_after":200000}}';
    }
    if ($case === '403') {
        $handle->status = 403;
        return '{"ok":false,"error_code":403,"description":"Forbidden"}';
    }
    $handle->status = 500;
    return '{"ok":false,"error_code":500}';
}
function curl_getinfo($handle, $option) { return $handle->status; }
function curl_close($handle) {}
`);
  const postProbe = join(privateDir, 'post-json-probe.php');
  await writeFile(postProbe, '<?php require $argv[1]; echo json_encode(bazilic_post_json("https://api.telegram.org/botx/sendMessage", ["text" => "x"], false), JSON_THROW_ON_ERROR);');
  for (const [caseName, expected] of [
    ['429-180', { ok: false, retry: true, delay: 180, code: 429 }],
    ['429-huge', { ok: false, retry: true, delay: 86400, code: 429 }],
    ['403', { ok: false, retry: false, delay: 0, code: 403 }],
    ['500', { ok: false, retry: true, delay: 0, code: 500 }],
  ]) {
    const { stdout: postOut } = await exec(php, [
      '-d', 'disable_functions=curl_init,curl_setopt_array,curl_exec,curl_getinfo,curl_close',
      '-d', `auto_prepend_file=${curlFixture}`,
      postProbe,
      worker,
    ], { env: { ...process.env, BAZILIC_CURL_CASE: caseName }, timeout: 5000 });
    assert.deepEqual(JSON.parse(postOut), expected);
  }

  // Test 429 retry_after delay clamping, permanent 403 dead-letter, 7-attempt dead-letter cutoff, and 500-lead prune unblocking.
  const dlErrLog = join(privateDir, 'dl-errors.log');
  const permId = randomUUID();
  const maxTryId = randomUUID();
  const { stdout: resilienceOut } = await exec(php, ['-d', `error_log=${dlErrLog}`, '-r', `
    require $argv[1];
    $db = bazilic_lead_db($argv[2]);
    $config = bazilic_lead_config($argv[2]);
    $now = time();
    $lead = [
      'requestId' => $argv[3], 'house' => '${lead.house}', 'checkin' => '${lead.checkin}',
      'checkout' => '${lead.checkout}', 'name' => 'Отказ Тест', 'phone' => '+79990000001', 'addons' => [],
    ];
    bazilic_receive($db, $config, $lead, '192.0.2.50');
    // 429 with huge retry_after clamped to 86400 on telegram, permanent 403 on sheets.
    $step1 = bazilic_process_queue($db, $config, function ($url) {
      return str_contains($url, 'api.telegram.org')
        ? ['ok' => false, 'retry' => true, 'delay' => 200000, 'code' => 429]
        : ['ok' => false, 'retry' => false, 'delay' => 0, 'code' => 403];
    });
    $tgDue = (int) $db->query("SELECT due FROM deliveries WHERE lead_id = '{$argv[3]}' AND channel = 'telegram'")->fetchColumn();
    $shFailed = $db->query("SELECT failed FROM deliveries WHERE lead_id = '{$argv[3]}' AND channel = 'sheets'")->fetchColumn();
    $payloadWhileTgPending = $db->query("SELECT payload FROM leads WHERE id = '{$argv[3]}'")->fetchColumn();
    // Now telegram also hits permanent 401 -> lead is completed and PII wiped.
    $db->exec("UPDATE deliveries SET due = 0 WHERE lead_id = '{$argv[3]}'");
    $step2 = bazilic_process_queue($db, $config, fn() => ['ok' => false, 'retry' => false, 'delay' => 0, 'code' => 401]);
    $leadAfterPerm = $db->query("SELECT payload, completed FROM leads WHERE id = '{$argv[3]}'")->fetch(PDO::FETCH_ASSOC);

    // 7-attempt cutoff on transient 500 failure.
    $lead2 = array_replace($lead, ['requestId' => $argv[4]]);
    bazilic_receive($db, ['rate_key' => $config['rate_key'], 'telegram' => $config['telegram'], 'sheets' => null], $lead2, '192.0.2.51');
    for ($i = 1; $i <= 6; $i++) {
      $db->exec("UPDATE deliveries SET due = 0 WHERE lead_id = '{$argv[4]}'");
      $r = bazilic_process_queue($db, $config, fn() => ['ok' => false, 'retry' => true, 'delay' => 0, 'code' => 500]);
      if ($r['retry'] !== 1) throw new RuntimeException('Expected retry on attempt ' . $i);
    }
    $midRow = $db->query("SELECT payload IS NOT NULL AS has_payload, completed FROM leads WHERE id = '{$argv[4]}'")->fetch(PDO::FETCH_ASSOC);
    $db->exec("UPDATE deliveries SET due = 0 WHERE lead_id = '{$argv[4]}'");
    $step7 = bazilic_process_queue($db, $config, fn() => ['ok' => false, 'retry' => true, 'delay' => 0, 'code' => 500]);
    $after7 = $db->query("SELECT l.payload, l.completed, d.attempts, d.failed FROM leads l JOIN deliveries d ON d.lead_id = l.id WHERE l.id = '{$argv[4]}'")->fetch(PDO::FETCH_ASSOC);

    // 500 stale uncompleted leads lock site until bazilic_prune_leads() runs.
    $stale = $now - 604801;
    $db->beginTransaction();
    $insL = $db->prepare("INSERT INTO leads (id, digest, received, payload, completed) VALUES (?, 'd', ?, '{}', NULL)");
    $insD = $db->prepare("INSERT INTO deliveries (lead_id, channel, due) VALUES (?, 'telegram', ?)");
    for ($j = 0; $j < 500; $j++) {
      $sid = sprintf('00000000-0000-4000-8000-%012d', $j);
      $insL->execute([$sid, $stale]);
      $insD->execute([$sid, $stale]);
    }
    $db->commit();
    echo json_encode([
      'step1' => $step1, 'tgDueDelta' => $tgDue - $now, 'shFailed' => $shFailed !== null,
      'payloadWhileTgPending' => $payloadWhileTgPending !== null, 'step2' => $step2,
      'leadAfterPerm' => $leadAfterPerm, 'midRow' => $midRow, 'step7' => $step7, 'after7' => $after7,
    ], JSON_THROW_ON_ERROR);
  `, worker, privateDir, permId, maxTryId], { timeout: 5000 });
  const res = JSON.parse(resilienceOut);
  assert.deepEqual(res.step1, { sent: 0, retry: 1 });
  assert.ok(res.tgDueDelta >= 86395 && res.tgDueDelta <= 86405);
  assert.equal(res.shFailed, true);
  assert.equal(res.payloadWhileTgPending, true);
  assert.deepEqual(res.step2, { sent: 0, retry: 0 });
  assert.equal(res.leadAfterPerm.payload, null);
  assert.ok(Number(res.leadAfterPerm.completed) > 0);
  assert.equal(res.midRow.has_payload, 1);
  assert.equal(res.midRow.completed, null);
  assert.deepEqual(res.step7, { sent: 0, retry: 0 });
  assert.equal(res.after7.payload, null);
  assert.ok(Number(res.after7.completed) > 0);
  assert.equal(Number(res.after7.attempts), 7);
  assert.ok(Number(res.after7.failed) > 0);

  const dlLogContent = await readFile(dlErrLog, 'utf8');
  assert.match(dlLogContent, new RegExp(permId));
  assert.match(dlLogContent, new RegExp(maxTryId));
  assert.doesNotMatch(dlLogContent, /Отказ Тест|79990000001/);

  // 500 stale leads cause 503 until pruned, then booking succeeds again.
  await expectStatus(await post(isolatedValid), 503, { ok: false, error: 'unavailable' });
  await exec(php, ['-r', 'require $argv[1]; $db = bazilic_lead_db($argv[2]); bazilic_prune_leads($db, time());', worker, privateDir], { timeout: 5000 });
  await expectStatus(await post(isolatedValid), 202, { ok: true, status: 'accepted' });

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
