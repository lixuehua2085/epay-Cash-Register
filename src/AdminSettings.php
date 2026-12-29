<?php
declare(strict_types=1);
namespace Cashier;

final class AdminSettings
{
    public function __construct(private Database $db, private SecretBox $box) {}

    public function current(): array
    {
        $row = $this->db->pdo->query('SELECT revision FROM admin_settings_head WHERE id = 1')->fetch();
        $revision = $row ? (int)$row['revision'] : 0;
        return [$revision, $revision === 0 ? null : $this->version($revision)];
    }

    public function version(int $revision): array
    {
        $stmt = $this->db->pdo->prepare('SELECT ciphertext FROM admin_settings_history WHERE revision = ?');
        $stmt->execute([$revision]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new \RuntimeException('Settings revision is unavailable');
        }
        $json = $this->box->open($row['ciphertext'], 'cashier-settings-v1:' . $revision);
        $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($data) || !isset($data['provider'], $data['apps'])) {
            throw new \RuntimeException('Invalid settings revision');
        }
        return $data;
    }

    // The head lock and immutable history make concurrent changes and old payment callbacks safe.
    public function save(Config $config, array $settings, int $expected, int $actor,
        string $action = 'settings_save', string $subject = 'settings'): int
    {
        $config->withSettings($settings, $expected + 1);
        return $this->db->transaction(function () use ($settings, $expected, $actor, $action, $subject) {
            $insert = $this->db->driver === 'sqlite' ?
                'INSERT OR IGNORE INTO admin_settings_head (id, revision) VALUES (1, 0)' :
                'INSERT IGNORE INTO admin_settings_head (id, revision) VALUES (1, 0)';
            $this->db->pdo->exec($insert);
            $row = $this->db->pdo->query('SELECT revision FROM admin_settings_head WHERE id = 1' .
                $this->db->lockSuffix())->fetch();
            $current = (int)$row['revision'];
            if ($current !== $expected) {
                throw new HttpError(409, 'settings_changed');
            }
            $revision = $current + 1;
            $json = json_encode(['provider' => $settings['provider'], 'apps' => $settings['apps'],
                'epay_compat' => $settings['epay_compat'] ?? ['enabled' => $config->epayCompatEnabled]],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $sealed = $this->box->seal($json, 'cashier-settings-v1:' . $revision);
            $stmt = $this->db->pdo->prepare(
                'INSERT INTO admin_settings_history (revision, ciphertext, actor_id, created_at) VALUES (?, ?, ?, ?)');
            $stmt->execute([$revision, $sealed, $actor, time()]);
            $stmt = $this->db->pdo->prepare('UPDATE admin_settings_head SET revision = ? WHERE id = 1');
            $stmt->execute([$revision]);
            AdminAudit::record($this->db, $actor, $action, $subject);
            return $revision;
        });
    }
}
