<?php
declare(strict_types=1);
namespace Cashier;

final class SecretBox
{
    private function __construct(private string $key) {}

    public static function forPaymentQr(string $checkoutSecret): self
    {
        return new self(hash_hmac('sha256', 'cashier-payment-qr-key-v1', $checkoutSecret, true));
    }

    public static function forAlerts(string $checkoutSecret): self
    {
        return new self(hash_hmac('sha256', 'cashier-alert-key-v1', $checkoutSecret, true));
    }

    public static function fromFile(string $path): self
    {
        $stat = @stat($path);
        if ($stat === false || !is_file($path) || ($stat['mode'] & 0037) !== 0) {
            throw new \RuntimeException('Admin key file is missing or has unsafe permissions');
        }
        $encoded = @file_get_contents($path);
        $key = is_string($encoded) ? base64_decode(trim($encoded), true) : false;
        if ($key === false || strlen($key) !== 32) {
            throw new \RuntimeException('Invalid admin key file');
        }
        return new self($key);
    }

    public function seal(string $plaintext, string $context): string
    {
        $nonce = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA,
            $nonce, $tag, $context, 16);
        if ($ciphertext === false || strlen($tag) !== 16) {
            throw new \RuntimeException('Encryption failed');
        }
        return base64_encode($nonce . $tag . $ciphertext);
    }

    public function open(string $encoded, string $context): string
    {
        $data = base64_decode($encoded, true);
        if ($data === false || strlen($data) < 29) {
            throw new \RuntimeException('Invalid encrypted settings');
        }
        $plain = openssl_decrypt(substr($data, 28), 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA,
            substr($data, 0, 12), substr($data, 12, 16), $context);
        if ($plain === false) {
            throw new \RuntimeException('Cannot decrypt settings');
        }
        return $plain;
    }

    public function fingerprint(string $value): string
    {
        $subkey = hash_hmac('sha256', 'cashier-admin-rate-key-v1', $this->key, true);
        return hash_hmac('sha256', $value, $subkey);
    }
}
