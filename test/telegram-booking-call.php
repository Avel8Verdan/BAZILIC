<?php

declare(strict_types=1);

$library = __DIR__ . '/../telegram-bot/booking-call.php';
if (!is_file($library)) {
    fwrite(STDERR, "Booking call URLs are not implemented.\n");
    exit(1);
}
require $library;

function expectCall(mixed $expected, mixed $actual, string $description): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($description);
    }
}

$config = ['webhook_secret' => 'synthetic-booking-call-test-secret'];
$otherConfig = ['webhook_secret' => 'different-booking-call-test-secret'];
$prefix = 'https://telegram.bazilic63.ru/call.php#';
$now = time();
foreach (['+12025550147', '1234567', '+123456789012345'] as $phone) {
    $url = bazilic_booking_call_url($phone, $config);
    expectCall(true, str_starts_with($url, $prefix), 'The token must live in the URL fragment');
    $token = substr($url, strlen($prefix));
    expectCall(1, preg_match('/\A[A-Za-z0-9_-]{64}\z/', $token), 'The token must have a fixed URL-safe format');
    expectCall(false, str_contains($url, $phone), 'The URL must conceal the submitted number');
    expectCall($phone, bazilic_booking_call_phone($token, $config, $now), 'A valid token must reveal its original number');
    expectCall($phone, bazilic_booking_call_phone($token, $config, $now + 6 * 86400), 'A link must remain valid for six days');
    expectCall(null, bazilic_booking_call_phone($token, $config, $now + 7 * 86400 + 5), 'An expired link must be rejected');
    expectCall(null, bazilic_booking_call_phone($token, $otherConfig, $now), 'A different webhook secret must fail authentication');
    $tampered = ($token[0] === 'A' ? 'B' : 'A') . substr($token, 1);
    expectCall(null, bazilic_booking_call_phone($tampered, $config, $now), 'A modified token must fail authentication');
    expectCall(null, bazilic_booking_call_phone($token . '=', $config, $now), 'A noncanonical token must be rejected');
    expectCall(false, $url === bazilic_booking_call_url($phone, $config), 'Sealing the same number must produce a fresh token');
}

foreach (['', '+123456', '+1234567890123456', '12025550147;1', '+1 202 555 0147', "+12025550147\n"] as $phone) {
    try {
        bazilic_booking_call_url($phone, $config);
        throw new RuntimeException('An invalid phone was accepted');
    } catch (InvalidArgumentException) {
        // The caller must provide the already validated and normalized number.
    }
}

echo "Booking call token checks passed.\n";
