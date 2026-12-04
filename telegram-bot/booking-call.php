<?php

declare(strict_types=1);

const BAZILIC_BOOKING_CALL_CONTEXT = 'bazilic/booking-call/v1';

function bazilic_booking_call_key(array $config): string
{
    $secret = $config['webhook_secret'] ?? null;
    if (!is_string($secret) || preg_match('/\A[A-Za-z0-9_-]{32,256}\z/', $secret) !== 1) {
        throw new RuntimeException('Booking call secret is missing');
    }

    return hash_hmac('sha256', BAZILIC_BOOKING_CALL_CONTEXT . '/key', $secret, true);
}

function bazilic_booking_call_valid_phone(string $phone): bool
{
    return preg_match('/\A\+?[0-9]{7,15}\z/', $phone) === 1;
}

function bazilic_booking_call_url(string $phone, array $config): string
{
    if (!bazilic_booking_call_valid_phone($phone)) {
        throw new InvalidArgumentException('Invalid booking phone');
    }

    $nonce = random_bytes(12);
    // The fixed-width payload contains a four-byte expiry and a padded number.
    $payload = pack('N', time() + 7 * 86400) . str_pad($phone, 16);
    $sealed = openssl_encrypt(
        $payload, 'aes-256-gcm', bazilic_booking_call_key($config), OPENSSL_RAW_DATA,
        $nonce, $tag, BAZILIC_BOOKING_CALL_CONTEXT, 16
    );
    if ($sealed === false) {
        throw new RuntimeException('Booking call seal failed');
    }

    // 48 bytes encode to 64 characters without Base64 padding.
    $token = strtr(base64_encode($nonce . $tag . $sealed), '+/', '-_');
    return 'https://telegram.bazilic63.ru/call.php#' . $token;
}

function bazilic_booking_call_phone(string $token, array $config, ?int $now = null): ?string
{
    if (preg_match('/\A[A-Za-z0-9_-]{64}\z/', $token) !== 1) {
        return null;
    }
    $decoded = base64_decode(strtr($token, '-_', '+/'), true);
    if ($decoded === false) {
        return null;
    }

    $payload = openssl_decrypt(
        substr($decoded, 28), 'aes-256-gcm', bazilic_booking_call_key($config), OPENSSL_RAW_DATA,
        substr($decoded, 0, 12), substr($decoded, 12, 16), BAZILIC_BOOKING_CALL_CONTEXT
    );
    if ($payload === false || strlen($payload) !== 20) {
        return null;
    }
    $expiry = unpack('N', $payload)[1];
    $phone = rtrim(substr($payload, 4), ' ');
    return $expiry > ($now ?? time()) && bazilic_booking_call_valid_phone($phone) ? $phone : null;
}
