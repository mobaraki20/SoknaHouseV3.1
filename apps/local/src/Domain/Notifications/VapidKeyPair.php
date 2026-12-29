<?php
declare(strict_types=1);

namespace Sokna\Local\Domain\Notifications;

use Throwable;

/** Minimal VAPID credential management. Delivery itself belongs to SoknaRuntime. */
final class VapidKeyPair
{
    public static function generate(): array
    {
        if (!function_exists('openssl_pkey_new') || !function_exists('openssl_pkey_export')) {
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
        return ['public_key' => self::publicKeyFromPrivate($privatePem), 'private_pem' => $privatePem];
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

    private static function b64urlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function b64urlDecode(string $value): string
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
}
