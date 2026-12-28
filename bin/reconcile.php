<?php
declare(strict_types=1);
use Cashier\Config;
use Cashier\Database;
use Cashier\EpayProvider;
use Cashier\Orders;
require dirname(__DIR__) . '/src/bootstrap.php';
try {
    $config = Config::load();
    if ($config->provider['driver'] !== 'epay' || empty($config->provider['query_url'])) {
        throw new RuntimeException('Provider query is not configured');
    }
    $db = new Database($config->database);
    $orders = new Orders($config, $db);
    $provider = new EpayProvider($config);
    $option = getopt('', ['order:', 'after:']);
    $after = $option['after'] ?? '';
    if ($after !== '' && !preg_match('/^[a-f0-9]{32}$/D', $after)) {
        throw new InvalidArgumentException('Invalid cursor');
    }
    if (isset($option['order'])) {
        $row = $orders->find($option['order']);
        $ids = $row['status'] === 'pending' && $row['payment_method'] !== null ? [$row['id']] : [];
    } else {
        $stmt = $db->pdo->prepare(
            "SELECT id FROM orders WHERE status = 'pending' AND payment_method IS NOT NULL
             AND created_at < ? AND id > ? ORDER BY id LIMIT 100"
        );
        $stmt->execute([time() - 120, $after]);
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
    }
    $counts = ['checked' => 0, 'paid' => 0, 'pending' => 0, 'errors' => 0];
    foreach ($ids as $id) {
        $counts['checked']++;
        try {
            $payment = $provider->query($id);
            if ($payment === null) {
                $counts['pending']++;
            } else {
                $orders->confirm($payment);
                $counts['paid']++;
            }
        } catch (Throwable) {
            $counts['errors']++;
            fwrite(STDERR, "Query or confirmation failed for order " . $id . "\n");
        }
    }
    $counts['next_cursor'] = count($ids) === 100 ? end($ids) : null;
    echo json_encode($counts, JSON_THROW_ON_ERROR) . "\n";
    exit($counts['errors'] > 0 ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, "Reconciliation unavailable (" . get_class($e) . "). Check provider query configuration.\n");
    exit(1);
}
