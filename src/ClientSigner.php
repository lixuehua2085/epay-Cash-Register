<?php
declare(strict_types=1);
namespace Cashier;

// Use only from a business backend. The application secret must never reach a browser.
final class ClientSigner
{
    public static function headers(string $method, string $target, string $body, string $appId,
        string $keyId, string $secret, string $idempotency = '', ?int $timestamp = null,
        ?string $nonce = null): array
    {
        $timestamp ??= time();
        $nonce ??= bin2hex(random_bytes(16));
        $canonical = Auth::canonical($method, $target, $appId, $keyId, (string)$timestamp,
            $nonce, $idempotency, $body);
        $headers = ['X-App-Id' => $appId, 'X-Key-Id' => $keyId, 'X-Timestamp' => (string)$timestamp,
            'X-Nonce' => $nonce, 'X-Signature' => hash_hmac('sha256', $canonical, $secret)];
        if ($idempotency !== '') {
            $headers['Idempotency-Key'] = $idempotency;
        }
        return $headers;
    }
}
