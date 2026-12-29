<?php
declare(strict_types=1);
namespace Cashier;

final class WebhookSender
{
    public function __construct(private Config $config) {}

    public static function signature(string $body, string $eventId, int $timestamp, string $secret): string
    {
        $message = implode("\n", ['v1', (string)$timestamp, $eventId, hash('sha256', $body)]);
        return hash_hmac('sha256', $message, $secret);
    }

    public function send(string $appId, string $body, string $eventId, int $timestamp): bool
    {
        $app = $this->config->apps[$appId] ?? null;
        if (!is_array($app) || !extension_loaded('curl')) {
            return false;
        }
        $url = $app['webhook_url'];
        $parts = Url::parts($url);
        $host = $parts['host'];
        $port = $parts['port'] ?? 443;
        $ip = NetworkPolicy::resolve($host, $this->config->privateWebhookIps);
        $signature = self::signature($body, $eventId, $timestamp, $app['webhook_secret']);
        $ch = curl_init($url);
        $received = 0;
        $options = [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json',
                'X-Gateway-Event-Id: ' . $eventId, 'X-Gateway-Timestamp: ' . $timestamp,
                'X-Gateway-Signature: ' . $signature],
            CURLOPT_RESOLVE => [$host . ':' . $port . ':' . $ip],
            CURLOPT_PROXY => '', CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_USERAGENT => 'PayGateway/1.0',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 10,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$received): int {
                $received += strlen($chunk);
                return $received <= 4096 ? strlen($chunk) : 0;
            },
        ];
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $options[CURLOPT_PROTOCOLS_STR] = 'https';
        } else {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
        }
        curl_setopt_array($ch, $options);
        $ok = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return $ok !== false && $status >= 200 && $status < 300;
    }
}
