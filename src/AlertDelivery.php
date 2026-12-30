<?php
declare(strict_types=1);
namespace Cashier;

final class AlertDelivery
{
    private AlertSettings $settings;

    public function __construct(private Config $config, private Database $db)
    {
        $this->settings = new AlertSettings($config, $db);
    }

    public static function record(Database $db, string $key, string $kind, int $value, int $threshold,
        int $opened, int $now, bool $webhook): void
    {
        if (!isset(AlertSettings::LABELS[$key]) || !in_array($kind, ['firing', 'resolved'], true)) {
            throw new \InvalidArgumentException('Invalid alert');
        }
        $id = bin2hex(random_bytes(16));
        $payload = json_encode(['event_id' => $id, 'type' => 'alert.' . $kind, 'created_at' => $now,
            'data' => ['key' => $key, 'value' => $value, 'threshold' => $threshold, 'opened_at' => $opened]],
            JSON_THROW_ON_ERROR);
        $stmt = $db->pdo->prepare(
            'INSERT INTO alert_events (event_id, alert_key, payload, state, attempts, next_attempt_at, created_at)
             VALUES (?, ?, ?, ?, 0, ?, ?)'
        );
        $stmt->execute([$id, $key, $payload, $webhook ? 'pending' : 'local', $now, $now]);
    }

    public function drain(int $limit = 10, int $budget = 25): array
    {
        $deadline = microtime(true) + $budget;
        $counts = ['delivered' => 0, 'failed' => 0];
        for ($i = 0; $i < $limit && microtime(true) < $deadline; $i++) {
            $job = $this->claim(time());
            if ($job === null) { break; }
            try {
                $ok = $this->send($job['settings'], $job['event_id'], $job['payload']);
            } catch (\Throwable) {
                $ok = false;
            }
            $now = time();
            if ($ok) {
                $stmt = $this->db->pdo->prepare(
                    "UPDATE alert_events SET state = 'delivered', delivered_at = ?, lease_token = NULL, lease_until = NULL
                     WHERE id = ? AND lease_token = ? AND state = 'pending'"
                );
                $stmt->execute([$now, $job['id'], $job['token']]);
                $counts['delivered']++;
            } else {
                $delay = min(3600, 60 * (2 ** min(6, max(0, $job['attempts'] - 1))));
                $stmt = $this->db->pdo->prepare(
                    "UPDATE alert_events SET next_attempt_at = ?, lease_token = NULL, lease_until = NULL
                     WHERE id = ? AND lease_token = ? AND state = 'pending'"
                );
                $stmt->execute([$now + $delay, $job['id'], $job['token']]);
                $counts['failed']++;
            }
        }
        return $counts;
    }

    private function claim(int $now): ?array
    {
        return $this->db->transaction(function () use ($now) {
            $settings = $this->settings->load(true)['values'];
            if ($settings['webhook_url'] === '') { return null; }
            $stmt = $this->db->pdo->prepare(
                "SELECT e.* FROM alert_events e WHERE e.state = 'pending' AND e.next_attempt_at <= ?
                 AND (e.lease_until IS NULL OR e.lease_until <= ?)
                 AND NOT EXISTS (SELECT 1 FROM alert_events earlier WHERE earlier.alert_key = e.alert_key
                     AND earlier.id < e.id AND earlier.state = 'pending')
                 ORDER BY e.id LIMIT 1" . $this->db->lockSuffix()
            );
            $stmt->execute([$now, $now]);
            $event = $stmt->fetch();
            if (!$event) { return null; }
            $token = bin2hex(random_bytes(16));
            $attempts = min(1000, (int)$event['attempts'] + 1);
            $stmt = $this->db->pdo->prepare('UPDATE alert_events SET attempts = ?, lease_token = ?, lease_until = ? WHERE id = ?');
            $stmt->execute([$attempts, $token, $now + 120, $event['id']]);
            return ['id' => $event['id'], 'event_id' => $event['event_id'], 'payload' => $event['payload'],
                'token' => $token, 'attempts' => $attempts, 'settings' => $settings];
        });
    }

    private function send(array $settings, string $eventId, string $body): bool
    {
        if (!extension_loaded('curl')) { return false; }
        $url = $settings['webhook_url'];
        $parts = Url::parts($url);
        $ip = NetworkPolicy::resolve($parts['host'], $this->config->privateWebhookIps);
        $timestamp = time();
        $signature = WebhookSender::signature($body, $eventId, $timestamp, $settings['webhook_secret']);
        $ch = curl_init($url);
        $received = 0;
        $options = [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Gateway-Event-Id: ' . $eventId,
                'X-Gateway-Timestamp: ' . $timestamp, 'X-Gateway-Signature: ' . $signature],
            CURLOPT_RESOLVE => [$parts['host'] . ':' . ($parts['port'] ?? 443) . ':' . $ip],
            CURLOPT_PROXY => '', CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 8,
            CURLOPT_USERAGENT => 'PayGateway/1.0',
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$received): int {
                $received += strlen($chunk);
                return $received <= 4096 ? strlen($chunk) : 0;
            },
        ];
        if (defined('CURLOPT_PROTOCOLS_STR')) { $options[CURLOPT_PROTOCOLS_STR] = 'https'; }
        else { $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS; }
        curl_setopt_array($ch, $options);
        $ok = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return $ok !== false && $status >= 200 && $status < 300;
    }
}
