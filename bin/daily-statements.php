<?php
declare(strict_types=1);

use Cashier\Config;
use Cashier\DailyStatements;
use Cashier\Database;

require dirname(__DIR__) . '/src/bootstrap.php';
try {
    $options = getopt('', ['days:', 'date:', 'pid:', 'import:']);
    $config = Config::load();
    $service = new DailyStatements($config, new Database($config->database));
    if (isset($options['import'])) {
        if (!isset($options['date'], $options['pid']) || !is_string($options['import'])) {
            throw new InvalidArgumentException('Date and provider are required');
        }
        $stream = fopen($options['import'], 'rb');
        if ($stream === false) { throw new RuntimeException('Cannot open statement'); }
        try { $result = ['report_id' => $service->import($options['date'], $options['pid'], $stream)]; }
        finally { fclose($stream); }
    } elseif (isset($options['date']) || isset($options['pid'])) {
        if (!isset($options['date'], $options['pid'])) { throw new InvalidArgumentException('Date and provider are required'); }
        $result = ['report_id' => $service->reconcile($options['date'], $options['pid'])];
    } else {
        $days = filter_var($options['days'] ?? 7, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 31]]);
        if ($days === false) { throw new InvalidArgumentException('Invalid day count'); }
        $result = $service->runRecent($days);
    }
    echo json_encode($result, JSON_THROW_ON_ERROR) . "\n";
    exit(($result['errors'] ?? 0) > 0 ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, 'Statement processing failed (' . get_class($e) . ")\n");
    exit(1);
}
