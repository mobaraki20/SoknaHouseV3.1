<?php
declare(strict_types=1);

namespace Sokna\Local\Domain\Notifications;

use Throwable;

/**
 * First-party RFC 8291/8292 Web Push transport.
 *
 * It is called only from NotificationService's durable outbox worker, which is
 * already driven by SoknaRuntime. It owns no queue, scheduler or subscription
 * state and never forwards notification content to a separate Bridge service.
 */
final class WebPushSender
{
    private const EXACT_HOSTS = [
        'fcm.googleapis.com',
        'updates.push.services.mozilla.com',
        'push.services.mozilla.com',
        'web.push.apple.com',
        'notify.windows.com',
    ];

    public static function b64urlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    public static function b64urlDecode(string $value): string
    {
        $value = trim($value);
        if ($value === '' || preg_match('/^[A-Za-z0-9_-]+={0,2}$/D', $value) !== 1) {
            throw new \RuntimeException('push_encoding_invalid');
        }
        $value = rtrim(strtr($value, '-_', '+/'), '=');
        $padding = strlen($value) % 4;
        if ($padding !== 0) $value .= str_repeat('=', 4 - $padding);
        $decoded = base64_decode($value, true);
        if (!is_string($decoded)) throw new \RuntimeException('push_encoding_invalid');
        return $decoded;
    }

    public static function validSubject(string $subject): bool
    {
        $subject = trim($subject);
        if (preg_match('/^mailto:/i', $subject) === 1) {
            return filter_var(substr($subject, 7), FILTER_VALIDATE_EMAIL) !== false;
        }
        if (!filter_var($subject, FILTER_VALIDATE_URL)) return false;
        $parts = parse_url($subject);
        return is_array($parts)
            && strtolower((string)($parts['scheme'] ?? '')) === 'https'
            && !empty($parts['host'])
            && !isset($parts['user'])
            && !isset($parts['pass'])
            && !isset($parts['fragment']);
    }

    public static function generateKeyPair(): array
    {
        if (!function_exists('openssl_pkey_new') || !function_exists('openssl_sign')) {
            throw new \RuntimeException('push_crypto_unavailable');
        }
        $key = @openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);
        if ($key === false) throw new \RuntimeException('push_key_generation_failed');
        $privatePem = '';
        if (!@openssl_pkey_export($key, $privatePem) || $privatePem === '') {
            throw new \RuntimeException('push_key_export_failed');
        }
        $public = self::publicKeyFromPrivate($privatePem);
        return ['public_key' => $public, 'private_pem' => $privatePem];
    }

    public static function publicKeyFromPrivate(string $privatePem): string
    {
        $key = @openssl_pkey_get_private($privatePem);
        if ($key === false) throw new \RuntimeException('push_private_key_invalid');
        $details = @openssl_pkey_get_details($key);
        if (!is_array($details)
            || (int)($details['type'] ?? -1) !== OPENSSL_KEYTYPE_EC
            || (string)($details['ec']['curve_name'] ?? '') !== 'prime256v1') {
            throw new \RuntimeException('push_private_key_curve_invalid');
        }
        $x = $details['ec']['x'] ?? null;
        $y = $details['ec']['y'] ?? null;
        if (!is_string($x) || !is_string($y) || strlen($x) > 32 || strlen($y) > 32) {
            throw new \RuntimeException('push_private_key_invalid');
        }
        return self::b64urlEncode("\x04" . str_pad($x, 32, "\x00", STR_PAD_LEFT) . str_pad($y, 32, "\x00", STR_PAD_LEFT));
    }

    public static function validKeyPair(string $publicKey, string $privatePem): bool
    {
        try {
            $publicKey = rtrim(trim($publicKey), '=');
            if (preg_match('/^[A-Za-z0-9_-]{87}$/D', $publicKey) !== 1) return false;
            $raw = self::b64urlDecode($publicKey);
            if (strlen($raw) !== 65 || $raw[0] !== "\x04") return false;
            return hash_equals($publicKey, self::publicKeyFromPrivate($privatePem));
        } catch (Throwable) {
            return false;
        }
    }

    /** @return array{host:string,url:string,audience:string} */
    private static function endpoint(string $endpoint): array
    {
        if ($endpoint === '' || strlen($endpoint) > 3000
            || preg_match('/[\x00-\x20\x7f\\\\]/', $endpoint) === 1) {
            throw new \RuntimeException('push_endpoint_invalid');
        }
        $parts = parse_url($endpoint);
        if (!is_array($parts)
            || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
            || empty($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['fragment'])
            || (isset($parts['port']) && (int)$parts['port'] !== 443)) {
            throw new \RuntimeException('push_endpoint_invalid');
        }
        $host = strtolower(rtrim((string)$parts['host'], '.'));
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP) !== false
            || preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/D', $host) !== 1
            || preg_match('/(?:^|\.)(?:localhost|local|internal|test|invalid)$/D', $host) === 1) {
            throw new \RuntimeException('push_endpoint_host_invalid');
        }
        $allowed = in_array($host, self::EXACT_HOSTS, true)
            || str_ends_with($host, '.notify.windows.com');
        if (!$allowed) throw new \RuntimeException('push_endpoint_provider_unsupported');
        $path = (string)($parts['path'] ?? '/');
        if ($path === '') $path = '/';
        $url = 'https://' . $host . $path;
        if (isset($parts['query'])) $url .= '?' . (string)$parts['query'];
        if (strlen($url) > 3000) throw new \RuntimeException('push_endpoint_invalid');
        return ['host' => $host, 'url' => $url, 'audience' => 'https://' . $host];
    }

    private static function publicKeyPem(string $rawPoint): string
    {
        if (strlen($rawPoint) !== 65 || $rawPoint[0] !== "\x04") {
            throw new \RuntimeException('push_subscription_key_invalid');
        }
        $prefix = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200');
        if (!is_string($prefix)) throw new \RuntimeException('push_crypto_unavailable');
        return "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($prefix . $rawPoint), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
    }

    private static function hkdfExpand(string $prk, string $info, int $length): string
    {
        $output = '';
        $block = '';
        for ($counter = 1; strlen($output) < $length; $counter++) {
            $block = hash_hmac('sha256', $block . $info . chr($counter), $prk, true);
            $output .= $block;
        }
        return substr($output, 0, $length);
    }

    private static function derLength(string $der, int &$offset): int
    {
        if (!isset($der[$offset])) throw new \RuntimeException('push_signature_invalid');
        $length = ord($der[$offset++]);
        if (($length & 0x80) === 0) return $length;
        $count = $length & 0x7f;
        if ($count < 1 || $count > 4 || $offset + $count > strlen($der)) {
            throw new \RuntimeException('push_signature_invalid');
        }
        $length = 0;
        for ($i = 0; $i < $count; $i++) $length = ($length << 8) | ord($der[$offset++]);
        return $length;
    }

    private static function derToJose(string $der): string
    {
        $offset = 0;
        if (($der[$offset++] ?? '') !== "\x30") throw new \RuntimeException('push_signature_invalid');
        $sequenceLength = self::derLength($der, $offset);
        if ($sequenceLength !== strlen($der) - $offset) throw new \RuntimeException('push_signature_invalid');
        $parts = [];
        for ($i = 0; $i < 2; $i++) {
            if (($der[$offset++] ?? '') !== "\x02") throw new \RuntimeException('push_signature_invalid');
            $length = self::derLength($der, $offset);
            if ($length < 1 || $length > 33 || $offset + $length > strlen($der)) {
                throw new \RuntimeException('push_signature_invalid');
            }
            $part = ltrim(substr($der, $offset, $length), "\x00");
            $offset += $length;
            if (strlen($part) > 32) throw new \RuntimeException('push_signature_invalid');
            $parts[] = str_pad($part, 32, "\x00", STR_PAD_LEFT);
        }
        if ($offset !== strlen($der)) throw new \RuntimeException('push_signature_invalid');
        return $parts[0] . $parts[1];
    }

    private static function vapidJwt(string $audience, array $credentials, ?int $now = null): string
    {
        $privatePem = (string)($credentials['private_pem'] ?? '');
        $publicKey = rtrim(trim((string)($credentials['public_key'] ?? '')), '=');
        $subject = trim((string)($credentials['subject'] ?? ''));
        if (!self::validKeyPair($publicKey, $privatePem) || !self::validSubject($subject)) {
            throw new \RuntimeException('push_vapid_credentials_invalid');
        }
        $header = self::b64urlEncode(json_encode(['typ' => 'JWT', 'alg' => 'ES256'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $payload = self::b64urlEncode(json_encode([
            'aud' => $audience,
            'exp' => ($now ?? time()) + 43200,
            'sub' => $subject,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $input = $header . '.' . $payload;
        $key = @openssl_pkey_get_private($privatePem);
        if ($key === false || !@openssl_sign($input, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('push_vapid_sign_failed');
        }
        return $input . '.' . self::b64urlEncode(self::derToJose($signature));
    }

    public static function encryptPayload(string $payload, string $p256dh, string $auth): string
    {
        $receiverPublic = self::b64urlDecode($p256dh);
        $authSecret = self::b64urlDecode($auth);
        if (strlen($receiverPublic) !== 65 || $receiverPublic[0] !== "\x04"
            || strlen($authSecret) < 16 || strlen($authSecret) > 64) {
            throw new \RuntimeException('push_subscription_key_invalid');
        }
        $serverKey = @openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);
        if ($serverKey === false) throw new \RuntimeException('push_ephemeral_key_failed');
        $serverDetails = @openssl_pkey_get_details($serverKey);
        $serverX = $serverDetails['ec']['x'] ?? null;
        $serverY = $serverDetails['ec']['y'] ?? null;
        if (!is_string($serverX) || !is_string($serverY) || strlen($serverX) > 32 || strlen($serverY) > 32) {
            throw new \RuntimeException('push_ephemeral_key_invalid');
        }
        $serverPublic = "\x04" . str_pad($serverX, 32, "\x00", STR_PAD_LEFT) . str_pad($serverY, 32, "\x00", STR_PAD_LEFT);
        $receiverKey = @openssl_pkey_get_public(self::publicKeyPem($receiverPublic));
        if ($receiverKey === false) throw new \RuntimeException('push_subscription_key_invalid');
        $receiverDetails = @openssl_pkey_get_details($receiverKey);
        if (!is_array($receiverDetails)
            || (int)($receiverDetails['type'] ?? -1) !== OPENSSL_KEYTYPE_EC
            || (string)($receiverDetails['ec']['curve_name'] ?? '') !== 'prime256v1') {
            throw new \RuntimeException('push_subscription_key_invalid');
        }
        $sharedSecret = @openssl_pkey_derive($receiverKey, $serverKey, 32);
        if (!is_string($sharedSecret) || strlen($sharedSecret) !== 32) {
            throw new \RuntimeException('push_ecdh_failed');
        }
        $prkKey = hash_hmac('sha256', $sharedSecret, $authSecret, true);
        $ikm = self::hkdfExpand($prkKey, "WebPush: info\x00" . $receiverPublic . $serverPublic, 32);
        $salt = random_bytes(16);
        $prk = hash_hmac('sha256', $ikm, $salt, true);
        $cek = self::hkdfExpand($prk, "Content-Encoding: aes128gcm\x00", 16);
        $nonce = self::hkdfExpand($prk, "Content-Encoding: nonce\x00", 12);
        $ciphertext = @openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if (!is_string($ciphertext) || !is_string($tag) || strlen($tag) !== 16) {
            throw new \RuntimeException('push_payload_encryption_failed');
        }
        return $salt . pack('N', 4096) . chr(strlen($serverPublic)) . $serverPublic . $ciphertext . $tag;
    }

    public static function buildRequest(
        array $subscription,
        array $notification,
        array $credentials,
        string $idempotencyKey,
        int $ttlSeconds,
        string $urgency
    ): array {
        $endpoint = self::endpoint(trim((string)($subscription['endpoint_url'] ?? $subscription['endpoint'] ?? '')));
        $p256dh = trim((string)($subscription['p256dh_key'] ?? $subscription['p256dh'] ?? ''));
        $auth = trim((string)($subscription['auth_secret'] ?? $subscription['auth'] ?? ''));
        if ($p256dh === '' || $auth === '') throw new \RuntimeException('push_subscription_key_missing');
        $safeNotification = [
            'title' => trim((string)($notification['title'] ?? 'سکنا')),
            'body' => trim((string)($notification['body'] ?? '')),
            'url' => trim((string)($notification['url'] ?? '/')),
            'actions' => is_array($notification['actions'] ?? null) ? array_slice($notification['actions'], 0, 2) : [],
        ];
        $payload = json_encode([
            'notification' => $safeNotification,
            'idempotency_key' => substr($idempotencyKey, 0, 128),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($payload) > 3000) throw new \RuntimeException('push_payload_too_large');
        $body = self::encryptPayload($payload, $p256dh, $auth);
        $jwt = self::vapidJwt($endpoint['audience'], $credentials);
        $ttl = max(1, min(86400, $ttlSeconds));
        $urgency = in_array($urgency, ['very-low', 'low', 'normal', 'high'], true) ? $urgency : 'normal';
        $topic = self::b64urlEncode(substr(hash('sha256', $idempotencyKey, true), 0, 16));
        return [
            'endpoint' => $endpoint['url'],
            'host' => $endpoint['host'],
            'body' => $body,
            'headers' => [
                'Content-Type: application/octet-stream',
                'Content-Encoding: aes128gcm',
                'Content-Length: ' . strlen($body),
                'TTL: ' . $ttl,
                'Urgency: ' . $urgency,
                'Topic: ' . $topic,
                'Authorization: vapid t=' . $jwt . ', k=' . $credentials['public_key'],
            ],
        ];
    }

    public static function send(
        array $subscription,
        array $notification,
        array $credentials,
        string $idempotencyKey,
        int $ttlSeconds,
        string $urgency,
        int $timeoutMilliseconds,
        ?callable $transport = null
    ): array {
        try {
            $request = self::buildRequest($subscription, $notification, $credentials, $idempotencyKey, $ttlSeconds, $urgency);
        } catch (Throwable $e) {
            $code = preg_match('/^[a-z0-9_]{1,80}$/D', $e->getMessage()) === 1 ? $e->getMessage() : 'push_request_invalid';
            return ['state' => 'fatal', 'status_code' => 0, 'error_code' => $code];
        }
        $timeoutMilliseconds = max(250, min(2500, $timeoutMilliseconds));
        try {
            $response = $transport !== null
                ? $transport($request, $timeoutMilliseconds)
                : self::httpPost($request, $timeoutMilliseconds);
        } catch (Throwable) {
            return ['state' => 'transient', 'status_code' => 0, 'error_code' => 'push_network_failure'];
        }
        $status = (int)($response['status_code'] ?? 0);
        $transportError = ($response['transport_error'] ?? false) === true;
        if ($transportError || $status === 0) {
            return ['state' => 'transient', 'status_code' => 0, 'error_code' => 'push_network_failure'];
        }
        if ($status === 404 || $status === 410) {
            return ['state' => 'gone', 'status_code' => $status, 'error_code' => 'push_endpoint_gone'];
        }
        if ($status >= 200 && $status < 300) {
            return ['state' => 'accepted', 'status_code' => $status, 'error_code' => ''];
        }
        if (in_array($status, [408, 425, 429], true) || $status >= 500) {
            return ['state' => 'transient', 'status_code' => $status, 'error_code' => 'push_provider_temporary'];
        }
        return ['state' => 'fatal', 'status_code' => $status, 'error_code' => in_array($status, [401, 403], true) ? 'push_vapid_rejected' : 'push_provider_rejected'];
    }

    private static function httpPost(array $request, int $timeoutMilliseconds): array
    {
        if (function_exists('curl_init')) {
            $handle = @curl_init((string)$request['endpoint']);
            if ($handle === false) return ['status_code' => 0, 'transport_error' => true];
            $options = [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => (string)$request['body'],
                CURLOPT_HTTPHEADER => (array)$request['headers'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HEADER => false,
                CURLOPT_CONNECTTIMEOUT_MS => min(1000, $timeoutMilliseconds),
                CURLOPT_TIMEOUT_MS => $timeoutMilliseconds,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_MAXREDIRS => 0,
                CURLOPT_USERAGENT => 'SOKNA-WebPush/1.0',
            ];
            if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTPS')) {
                $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
            }
            @curl_setopt_array($handle, $options);
            $body = @curl_exec($handle);
            $status = (int)@curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            $error = @curl_errno($handle);
            @curl_close($handle);
            return ['status_code' => $status, 'transport_error' => $body === false || $error !== 0];
        }

        $parts = self::endpoint((string)$request['endpoint']);
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", (array)$request['headers']),
                'content' => (string)$request['body'],
                'timeout' => $timeoutMilliseconds / 1000,
                'ignore_errors' => true,
                'follow_location' => 0,
                'max_redirects' => 0,
                'protocol_version' => 1.1,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'peer_name' => $parts['host'],
                'SNI_enabled' => true,
            ],
        ]);
        $body = @file_get_contents((string)$request['endpoint'], false, $context);
        $status = 0;
        foreach ($http_response_header ?? [] as $header) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $match) === 1) {
                $status = (int)$match[1];
            }
        }
        return ['status_code' => $status, 'transport_error' => $body === false];
    }
}
