<?php
declare(strict_types=1);
namespace Cashier;

final class Orders
{
    public const CHECKOUT_TTL = 1800;

    public function __construct(private Config $config, private Database $db) {}

    private function audit(string $id, string $action, int $now): void
    {
        $stmt = $this->db->pdo->prepare('INSERT INTO audit_log (order_id, action, created_at) VALUES (?, ?, ?)');
        $stmt->execute([$id, $action, $now]);
    }

    public function create(string $appId, string $idempotency, array $input, ?int $now = null, ?array $epay = null): array
    {
        $now ??= time();
        if (!preg_match('/^[A-Za-z0-9._:-]{8,128}$/D', $idempotency)) {
            throw new HttpError(400, 'idempotency_key_required');
        }
        if (array_diff(array_keys($input), ['merchant_order_no', 'name', 'amount_minor', 'currency'])) {
            throw new HttpError(400, 'unknown_field');
        }
        $no = $input['merchant_order_no'] ?? null;
        $name = $input['name'] ?? null;
        $amount = $input['amount_minor'] ?? null;
        $currency = $input['currency'] ?? 'CNY';
        if (!is_string($no) || !preg_match('/^[A-Za-z0-9._:-]{1,128}$/D', $no) ||
            !is_string($name) || trim($name) === '' || strlen($name) > 180 ||
            !preg_match('//u', $name) || preg_match('/[\x00-\x1f\x7f]/', $name) ||
            !is_int($amount) || $amount < 1 || $amount > Money::MAX_MINOR || $currency !== 'CNY') {
            throw new HttpError(400, 'invalid_order');
        }
        $normalized = ['merchant_order_no' => $no, 'name' => $name,
            'amount_minor' => $amount, 'currency' => $currency];
        $hash = hash('sha256', json_encode($epay === null ? $normalized : [$normalized, $epay],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $id = bin2hex(random_bytes(16));
        try {
            $order = $this->db->transaction(function () use ($appId, $idempotency, $normalized, $hash, $id, $now, $epay) {
                $stmt = $this->db->pdo->prepare(
                    'INSERT INTO orders (id, app_id, merchant_order_no, idempotency_key, request_hash, name,
                     amount_minor, currency, status, created_at, expires_at, payment_method) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $stmt->execute([$id, $appId, $normalized['merchant_order_no'], $idempotency, $hash,
                    $normalized['name'], $normalized['amount_minor'], 'CNY', 'pending', $now, $now + self::CHECKOUT_TTL,
                    ($epay['type'] ?? '') !== '' ? $epay['type'] : null]);
                if ($epay !== null) {
                    $stmt = $this->db->pdo->prepare(
                        'INSERT INTO epay_orders (order_id, pid, notify_url, return_url, param) VALUES (?, ?, ?, ?, ?)'
                    );
                    $stmt->execute([$id, $epay['pid'], $epay['notify_url'], $epay['return_url'], $epay['param']]);
                }
                if ($this->config->adminKeyFile !== '') {
                    $stmt = $this->db->pdo->prepare('INSERT INTO order_settings (order_id, revision) VALUES (?, ?)');
                    $stmt->execute([$id, $this->config->settingsRevision]);
                }
                $this->audit($id, 'created', $now);
                if (!empty($epay['type'])) { $this->audit($id, 'method_selected', $now); }
                return $this->find($id);
            });
            return [$this->present($order), true];
        } catch (\PDOException $e) {
            if (!Database::uniqueViolation($e)) {
                throw $e;
            }
            $stmt = $this->db->pdo->prepare('SELECT * FROM orders WHERE app_id = ? AND idempotency_key = ?');
            $stmt->execute([$appId, $idempotency]);
            $existing = $stmt->fetch();
            if (!$existing || !hash_equals($existing['request_hash'], $hash)) {
                throw new HttpError(409, 'order_conflict');
            }
            return [$this->present($existing), false];
        }
    }

    public function find(string $id, bool $lock = false): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) {
            throw new HttpError(404, 'order_not_found');
        }
        $sql = 'SELECT * FROM orders WHERE id = ?' . ($lock ? $this->db->lockSuffix() : '');
        $stmt = $this->db->pdo->prepare($sql);
        $stmt->execute([$id]);
        $order = $stmt->fetch();
        if (!$order) {
            throw new HttpError(404, 'order_not_found');
        }
        return $order;
    }

    public function forApp(string $appId, string $id): array
    {
        $order = $this->find($id);
        if (!hash_equals($order['app_id'], $appId)) {
            throw new HttpError(404, 'order_not_found');
        }
        return $this->present($order);
    }

    public function providerConfig(string $id): Config
    {
        if ($this->config->adminKeyFile === '') {
            return $this->config;
        }
        $stmt = $this->db->pdo->prepare('SELECT revision FROM order_settings WHERE order_id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $this->config->providerAtRevision($row ? (int)$row['revision'] : 0, $this->db);
    }

    public function settingsRevision(string $id): int
    {
        if ($this->config->adminKeyFile === '') { return 0; }
        $stmt = $this->db->pdo->prepare('SELECT revision FROM order_settings WHERE order_id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ? (int)$row['revision'] : 0;
    }

    public function token(string $id): string
    {
        return $id . '.' . hash_hmac('sha256', "checkout-v1\n" . $id, $this->config->checkoutSecret);
    }

    public function checkoutStatus(string $token): array
    {
        if (!preg_match('/^([a-f0-9]{32})\.([a-f0-9]{64})$/D', $token, $m) ||
            !hash_equals($this->token($m[1]), $token)) {
            throw new HttpError(404, 'checkout_not_found');
        }
        return $this->find($m[1]);
    }

    public function checkoutOrder(string $token, ?int $now = null): array
    {
        $now ??= time();
        $order = $this->checkoutStatus($token);
        if ($order['status'] !== 'pending') {
            throw new HttpError(409, 'order_already_paid');
        }
        if ((int)$order['expires_at'] <= $now) {
            throw new HttpError(410, 'checkout_expired');
        }
        return $order;
    }

    public function selectMethod(string $token, string $method, ?int $now = null): array
    {
        $now ??= time();
        return $this->db->transaction(function () use ($token, $method, $now) {
            $order = $this->checkoutOrder($token, $now);
            if (!in_array($method, $this->providerConfig($order['id'])->provider['methods'], true)) {
                throw new HttpError(400, 'invalid_payment_method');
            }
            $order = $this->find($order['id'], true);
            if ($order['status'] !== 'pending') {
                throw new HttpError(409, 'order_already_paid');
            }
            if ($order['payment_method'] !== null && $order['payment_method'] !== $method) {
                throw new HttpError(409, 'payment_method_locked');
            }
            if ($order['payment_method'] === null) {
                $stmt = $this->db->pdo->prepare('UPDATE orders SET payment_method = ? WHERE id = ?');
                $stmt->execute([$method, $order['id']]);
                $this->audit($order['id'], 'method_selected', $now);
                $order['payment_method'] = $method;
            }
            return $order;
        });
    }

    public function confirm(array $payment, ?int $now = null, ?string $source = null): bool
    {
        $now ??= time();
        try {
            return $this->db->transaction(function () use ($payment, $now, $source) {
                $order = $this->find($payment['order_id'], true);
                if ((int)$order['amount_minor'] !== $payment['amount_minor'] ||
                    $order['payment_method'] === null || $order['payment_method'] !== $payment['method']) {
                    throw new HttpError(409, 'payment_mismatch');
                }
                if ($order['status'] === 'paid') {
                    if ($order['provider_trade_no'] !== $payment['provider_trade_no']) {
                        throw new HttpError(409, 'provider_trade_conflict');
                    }
                    return false;
                }
                if ($order['status'] !== 'pending') {
                    throw new HttpError(409, 'invalid_order_state');
                }
                $stmt = $this->db->pdo->prepare(
                    "UPDATE orders SET status = 'paid', provider_trade_no = ?, paid_at = ? WHERE id = ?"
                );
                $stmt->execute([$payment['provider_trade_no'], $now, $order['id']]);
                $eventId = bin2hex(random_bytes(16));
                $payload = json_encode(['event_id' => $eventId, 'type' => 'order.paid', 'created_at' => $now,
                    'data' => ['app_id' => $order['app_id'], 'order_id' => $order['id'],
                        'merchant_order_no' => $order['merchant_order_no'],
                        'amount_minor' => (int)$order['amount_minor'], 'currency' => $order['currency'],
                        'status' => 'paid', 'paid_at' => $now]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                $stmt = $this->db->pdo->prepare(
                    "INSERT INTO outbox (event_id, order_id, app_id, event_type, payload, state, attempts, next_attempt_at)
                     VALUES (?, ?, ?, 'order.paid', ?, 'pending', 0, ?)"
                );
                $stmt->execute([$eventId, $order['id'], $order['app_id'], $payload, $now]);
                $this->audit($order['id'], 'paid', $now);
                if ($source === 'auto_reconcile') { $this->audit($order['id'], 'auto_reconciled', $now); }
                return true;
            });
        } catch (\PDOException $e) {
            if (Database::uniqueViolation($e)) {
                throw new HttpError(409, 'provider_trade_conflict');
            }
            throw $e;
        }
    }

    private function present(array $order): array
    {
        return ['order_id' => $order['id'], 'merchant_order_no' => $order['merchant_order_no'],
            'name' => $order['name'], 'amount_minor' => (int)$order['amount_minor'],
            'currency' => $order['currency'], 'status' => $order['status'],
            'checkout_url' => $order['status'] === 'pending'
                ? $this->config->baseUrl . '/checkout/' . $this->token($order['id']) : null,
            'created_at' => (int)$order['created_at'], 'expires_at' => (int)$order['expires_at'],
            'paid_at' => $order['paid_at'] === null ? null : (int)$order['paid_at']];
    }
}
