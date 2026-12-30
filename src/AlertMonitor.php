<?php
declare(strict_types=1);
namespace Cashier;

final class AlertMonitor
{
    private AlertSettings $settings;

    public function __construct(Config $config, private Database $db)
    {
        $this->settings = new AlertSettings($config, $db);
    }

    public function scan(?int $now = null): array
    {
        $now ??= time();
        return $this->db->transaction(function () use ($now) {
            // The settings row serializes scans and changes to the alert destination.
            $settings = $this->settings->load(true)['values'];
            $metrics = [
                'dead_notifications' => (int)$this->db->pdo->query("SELECT COUNT(*) FROM outbox WHERE state = 'dead'")->fetchColumn(),
                'delayed_notifications' => $this->count(
                    "SELECT COUNT(*) FROM outbox e JOIN orders o ON o.id = e.order_id
                     WHERE e.state = 'pending' AND o.paid_at <= ?", [$now - $settings['notification_minutes'] * 60]),
                'reconcile_errors' => $this->count(
                    "SELECT COUNT(*) FROM payment_reconcile r JOIN orders o ON o.id = r.order_id
                     WHERE o.status = 'pending' AND o.created_at >= ?
                       AND r.last_result IN ('query_failed', 'confirm_failed', 'unconfigured')", [$now - 30 * 86400]),
                'upstream_qr_errors' => $this->count(
                    "SELECT COUNT(*) FROM orders o JOIN payment_qr q ON q.order_id = o.id
                     WHERE o.status = 'pending' AND o.created_at >= ? AND q.state = 'failed'", [$now - 900]),
                'pending_orders' => $this->count(
                    "SELECT COUNT(*) FROM orders WHERE status = 'pending' AND payment_method IS NOT NULL
                     AND created_at >= ? AND created_at <= ?", [$now - 30 * 86400, $now - $settings['pending_minutes'] * 60]),
            ];
            $transitions = ['firing' => 0, 'resolved' => 0];
            foreach ($metrics as $key => $value) {
                $threshold = $settings[$key];
                $stmt = $this->db->pdo->prepare('SELECT * FROM alert_states WHERE alert_key = ?');
                $stmt->execute([$key]);
                $row = $stmt->fetch();
                $active = $row && (int)$row['active'] === 1;
                $opened = $active ? (int)$row['opened_at'] : null;
                $clear = $active ? (int)$row['clear_samples'] : 0;
                $breached = $threshold > 0 && $value >= $threshold;
                $transition = null;
                if ($breached) {
                    $clear = 0;
                    if (!$active) { $active = true; $opened = $now; $transition = 'firing'; }
                } elseif ($active) {
                    $clear++;
                    if ($clear >= 2) { $active = false; $transition = 'resolved'; $clear = 0; }
                }
                if ($transition !== null) {
                    AlertDelivery::record($this->db, $key, $transition, $value, $threshold, $opened ?? $now,
                        $now, $settings['webhook_url'] !== '');
                    $transitions[$transition]++;
                }
                if (!$active) { $opened = null; }
                if ($row) {
                    $stmt = $this->db->pdo->prepare(
                        'UPDATE alert_states SET active = ?, metric_value = ?, threshold_value = ?,
                         clear_samples = ?, opened_at = ?, updated_at = ? WHERE alert_key = ?'
                    );
                    $stmt->execute([(int)$active, $value, $threshold, $clear, $opened, $now, $key]);
                } else {
                    $stmt = $this->db->pdo->prepare(
                        'INSERT INTO alert_states (alert_key, active, metric_value, threshold_value, clear_samples, opened_at, updated_at)
                         VALUES (?, ?, ?, ?, ?, ?, ?)'
                    );
                    $stmt->execute([$key, (int)$active, $value, $threshold, $clear, $opened, $now]);
                }
            }
            $stmt = $this->db->pdo->prepare('UPDATE alert_settings SET last_scan_at = ? WHERE id = 1');
            $stmt->execute([$now]);
            return ['metrics' => $metrics, 'transitions' => $transitions];
        });
    }

    private function count(string $sql, array $args): int
    {
        $stmt = $this->db->pdo->prepare($sql);
        $stmt->execute($args);
        return (int)$stmt->fetchColumn();
    }

    public function overview(): array
    {
        $settings = $this->settings->load();
        $states = $this->db->pdo->query('SELECT * FROM alert_states ORDER BY alert_key')->fetchAll();
        $events = $this->db->pdo->query(
            'SELECT alert_key, payload, state, attempts, created_at FROM alert_events ORDER BY id DESC LIMIT 50'
        )->fetchAll();
        foreach ($events as &$event) {
            $event['type'] = json_decode($event['payload'], true, 16, JSON_THROW_ON_ERROR)['type'];
            unset($event['payload']);
        }
        unset($event);
        $values = $settings['values'];
        $values['webhook_configured'] = $values['webhook_url'] !== '';
        unset($values['webhook_url'], $values['webhook_secret']);
        return ['settings' => $values, 'revision' => $settings['revision'],
            'last_scan_at' => $settings['last_scan_at'], 'states' => $states, 'events' => $events];
    }
}
