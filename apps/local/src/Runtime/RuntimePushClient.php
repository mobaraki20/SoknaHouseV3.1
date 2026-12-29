<?php
declare(strict_types=1);

namespace Sokna\Local\Runtime;

use Closure;
use RuntimeException;
use Throwable;
use Sokna\Local\Domain\Notifications\NotificationException;

/** Authenticated loopback client for the first-party Windows Runtime Push endpoint. */
final class RuntimePushClient
{
    private readonly ?Closure $transport;

    public function __construct(private readonly string $dataRoot, ?callable $transport = null)
    {
        $this->transport = $transport !== null ? Closure::fromCallable($transport) : null;
    }

    /** @param array<string,mixed> $payload */
    public function send(array $payload, int $timeoutMilliseconds = 2800): string
    {
        $root = rtrim(trim($this->dataRoot), "\\\\/");
        if ($root === '') throw new NotificationException('runtime_push_not_configured', 'Windows Runtime برای ارسال اعلان پیکربندی نشده است.', 503);

        $configPath = $root . DIRECTORY_SEPARATOR . 'runtime' . DIRECTORY_SEPARATOR . 'runtime-config.json';
        $rawConfig = is_file($configPath) ? @file_get_contents($configPath) : false;
        $config = is_string($rawConfig) ? json_decode($rawConfig, true) : null;
        $port = is_array($config) ? (int)($config['healthPort'] ?? 0) : 0;
        if (!is_array($config) || (int)($config['contractVersion'] ?? 0) !== 1 || $port < 1024 || $port > 65535) {
            throw new NotificationException('runtime_push_not_configured', 'تنظیمات Windows Runtime برای ارسال اعلان معتبر نیست.', 503);
        }

        $tokenPath = $root . DIRECTORY_SEPARATOR . 'secrets' . DIRECTORY_SEPARATOR . 'runtime-health.token';
        $token = is_file($tokenPath) ? trim((string)@file_get_contents($tokenPath)) : '';
        if (strlen($token) < 32 || strlen($token) > 512) {
            throw new NotificationException('runtime_push_auth_unavailable', 'دسترسی امن Local به Windows Runtime آماده نیست.', 503);
        }

        $url = 'http://127.0.0.1:' . $port . '/v1/push/send';
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $timeoutMilliseconds = max(250, min(3000, $timeoutMilliseconds));
        $headers = [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
            'Authorization' => 'Bearer ' . $token,
            'X-Sokna-Runtime-Contract' => '1',
        ];

        try {
            if ($this->transport !== null) {
                $response = ($this->transport)($url, $headers, $body, $timeoutMilliseconds);
                $status = (int)($response['status'] ?? 0);
                $responseBody = (string)($response['body'] ?? '');
            } else {
                $headerLines = [];
                foreach ($headers as $name => $value) $headerLines[] = $name . ': ' . $value;
                $context = stream_context_create([
                    'http' => [
                        'method' => 'POST',
                        'header' => implode("\r\n", $headerLines),
                        'content' => $body,
                        'timeout' => $timeoutMilliseconds / 1000,
                        'ignore_errors' => true,
                        'follow_location' => 0,
                        'max_redirects' => 0,
                        'protocol_version' => 1.1,
                    ],
                ]);
                $responseBody = @file_get_contents($url, false, $context);
                $status = 0;
                foreach ($http_response_header ?? [] as $header) {
                    if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $match) === 1) $status = (int)$match[1];
                }
                if (!is_string($responseBody)) $responseBody = '';
            }

            if ($status === 401 || $status === 403) {
                throw new NotificationException('runtime_push_unauthorized', 'اعتبارسنجی ارتباط Local و Windows Runtime ناموفق بود.', 503);
            }
            if ($status < 200 || $status >= 300 || $responseBody === '') {
                throw new NotificationException('runtime_push_unavailable', 'Windows Runtime ارسال اعلان را نپذیرفت؛ تلاش مجدد انجام می‌شود.', 503);
            }
            return $responseBody;
        } catch (NotificationException $e) {
            throw $e;
        } catch (Throwable) {
            throw new NotificationException('runtime_push_transport_failed', 'ارتباط داخلی با Windows Runtime برقرار نشد؛ اعلان در صف باقی می‌ماند.', 503);
        }
    }
}
