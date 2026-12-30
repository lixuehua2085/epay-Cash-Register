<?php
declare(strict_types=1);

use Cashier\AutoReconcile;
use Cashier\Config;
use Cashier\Database;

require dirname(__DIR__) . '/src/bootstrap.php';

try {
    $options = getopt('', ['limit:', 'budget:']);
    $limit = filter_var($options['limit'] ?? 20, FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1, 'max_range' => 100]]);
    $budget = filter_var($options['budget'] ?? 40, FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 5, 'max_range' => 60]]);
    if ($limit === false || $budget === false) { throw new InvalidArgumentException('Invalid limits'); }
    $config = Config::load();
    $runner = new AutoReconcile($config, new Database($config->database));
    $counts = $runner->run($limit, $budget);
    echo json_encode($counts, JSON_THROW_ON_ERROR) . "\n";
    exit($counts['errors'] > 0 ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, "Automatic reconciliation unavailable (" . get_class($e) . ")\n");
    exit(1);
}
