<?php
declare(strict_types=1);
namespace Cashier;

final class Auth
{
    public const WINDOW = 300;

    public function __construct(private Config $config, private Database $db) {}

    public static function canonical(string $method, string $target, string $appId, string $keyId,
        string $timestamp, string $nonce, string $idempotency, string $body): string
    {
        return implode("\n", ['v1', $method, $target, $appId, $keyId, $timestamp, $nonce,
            $idempotency, hash('sha256', $body)]);
    }

    public function authenticate(Request $request, ?int $now = null): string
    {
        $now ??= time();
        $h = $request->headers;
        $appId = $h['x-app-id'] ?? '';
        $keyId = $h['x-key-id'] ?? '';
        $timestamp = $h['x-timestamp'] ?? '';
        $nonce = $h['x-nonce'] ?? '';
        $signature = $h['x-signature'] ?? '';
        $idempotency = $h['idempotency-key'] ?? '';
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $appId) ||
            !preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $keyId) ||
            !preg_match('/^[0-9]{10}$/D', $timestamp) ||
            abs($now - (int)$timestamp) > self::WINDOW ||
            !preg_match('/^[A-Za-z0-9_-]{16,96}$/D', $nonce) ||
            !preg_match('/^[a-f0-9]{64}$/D', $signature) ||
            ($idempotency !== '' && !preg_match('/^[A-Za-z0-9._:-]{8,128}$/D', $idempotency))) {
            throw new HttpError(401, 'invalid_credentials');
        }
        $app = $this->config->app($appId);
        if (($app['native_enabled'] ?? true) !== true) {
            throw new HttpError(401, 'invalid_credentials');
        }
        $key = $app['keys'][$keyId] ?? null;
        if (!is_string($key)) {
            throw new HttpError(401, 'invalid_credentials');
        }
        $canonical = self::canonical($request->method, $request->target, $appId, $keyId,
            $timestamp, $nonce, $idempotency, $request->body);
        if (!hash_equals(hash_hmac('sha256', $canonical, $key), $signature)) {
            throw new HttpError(401, 'invalid_credentials');
        }
        $stmt = $this->db->pdo->prepare('INSERT INTO request_nonces (app_id, nonce, expires_at) VALUES (?, ?, ?)');
        try {
            $stmt->execute([$appId, $nonce, (int)$timestamp + self::WINDOW + 60]);
        } catch (\PDOException $e) {
            if (Database::uniqueViolation($e)) {
                throw new HttpError(409, 'replayed_request');
            }
            throw $e;
        }
        return $appId;
    }
}
