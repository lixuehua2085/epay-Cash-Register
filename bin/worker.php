<?php
declare(strict_types=1);
use Cashier\Config;
use Cashier\Database;
use Cashier\Outbox;
use Cashier\NotificationSender;
require dirname(__DIR__) . '/src/bootstrap.php';
try {
    $config = Config::load();
    $db = new Database($config->database);
    $outbox = new Outbox($db);
    $watch = in_array('--watch', $argv, true);
    do {
        $config = Config::load();
        $sender = new NotificationSender($config, $db);
        $stmt = $db->pdo->prepare('DELETE FROM request_nonces WHERE expires_at < ?');
        $stmt->execute([time()]);
        $counts = [];
        for ($i = 0; $i < 100; $i++) {
            $result = $outbox->runOne([$sender, 'send']);
            if ($result === null) {
                break;
            }
            $counts[$result] = ($counts[$result] ?? 0) + 1;
        }
        if ($counts !== [] || !$watch) {
            echo json_encode($counts, JSON_THROW_ON_ERROR) . "\n";
            flush();
        }
        if ($watch) {
            sleep(2);
        }
    } while ($watch);
} catch (Throwable $e) {
    fwrite(STDERR, "Worker failed (" . get_class($e) . ")\n");
    exit(1);
}
