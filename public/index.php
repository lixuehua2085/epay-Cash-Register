<?php
declare(strict_types=1);
use Cashier\App;
use Cashier\Config;
use Cashier\Database;
use Cashier\HttpError;
use Cashier\Request;
use Cashier\Response;

require dirname(__DIR__) . '/src/bootstrap.php';
try {
    $config = Config::load();
    if ($config->provider['driver'] === 'demo' &&
        !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
        Response::text('Demo access is restricted to loopback', 403)->send();
        return;
    }
    $db = new Database($config->database);
    $request = Request::fromGlobals();
    (new App($config, $db))->respond($request)->send();
} catch (HttpError $e) {
    Response::json(['error' => ['code' => $e->errorCode]], $e->status)->send();
} catch (Throwable $e) {
    error_log('cashier startup error: ' . get_class($e));
    Response::text('Service unavailable', 503)->send();
}
