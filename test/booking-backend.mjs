import assert from 'node:assert/strict';
import { execFile, spawn } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { mkdtemp, rm, writeFile } from 'node:fs/promises';
import { once } from 'node:events';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';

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
  await expectStatus(await post(lead), 202, { ok: true, status: 'accepted' });
  await expectStatus(await post(lead), 202, { ok: true, status: 'accepted' });
  await expectStatus(await post({ ...lead, name: 'Другой гость' }), 409, { ok: false, error: 'conflict' });
  assert.equal((await fetch(`${base}/api/leads.php`)).status, 404);

  const { stdout } = await exec(php, ['-r', `
    require $argv[1];
    $directory = $argv[2];
    $db = bazilic_lead_db($directory);
    $config = bazilic_lead_config($directory);
    $received = (int) $db->query('SELECT COUNT(*) FROM leads')->fetchColumn();
    $deliveries = [];
    $first = bazilic_process_queue($db, $config, function ($url, $body, $redirects) use (&$deliveries) {
      $host = parse_url($url, PHP_URL_HOST);
      if ($host !== 'api.telegram.org') return false;
      $deliveries[] = [$host, str_contains($body['text'], '+79990000000'), $redirects];
      return true;
    });
    $pendingPayloads = (int) $db->query('SELECT COUNT(*) FROM leads WHERE payload IS NOT NULL')->fetchColumn();
    $duringBackoff = bazilic_process_queue($db, $config, fn() => throw new RuntimeException('Unexpected retry'));
    $db->exec('UPDATE deliveries SET due = 0');
    $retry = bazilic_process_queue($db, $config, function ($url, $body, $redirects) use (&$deliveries) {
      $deliveries[] = [parse_url($url, PHP_URL_HOST), $body['lead']['phone'] === '+79990000000', $redirects];
      return true;
    });
    $retainedPayloads = (int) $db->query('SELECT COUNT(*) FROM leads WHERE payload IS NOT NULL')->fetchColumn();
    echo json_encode([$received, $first, $pendingPayloads, $duringBackoff, $retry, $deliveries, $retainedPayloads], JSON_THROW_ON_ERROR);
  `, worker, privateDir], { timeout: 5000 });
  assert.deepEqual(JSON.parse(stdout), [
    1, { sent: 1, retry: 1 }, 1, { sent: 0, retry: 0 }, { sent: 1, retry: 0 },
    [['api.telegram.org', true, false], ['script.google.com', true, true]], 0,
  ]);
  console.log('Booking API: validation, same-origin receipts, idempotency, retry and personal-data cleanup verified');
} finally {
  if (server?.pid && server.exitCode === null && server.signalCode === null) {
    const exit = once(server, 'exit');
    server.kill();
    await exit;
  }
  await rm(privateDir, { recursive: true, force: true });
}
