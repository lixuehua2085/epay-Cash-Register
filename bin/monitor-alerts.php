<?php
declare(strict_types=1);

use Cashier\AlertDelivery;
use Cashier\AlertMonitor;
use Cashier\Config;
use Cashier\Database;

require dirname(__DIR__) . '/src/bootstrap.php';

try {
    $config = Config::load();
    $db = new Database($config->database);
    $scan = (new AlertMonitor($config, $db))->scan();
    $delivery = (new AlertDelivery($config, $db))->drain();
    echo json_encode(['scan' => $scan, 'delivery' => $delivery], JSON_THROW_ON_ERROR) . "\n";
    exit($delivery['failed'] > 0 ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, "Alert monitoring unavailable (" . get_class($e) . ")\n");
    exit(1);
}
