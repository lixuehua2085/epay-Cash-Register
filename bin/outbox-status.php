<?php
declare(strict_types=1);
use Cashier\Config;
use Cashier\Database;
require dirname(__DIR__) . '/src/bootstrap.php';
try {
    $db = new Database(Config::load()->database);
    $counts = $db->pdo->query('SELECT state, COUNT(*) AS count FROM outbox GROUP BY state')->fetchAll();
    $dead = $db->pdo->query("SELECT event_id, order_id, attempts FROM outbox WHERE state = 'dead' ORDER BY event_id LIMIT 100")->fetchAll();
    echo json_encode(['counts' => $counts, 'dead' => $dead], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Outbox status unavailable (" . get_class($e) . ")\n");
    exit(1);
}
