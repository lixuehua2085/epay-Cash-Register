<?php
declare(strict_types=1);
use Cashier\AdminAudit;
use Cashier\AdminAuth;
use Cashier\Config;
use Cashier\Database;
use Cashier\SecretBox;
require dirname(__DIR__) . '/src/bootstrap.php';

$options = getopt('', ['username:', 'key-file:', 'password-stdin', 'reset-password']);
$username = $options['username'] ?? '';
$keyFile = $options['key-file'] ?? '';
if (!AdminAuth::validUsername($username) || !str_starts_with($keyFile, '/')) {
    fwrite(STDERR, "Usage: php bin/admin-init.php --username=NAME --key-file=/private/admin.key [--password-stdin] [--reset-password]\n");
    exit(1);
}

function readAdminPassword(bool $stdin): string
{
    if ($stdin) {
        $line = fgets(STDIN, 1026);
        if ($line === false) {
            throw new RuntimeException('Password input failed');
        }
        return rtrim($line, "\r\n");
    }
    if (!function_exists('stream_isatty') || !stream_isatty(STDIN)) {
        throw new RuntimeException('Use --password-stdin for non-interactive input');
    }
    $restore = false;
    register_shutdown_function(static function () use (&$restore): void {
        if ($restore) {
            exec('stty echo');
        }
    });
    exec('stty -echo', $ignored, $code);
    if ($code !== 0) {
        throw new RuntimeException('Cannot disable terminal echo');
    }
    $restore = true;
    try {
        fwrite(STDERR, 'Admin password: ');
        $first = fgets(STDIN, 1026);
        fwrite(STDERR, "\nConfirm password: ");
        $second = fgets(STDIN, 1026);
        if ($first === false || $second === false || !hash_equals($first, $second)) {
            throw new RuntimeException('Passwords do not match');
        }
        return rtrim($first, "\r\n");
    } finally {
        exec('stty echo');
        $restore = false;
        fwrite(STDERR, "\n");
    }
}

try {
    umask(0077);
    $hash = AdminAuth::passwordHash(readAdminPassword(isset($options['password-stdin'])));
    $parent = realpath(dirname($keyFile));
    $web = realpath(dirname(__DIR__) . '/public') ?: realpath(dirname(__DIR__) . '/web');
    if ($parent === false || $web === false || $parent === $web || str_starts_with($parent . '/', $web . '/')) {
        throw new RuntimeException('Key file must be outside the Web root in an existing private directory');
    }
    $config = Config::loadBase();
    $db = new Database($config->database);
    $db->migrate();
    $stmt = $db->pdo->prepare('SELECT id FROM admin_users WHERE username = ?');
    $stmt->execute([$username]);
    $existing = $stmt->fetch();
    $reset = isset($options['reset-password']);
    if (($existing && !$reset) || (!$existing && $reset)) {
        throw new RuntimeException('Admin existence does not match requested operation');
    }
    if (!file_exists($keyFile)) {
        $users = (int)$db->pdo->query('SELECT COUNT(*) FROM admin_users')->fetchColumn();
        $versions = (int)$db->pdo->query('SELECT COUNT(*) FROM admin_settings_history')->fetchColumn();
        if ($users > 0 || $versions > 0) {
            throw new RuntimeException('Restore the existing master key before managing administrators');
        }
        $file = fopen($keyFile, 'x');
        if ($file === false) {
            throw new RuntimeException('Cannot create key file');
        }
        try {
            if (fwrite($file, base64_encode(random_bytes(32)) . "\n") === false) {
                throw new RuntimeException('Cannot write key file');
            }
        } finally {
            fclose($file);
        }
        chmod($keyFile, 0600);
    }
    SecretBox::fromFile($keyFile);
    $db->transaction(static function () use ($db, $username, $hash, $existing, $reset) {
        $now = time();
        if ($reset) {
            $id = (int)$existing['id'];
            $stmt = $db->pdo->prepare('UPDATE admin_users SET password_hash = ?, enabled = 1, updated_at = ? WHERE id = ?');
            $stmt->execute([$hash, $now, $id]);
            $stmt = $db->pdo->prepare('DELETE FROM admin_sessions WHERE user_id = ?');
            $stmt->execute([$id]);
            AdminAudit::record($db, $id, 'admin_password_reset', $username);
        } else {
            $stmt = $db->pdo->prepare('INSERT INTO admin_users (username, password_hash, enabled, created_at, updated_at) VALUES (?, ?, 1, ?, ?)');
            $stmt->execute([$username, $hash, $now, $now]);
            AdminAudit::record($db, (int)$db->pdo->lastInsertId(), 'admin_create', $username);
        }
    });
    echo "Admin initialized. Configure admin.key_file and admin.enabled in the private gateway configuration.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Admin initialization failed (' . get_class($e) . "). Check configuration and permissions.\n");
    exit(1);
}
