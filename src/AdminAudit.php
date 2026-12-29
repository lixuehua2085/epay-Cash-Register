<?php
declare(strict_types=1);
namespace Cashier;

final class AdminAudit
{
    public static function record(Database $db, int $actor, string $action, string $subject): void
    {
        if ($actor < 1 || !preg_match('/^[a-z0-9_]{1,48}$/D', $action) || strlen($subject) > 128) {
            throw new \InvalidArgumentException('Invalid audit entry');
        }
        $stmt = $db->pdo->prepare('INSERT INTO admin_audit (actor_id, action, subject, created_at) VALUES (?, ?, ?, ?)');
        $stmt->execute([$actor, $action, $subject, time()]);
    }
}
