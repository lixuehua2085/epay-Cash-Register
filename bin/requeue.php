<?php
declare(strict_types=1);
use Cashier\Config;
use Cashier\Database;
use Cashier\Outbox;
require dirname(__DIR__) . '/src/bootstrap.php';
try {
    $outbox = new Outbox(new Database(Config::load()->database));
    $ok = $outbox->requeue($argv[1] ?? '');
    echo $ok ? "Event requeued.\n" : "No dead event with that ID.\n";
    exit($ok ? 0 : 1);
} catch (Throwable $e) {
    fwrite(STDERR, "Requeue failed (" . get_class($e) . ")\n");
    exit(1);
}
