<?php
declare(strict_types=1);

use Cashier\AdminAudit;
use Cashier\AdminAuth;
use Cashier\Config;
use Cashier\Database;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/src/bootstrap.php';

umask(0077);
$options = getopt('', ['target:', 'initialize-admin', 'admin-user:', 'rollback:']);
$target = isset($options['target']) ? realpath($options['target']) : false;
$source = realpath(dirname(__DIR__));
if (!$target || !$source || $target === $source || !is_file($target . '/var/config.json') ||
    !is_file($target . '/src/bootstrap.php') || !is_dir($target . '/web')) {
    fwrite(STDERR, "Provide a separate existing gateway directory with --target.\n");
    exit(1);
}

function ensureDirectory(string $path, int $mode): void
{
    if (is_dir($path)) { return; }
    if (!mkdir($path, $mode, true) || !chmod($path, $mode)) {
        throw new RuntimeException('Cannot create directory');
    }
}

function atomicCopy(string $from, string $to, array $meta): void
{
    $tmp = tempnam(dirname($to), '.cashier-');
    if ($tmp === false) { throw new RuntimeException('Cannot create temporary file'); }
    try {
        if (!copy($from, $tmp) || hash_file('sha256', $from) !== hash_file('sha256', $tmp)) {
            throw new RuntimeException('Copy failed');
        }
        $stat = stat($tmp);
        if (($stat['uid'] !== $meta['uid'] && !chown($tmp, $meta['uid'])) ||
            ($stat['gid'] !== $meta['gid'] && !chgrp($tmp, $meta['gid'])) ||
            !chmod($tmp, $meta['mode']) || !rename($tmp, $to)) {
            throw new RuntimeException('Cannot replace file');
        }
    } finally {
        if (is_file($tmp)) { unlink($tmp); }
    }
}

function validRelative(string $path): bool
{
    return preg_match('~^(?:(?:src|bin|database|web|ops)/[A-Za-z0-9_.-]+|var/config\.json)$~D', $path) === 1;
}

function writeManifest(string $backup, array $manifest): void
{
    $tmp = $backup . '/manifest.tmp';
    if (file_put_contents($tmp, json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)) === false ||
        !rename($tmp, $backup . '/manifest.json')) {
        throw new RuntimeException('Cannot write manifest');
    }
}

function restoreFiles(string $target, string $backup, array $manifest): void
{
    if (($manifest['target'] ?? '') !== $target || !is_array($manifest['files'] ?? null)) {
        throw new RuntimeException('Invalid manifest');
    }
    foreach (array_reverse($manifest['files']) as $entry) {
        $rel = $entry['path'] ?? '';
        if (!validRelative($rel)) { throw new RuntimeException('Invalid path'); }
        $dest = $target . '/' . $rel;
        if ($entry['existed']) {
            atomicCopy($backup . '/files/' . $rel, $dest, $entry);
        } elseif (is_file($dest) && !unlink($dest)) {
            throw new RuntimeException('Cannot remove new file');
        }
    }
}

function saveOriginal(string $target, string $backup, string $rel, array &$manifest): array
{
    if (!validRelative($rel)) { throw new RuntimeException('Invalid path'); }
    $dest = $target . '/' . $rel;
    if (is_link($dest) || (file_exists($dest) && !is_file($dest))) {
        throw new RuntimeException('Unexpected destination');
    }
    $existed = is_file($dest);
    $stat = $existed ? stat($dest) : stat(dirname($dest));
    if ($stat === false) { throw new RuntimeException('Cannot stat destination'); }
    $entry = ['path' => $rel, 'existed' => $existed, 'uid' => $stat['uid'], 'gid' => $stat['gid'],
        'mode' => $existed ? ($stat['mode'] & 0777) : 0644];
    if ($existed) {
        ensureDirectory(dirname($backup . '/files/' . $rel), 0700);
        if (!copy($dest, $backup . '/files/' . $rel)) { throw new RuntimeException('Cannot back up file'); }
    }
    $manifest['files'][] = $entry;
    writeManifest($backup, $manifest);
    return $entry;
}

function backupDatabase(Database $db, Config $config, string $backup): void
{
    if ($db->driver === 'sqlite') {
        $db->pdo->exec('VACUUM INTO ' . $db->pdo->quote($backup . '/database.sqlite'));
        return;
    }
    if ($db->driver !== 'mysql') { throw new RuntimeException('Unsupported database'); }
    $name = $db->pdo->query('SELECT DATABASE()')->fetchColumn();
    if (!is_string($name) || !preg_match('/^[A-Za-z0-9_]+$/D', $name)) {
        throw new RuntimeException('Invalid database name');
    }
    $binary = is_executable('/usr/bin/mysqldump') ? '/usr/bin/mysqldump' : '/www/server/mysql/bin/mysqldump';
    if (!is_executable($binary)) { throw new RuntimeException('mysqldump is required'); }
    $parts = [];
    foreach (explode(';', substr($config->database['dsn'], 6)) as $part) {
        if (str_contains($part, '=')) {
            [$key, $value] = explode('=', $part, 2);
            $parts[trim($key)] = trim($value);
        }
    }
    $quote = static fn(string $s): string => '"' . str_replace(
        ["\\", '"', "\n", "\r", "\t"], ["\\\\", '\\"', '\\n', '\\r', '\\t'], $s) . '"';
    $client = "[client]\nuser=" . $quote((string)($config->database['user'] ?? '')) .
        "\npassword=" . $quote((string)($config->database['password'] ?? '')) . "\n";
    foreach (['host', 'port', 'unix_socket'] as $field) {
        if (isset($parts[$field])) {
            $client .= ($field === 'unix_socket' ? 'socket' : $field) . '=' . $quote($parts[$field]) . "\n";
        }
    }
    $optionsFile = $backup . '/mysql-client.cnf';
    try {
        if (file_put_contents($optionsFile, $client) === false) { throw new RuntimeException('Cannot write client options'); }
        $process = proc_open([$binary, '--defaults-extra-file=' . $optionsFile, '--single-transaction',
            '--skip-lock-tables', '--no-tablespaces', '--default-character-set=utf8mb4', $name],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $backup . '/database.sql', 'w'],
             2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($process) || proc_close($process) !== 0 || filesize($backup . '/database.sql') < 100) {
            throw new RuntimeException('Database backup failed');
        }
    } finally {
        if (is_file($optionsFile)) { unlink($optionsFile); }
    }
}

$backup = null;
$manifest = ['target' => $target, 'files' => []];
$created = [];
$step = 'preflight';
try {
    $lock = fopen($target . '/var/deploy.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { throw new RuntimeException('Deployment already running'); }
    $backupRoot = $target . '/var/deploy-backups';
    ensureDirectory($backupRoot, 0700);
    if (isset($options['rollback'])) {
        $rollback = realpath($options['rollback']);
        if (!$rollback || !str_starts_with($rollback, realpath($backupRoot) . '/')) {
            throw new RuntimeException('Invalid backup directory');
        }
        $saved = json_decode(file_get_contents($rollback . '/manifest.json'), true, 64, JSON_THROW_ON_ERROR);
        restoreFiles($target, $rollback, $saved);
        echo "Code and configuration restored. Restart the notification worker and verify health.\n";
        exit(0);
    }
    $configPath = $target . '/var/config.json';
    $config = Config::load($configPath);
    $db = new Database($config->database);
    $initialize = isset($options['initialize-admin']);
    $username = $options['admin-user'] ?? 'operator';
    $keyPath = $target . '/var/admin-master.key';
    $passwordPath = $target . '/var/admin-initial-password';
    if ($initialize && (!AdminAuth::validUsername($username) || $config->adminKeyFile !== '' ||
        $config->adminEnabled || file_exists($keyPath) || file_exists($passwordPath))) {
        throw new RuntimeException('Admin initialization requires a fresh configuration');
    }
    $files = [];
    foreach (['src' => 'php', 'bin' => 'php', 'database' => 'sql', 'ops' => 'php'] as $dir => $extension) {
        foreach (glob($source . '/' . $dir . '/*.' . $extension) ?: [] as $file) {
            $files[$dir . '/' . basename($file)] = $file;
        }
    }
    foreach (['pay-gateway-reconcile.service.in', 'pay-gateway-reconcile.timer.in',
        'pay-gateway-alerts.service.in', 'pay-gateway-alerts.timer.in',
        'pay-gateway-statements.service.in', 'pay-gateway-statements.timer.in'] as $name) {
        $files['ops/' . $name] = $source . '/ops/' . $name;
    }
    foreach (['index.php', 'submit.php', 'mapi.php', 'api.php', 'checkout.css', 'submit.js', 'admin.css',
        'qrcode.js', 'payment-qr.js', 'qrcode-LICENSE.txt',
        'admin.js', 'inter-variable.woff2', 'inter-OFL.txt'] as $name) {
        $files['web/' . $name] = $source . '/public/' . $name;
    }
    if (!isset($files['src/Config.php'], $files['src/App.php'], $files['database/schema.mysql.sql'])) {
        throw new RuntimeException('Incomplete source package');
    }
    foreach ($files as $file) {
        if (!is_file($file) || is_link($file)) { throw new RuntimeException('Invalid source file'); }
        if (str_ends_with($file, '.php')) {
            exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1', $output, $status);
            if ($status !== 0) { throw new RuntimeException('PHP lint failed'); }
        }
    }
    $step = 'backup';
    $backup = $backupRoot . '/' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4));
    ensureDirectory($backup, 0700);
    writeManifest($backup, $manifest);
    backupDatabase($db, $config, $backup);
    $step = 'migration';
    $db->migrate();
    if ($initialize && (int)$db->pdo->query('SELECT COUNT(*) FROM admin_users')->fetchColumn() !== 0) {
        throw new RuntimeException('Administrators already exist');
    }
    $step = 'install';
    // Publish new classes first, then configuration, with the application entry last.
    uksort($files, static function (string $a, string $b) use ($target): int {
        $priority = static fn(string $p): int => !is_file($target . '/' . $p) ? 0 :
            ($p === 'src/Config.php' ? 1 : ($p === 'src/App.php' ? 3 : 2));
        return $priority($a) <=> $priority($b);
    });
    foreach ($files as $rel => $file) {
        $dest = $target . '/' . $rel;
        if (is_file($dest) && hash_file('sha256', $dest) === hash_file('sha256', $file)) { continue; }
        ensureDirectory(dirname($dest), 0755);
        $entry = saveOriginal($target, $backup, $rel, $manifest);
        atomicCopy($file, $dest, $entry);
    }
    if ($initialize) {
        $step = 'admin-initialization';
        $keyFile = fopen($keyPath, 'x');
        if (!$keyFile) { throw new RuntimeException('Cannot create master key'); }
        $created[] = $keyPath;
        fwrite($keyFile, base64_encode(random_bytes(32)) . "\n");
        fclose($keyFile);
        $group = filegroup($configPath);
        if ($group === false || !chgrp($keyPath, $group) || !chmod($keyPath, 0640)) {
            throw new RuntimeException('Cannot set master key permissions');
        }
        $password = bin2hex(random_bytes(32));
        $passwordFile = fopen($passwordPath, 'x');
        if (!$passwordFile) { throw new RuntimeException('Cannot create initial password file'); }
        $created[] = $passwordPath;
        fwrite($passwordFile, $password . "\n");
        fclose($passwordFile);
        $hash = AdminAuth::passwordHash($password);
        $data = json_decode(file_get_contents($configPath), true, 64, JSON_THROW_ON_ERROR);
        $data['admin'] = ['enabled' => true, 'key_file' => $keyPath];
        $newConfig = $backup . '/new-config.json';
        if (file_put_contents($newConfig, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES |
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n") === false) {
            throw new RuntimeException('Cannot prepare configuration');
        }
        $db->transaction(static function () use ($db, $username, $hash, $target, $backup, &$manifest, $newConfig, $configPath) {
            $now = time();
            $stmt = $db->pdo->prepare('INSERT INTO admin_users (username, password_hash, enabled, created_at, updated_at) VALUES (?, ?, 1, ?, ?)');
            $stmt->execute([$username, $hash, $now, $now]);
            AdminAudit::record($db, (int)$db->pdo->lastInsertId(), 'admin_create', $username);
            $entry = saveOriginal($target, $backup, 'var/config.json', $manifest);
            atomicCopy($newConfig, $configPath, $entry);
            Config::load($configPath);
        });
        unlink($newConfig);
    }
    if (!$initialize) { Config::load($configPath); }
    echo "Deployment completed. Backup: " . $backup . "\n";
    if ($initialize) { echo "Admin created: " . $username . ". Initial password file: " . $passwordPath . "\n"; }
} catch (Throwable $e) {
    $restored = true;
    if ($backup !== null && is_file($backup . '/manifest.json')) {
        try { restoreFiles($target, $backup, $manifest); } catch (Throwable) { $restored = false; }
    }
    if ($restored) {
        foreach ($created as $file) { if (is_file($file)) { unlink($file); } }
    }
    fwrite(STDERR, "Deployment failed at " . $step . " (" . get_class($e) . "). " .
        ($restored ? "File restoration attempted successfully." : "Manual recovery required.") . "\n");
    if ($backup !== null) { fwrite(STDERR, "Backup: " . $backup . "\n"); }
    exit(1);
}
