<?php
declare(strict_types=1);
use Cashier\Config;
use Cashier\Database;
require dirname(__DIR__) . '/src/bootstrap.php';
try {
    $db = new Database(Config::loadBase()->database);
    $db->migrate();
    echo "Schema ready (" . $db->driver . ")\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Migration failed (" . get_class($e) . ")\n");
    exit(1);
}
