<?php
declare(strict_types=1);
namespace Cashier;

final class Outbox
{
    public const MAX_ATTEMPTS = 12;
    public const LEASE_SECONDS = 60;

    public function __construct(private Database $db) {}

    // Delivery happens outside the transaction. A crashed worker can cause a duplicate delivery.
    public function runOne(callable $send, ?int $now = null): ?string
    {
        $now ??= time();
        $job = $this->db->transaction(function () use ($now) {
            $stmt = $this->db->pdo->prepare(
                "SELECT * FROM outbox WHERE state = 'pending' AND next_attempt_at <= ?
                 AND (lease_until IS NULL OR lease_until <= ?) ORDER BY next_attempt_at, event_id LIMIT 1" .
                $this->db->lockSuffix()
            );
            $stmt->execute([$now, $now]);
            $job = $stmt->fetch();
            if (!$job) {
                return null;
            }
            if ((int)$job['attempts'] >= self::MAX_ATTEMPTS) {
                $stmt = $this->db->pdo->prepare(
                    "UPDATE outbox SET state = 'dead', lease_token = NULL, lease_until = NULL WHERE event_id = ?"
                );
                $stmt->execute([$job['event_id']]);
                return ['dead' => true];
            }
            $token = bin2hex(random_bytes(16));
            $stmt = $this->db->pdo->prepare(
                'UPDATE outbox SET attempts = attempts + 1, lease_token = ?, lease_until = ? WHERE event_id = ?'
            );
            $stmt->execute([$token, $now + self::LEASE_SECONDS, $job['event_id']]);
            $job['lease_token'] = $token;
            $job['attempts'] = (int)$job['attempts'] + 1;
            return $job;
        });
        if ($job === null) {
            return null;
        }
        if (isset($job['dead'])) {
            return 'dead';
        }
        try {
            $ok = $send($job['app_id'], $job['payload'], $job['event_id'], $now, $job['order_id']) === true;
        } catch (\Throwable) {
            $ok = false;
        }
        if ($ok) {
            $stmt = $this->db->pdo->prepare(
                "UPDATE outbox SET state = 'delivered', delivered_at = ?, lease_token = NULL, lease_until = NULL
                 WHERE event_id = ? AND lease_token = ?"
            );
            $stmt->execute([$now, $job['event_id'], $job['lease_token']]);
            return $stmt->rowCount() === 1 ? 'delivered' : 'lease_lost';
        }
        $dead = $job['attempts'] >= self::MAX_ATTEMPTS;
        $delay = min(3600, 10 * (2 ** min(9, $job['attempts'] - 1)));
        $stmt = $this->db->pdo->prepare(
            'UPDATE outbox SET state = ?, next_attempt_at = ?, lease_token = NULL, lease_until = NULL
             WHERE event_id = ? AND lease_token = ?'
        );
        $stmt->execute([$dead ? 'dead' : 'pending', $now + $delay + random_int(0, intdiv($delay, 4)),
            $job['event_id'], $job['lease_token']]);
        if ($stmt->rowCount() !== 1) {
            return 'lease_lost';
        }
        return $dead ? 'dead' : 'retry';
    }

    public function requeue(string $eventId, ?int $now = null, ?int $actor = null): bool
    {
        $now ??= time();
        if (!preg_match('/^[a-f0-9]{32}$/D', $eventId)) {
            throw new \InvalidArgumentException('Invalid event ID');
        }
        return $this->db->transaction(function () use ($eventId, $now, $actor) {
            $stmt = $this->db->pdo->prepare(
                "SELECT order_id FROM outbox WHERE event_id = ? AND state = 'dead'" . $this->db->lockSuffix()
            );
            $stmt->execute([$eventId]);
            $job = $stmt->fetch();
            if (!$job) {
                return false;
            }
            $stmt = $this->db->pdo->prepare(
                "UPDATE outbox SET state = 'pending', attempts = 0, next_attempt_at = ?,
                 lease_token = NULL, lease_until = NULL WHERE event_id = ?"
            );
            $stmt->execute([$now, $eventId]);
            $stmt = $this->db->pdo->prepare('INSERT INTO audit_log (order_id, action, created_at) VALUES (?, ?, ?)');
            $stmt->execute([$job['order_id'], 'notification_requeued', $now]);
            if ($actor !== null) {
                AdminAudit::record($this->db, $actor, 'event_requeued', $eventId);
            }
            return true;
        });
    }
}
