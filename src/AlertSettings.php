<?php
declare(strict_types=1);
namespace Cashier;

final class AlertSettings
{
    public const LABELS = [
        'dead_notifications' => '失败通知',
        'delayed_notifications' => '通知积压',
        'reconcile_errors' => '查单错误',
        'upstream_qr_errors' => '近期上游二维码异常',
        'pending_orders' => '待支付订单积压',
    ];

    private const DEFAULTS = [
        'dead_notifications' => 1, 'delayed_notifications' => 1, 'reconcile_errors' => 1,
        'upstream_qr_errors' => 3, 'pending_orders' => 20, 'notification_minutes' => 15, 'pending_minutes' => 60,
        'webhook_url' => '', 'webhook_secret' => '',
    ];

    private SecretBox $box;

    public function __construct(Config $config, private Database $db)
    {
        $this->box = SecretBox::forAlerts($config->checkoutSecret);
    }

    public function load(bool $lock = false): array
    {
        $stmt = $this->db->pdo->query('SELECT * FROM alert_settings WHERE id = 1' .
            ($lock ? $this->db->lockSuffix() : ''));
        $row = $stmt->fetch();
        if (!$row) { throw new \RuntimeException('Alert settings are unavailable'); }
        $settings = self::DEFAULTS;
        if ($row['settings'] !== null) {
            $data = json_decode($this->box->open($row['settings'], 'cashier-alert-settings-v1'), true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($data)) { throw new \RuntimeException('Invalid alert settings'); }
            $settings = array_replace($settings, $data);
        }
        return ['values' => $settings, 'revision' => (int)$row['revision'],
            'last_scan_at' => $row['last_scan_at'] === null ? null : (int)$row['last_scan_at']];
    }

    public function save(array $form, int $revision, int $actor): void
    {
        $this->db->transaction(function () use ($form, $revision, $actor) {
            $current = $this->load(true);
            if ($current['revision'] !== $revision) { throw new HttpError(409, 'settings_changed'); }
            $values = $current['values'];
            foreach (array_keys(self::LABELS) as $key) {
                $values[$key] = $this->number($form[$key] ?? null, 0, 1000000);
            }
            foreach (['notification_minutes', 'pending_minutes'] as $key) {
                $values[$key] = $this->number($form[$key] ?? null, 1, 10080);
            }
            foreach (['webhook_url', 'webhook_secret'] as $key) {
                if (isset($form[$key]) && !is_string($form[$key])) { throw new \InvalidArgumentException('Invalid alert settings'); }
            }
            $url = $form['webhook_url'] ?? '';
            $secret = $form['webhook_secret'] ?? '';
            $clear = isset($form['clear_webhook']);
            if (($clear && (($form['clear_webhook'] ?? '') !== '1' || $url !== '' || $secret !== '')) ||
                ($secret !== '' && (strlen($secret) < 32 || strlen($secret) > 256 || preg_match('/[\x00-\x20\x7f]/', $secret)))) {
                throw new \InvalidArgumentException('Invalid alert settings');
            }
            if ($clear) {
                $values['webhook_url'] = $values['webhook_secret'] = '';
            } else {
                if ($url !== '') { Url::parts($url); $values['webhook_url'] = $url; }
                if ($secret !== '') { $values['webhook_secret'] = $secret; }
                if (($values['webhook_url'] === '') !== ($values['webhook_secret'] === '')) {
                    throw new \InvalidArgumentException('Webhook URL and secret are required together');
                }
            }
            $changed = $values['webhook_url'] !== $current['values']['webhook_url'] ||
                $values['webhook_secret'] !== $current['values']['webhook_secret'];
            $encoded = $this->box->seal(json_encode($values, JSON_THROW_ON_ERROR), 'cashier-alert-settings-v1');
            $stmt = $this->db->pdo->prepare('UPDATE alert_settings SET settings = ?, revision = revision + 1 WHERE id = 1');
            $stmt->execute([$encoded]);
            if ($changed) {
                $this->db->pdo->exec("UPDATE alert_events SET state = 'cancelled', lease_token = NULL, lease_until = NULL WHERE state = 'pending'");
                if ($values['webhook_url'] !== '') {
                    foreach ($this->db->pdo->query('SELECT * FROM alert_states WHERE active = 1')->fetchAll() as $state) {
                        AlertDelivery::record($this->db, $state['alert_key'], 'firing', (int)$state['metric_value'],
                            (int)$state['threshold_value'], (int)$state['opened_at'], time(), true);
                    }
                }
            }
            AdminAudit::record($this->db, $actor, 'alert_settings_saved', 'alerts');
        });
    }

    private function number(mixed $value, int $min, int $max): int
    {
        if (!is_string($value) || !preg_match('/^[0-9]{1,7}$/D', $value)) {
            throw new \InvalidArgumentException('Invalid alert threshold');
        }
        $number = (int)$value;
        if ($number < $min || $number > $max) { throw new \InvalidArgumentException('Invalid alert threshold'); }
        return $number;
    }
}
