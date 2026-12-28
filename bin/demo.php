<?php
declare(strict_types=1);
use Cashier\Config;
use Cashier\Database;
require dirname(__DIR__) . '/src/bootstrap.php';
$root = dirname(__DIR__);
$dir = $root . '/var';
$configPath = $dir . '/config.json';
$clientPath = $dir . '/demo-client.json';
$dbPath = $dir . '/demo.sqlite';
$port = $argv[1] ?? '8080';
if (!preg_match('/^[0-9]{2,5}$/D', $port) || (int)$port < 1 || (int)$port > 65535 ||
    file_exists($configPath) || file_exists($clientPath) || file_exists($dbPath)) {
    fwrite(STDERR, "Invalid port or demo files already exist; nothing changed.\n");
    exit(1);
}
umask(0077);
if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
    fwrite(STDERR, "Cannot create var directory.\n");
    exit(1);
}
$base = 'http://127.0.0.1:' . $port;
$key = bin2hex(random_bytes(32));
$config = [
    'environment' => 'development', 'public_base_url' => $base,
    'checkout_secret' => bin2hex(random_bytes(32)),
    'database' => ['dsn' => 'sqlite:' . $dbPath],
    'provider' => ['driver' => 'demo', 'methods' => ['alipay', 'wxpay']],
    'webhook_allowed_private_ips' => [],
    'apps' => ['demo_app' => ['keys' => ['key1' => $key],
        'webhook_secret' => bin2hex(random_bytes(32)),
        'webhook_url' => 'https://example.invalid/payment-webhook', 'return_url' => '']],
];
$client = ['base_url' => $base, 'app_id' => 'demo_app', 'key_id' => 'key1', 'secret' => $key];
try {
    $json = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $clientJson = json_encode($client, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (file_put_contents($configPath, $json . "\n", LOCK_EX) === false ||
        file_put_contents($clientPath, $clientJson . "\n", LOCK_EX) === false) {
        throw new RuntimeException('Cannot write demo files');
    }
    chmod($configPath, 0600);
    chmod($clientPath, 0600);
    (new Database(Config::load($configPath)->database))->migrate();
    chmod($dbPath, 0600);
    echo "Local demo initialized. Start the server on 127.0.0.1:" . $port . ".\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Demo initialization failed (" . get_class($e) . "); check var/ before retrying.\n");
    exit(1);
}
