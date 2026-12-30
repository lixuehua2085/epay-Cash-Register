<?php
declare(strict_types=1);
namespace Cashier;

final class AutoReconcile
{
    private const MIN_AGE = 120;
    private const LOOKBACK = 30 * 86400;
    private const LEASE = 120;
    private Orders $orders;

    public function __construct(private Config $config, private Database $db)
    {
        $this->orders = new Orders($config, $db);
    }

    public function run(int $limit = 20, int $budget = 40): array
    {
        if ($limit < 1 || $limit > 100 || $budget < 5 || $budget > 60) {
            throw new \InvalidArgumentException('Invalid reconciliation limits');
        }
        $deadline = microtime(true) + $budget;
        $now = time();
        $stmt = $this->db->pdo->prepare(
            "SELECT o.id FROM orders o LEFT JOIN payment_reconcile r ON r.order_id = o.id
             WHERE o.status = 'pending' AND o.payment_method IS NOT NULL
               AND o.created_at >= ? AND o.created_at <= ?
               AND (r.order_id IS NULL OR r.next_check_at <= ?)
             ORDER BY COALESCE(r.next_check_at, o.created_at + 120), o.id LIMIT " . $limit
        );
        $stmt->execute([$now - self::LOOKBACK, $now - self::MIN_AGE, $now]);
        $ids = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        $counts = ['claimed' => 0, 'paid' => 0, 'already_paid' => 0, 'pending' => 0,
            'unconfigured' => 0, 'errors' => 0, 'skipped' => 0, 'budget_reached' => false];
        foreach ($ids as $id) {
            if (microtime(true) >= $deadline) { $counts['budget_reached'] = true; break; }
            $claim = $this->claim($id, time());
            if ($claim === null) { $counts['skipped']++; continue; }
            $counts['claimed']++;
            $result = 'query_failed';
            try {
                $providerConfig = $this->orders->providerConfig($id);
                if ($providerConfig->provider['driver'] !== 'epay' || empty($providerConfig->provider['query_url'])) {
                    $result = 'unconfigured';
                } else {
                    $payment = (new EpayProvider($providerConfig))->query($id);
                    if ($payment === null) {
                        $result = 'pending';
                    } else {
                        $result = 'confirm_failed';
                        $changed = $this->orders->confirm($payment, null, 'auto_reconcile');
                        $result = $changed ? 'paid' : 'already_paid';
                    }
                }
            } catch (\Throwable) {
                error_log('cashier auto reconcile: ' . $result . ' order=' . $id);
            }
            $this->finish($id, $claim['token'], $result, $claim['failures'], $claim['created_at'], time());
            if ($result === 'query_failed' || $result === 'confirm_failed') {
                $counts['errors']++;
            } else {
                $counts[$result]++;
            }
        }
        return $counts;
    }

    private function claim(string $id, int $now): ?array
    {
        return $this->db->transaction(function () use ($id, $now) {
            // Lock the order before its reconciliation row on every worker.
            $order = $this->orders->find($id, true);
            if ($order['status'] !== 'pending' || $order['payment_method'] === null ||
                (int)$order['created_at'] > $now - self::MIN_AGE ||
                (int)$order['created_at'] < $now - self::LOOKBACK) {
                return null;
            }
            $stmt = $this->db->pdo->prepare(
                'SELECT * FROM payment_reconcile WHERE order_id = ?' . $this->db->lockSuffix()
            );
            $stmt->execute([$id]);
            $row = $stmt->fetch();
            if ($row && ((int)$row['next_check_at'] > $now || (int)($row['lease_until'] ?? 0) > $now)) {
                return null;
            }
            $token = bin2hex(random_bytes(16));
            $until = $now + self::LEASE;
            if ($row) {
                $stmt = $this->db->pdo->prepare(
                    'UPDATE payment_reconcile SET next_check_at = ?, lease_token = ?, lease_until = ? WHERE order_id = ?'
                );
                $stmt->execute([$until, $token, $until, $id]);
            } else {
                $stmt = $this->db->pdo->prepare(
                    "INSERT INTO payment_reconcile
                     (order_id, next_check_at, lease_token, lease_until, failures, last_result)
                     VALUES (?, ?, ?, ?, 0, 'running')"
                );
                $stmt->execute([$id, $until, $token, $until]);
            }
            return ['token' => $token, 'failures' => (int)($row['failures'] ?? 0),
                'created_at' => (int)$order['created_at']];
        });
    }

    private function finish(string $id, string $token, string $result, int $failures, int $created, int $now): void
    {
        if ($result === 'query_failed' || $result === 'confirm_failed') {
            $failures = min(10, $failures + 1);
            $delay = min(3600, 300 * (2 ** min(4, $failures - 1)));
        } else {
            $failures = 0;
            $age = $now - $created;
            $delay = match ($result) {
                'pending' => $age < 600 ? 300 : ($age < 3600 ? 900 : ($age < 86400 ? 3600 : 21600)),
                default => 86400,
            };
        }
        $stmt = $this->db->pdo->prepare(
            'UPDATE payment_reconcile SET next_check_at = ?, lease_token = NULL, lease_until = NULL,
             failures = ?, last_result = ?, last_checked_at = ? WHERE order_id = ? AND lease_token = ?'
        );
        $stmt->execute([$now + $delay, $failures, $result, $now, $id, $token]);
    }
}
