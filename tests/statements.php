<?php
declare(strict_types=1);

use Cashier\BusinessStatistics;
use Cashier\DailyStatements;
use Cashier\ReportDate;

function statementStream(string $contents)
{
    $stream = fopen('php://temp', 'w+b');
    fwrite($stream, $contents);
    rewind($stream);
    return $stream;
}

function expectInvalidStatement(callable $fn): void
{
    try { $fn(); }
    catch (InvalidArgumentException) { return; }
    throw new RuntimeException('Expected invalid argument');
}

test('daily statements compare, retain versions and preserve evidence-based reviews', function () {
    [$config, $db, $app, $orders] = fixture();
    $date = ReportDate::today()->modify('-1 day')->format('Y-m-d');
    [$start] = ReportDate::bounds($date);
    $a = createOrder($config, $app, 'app_a', 'stmt-a', 'stmt-idem-a');
    $b = createOrder($config, $app, 'app_b', 'stmt-b', 'stmt-idem-b');
    $c = createOrder($config, $app, 'app_a', 'stmt-c', 'stmt-idem-c');
    $pending = createOrder($config, $app, 'app_a', 'stmt-p', 'stmt-idem-p');
    foreach ([[$a, 'trade-a'], [$b, 'trade-b'], [$c, 'trade-c']] as [$order, $trade]) {
        $orders->selectMethod(tokenOf($order), 'alipay');
        $orders->confirm(['order_id' => $order['order_id'], 'method' => 'alipay',
            'amount_minor' => 1234, 'provider_trade_no' => $trade], $start + 10);
    }
    $service = new DailyStatements($config, $db);
    $waiting = $service->reconcile($date, '1234');
    check($service->detail($waiting, 1)['report']['status'] === 'awaiting_bill');
    check($service->reconcile($date, '1234') === $waiting);
    $missing = str_repeat('f', 32);
    $csv = "out_trade_no,trade_no,money\n" . $a['order_id'] . ",trade-a,12.34\n" .
        $b['order_id'] . ",trade-b,12.00\n" . $pending['order_id'] . ",trade-p,2.00\n" .
        $missing . ",trade-missing,1.00\n";
    $stream = statementStream($csv);
    $report = $service->import($date, '1234', $stream);
    fclose($stream);
    $detail = $service->detail($report, 1);
    check($detail['report']['status'] === 'differences');
    check((int)$detail['report']['local_count'] === 3 && (int)$detail['report']['matched_count'] === 1);
    $kinds = array_column($detail['issues'], 'kind');
    foreach (['amount_mismatch', 'local_unpaid', 'local_missing', 'upstream_missing'] as $kind) {
        check(in_array($kind, $kinds, true), 'Missing ' . $kind);
    }
    $issue = array_values(array_filter($detail['issues'], fn($r) => $r['kind'] === 'amount_mismatch'))[0];
    $service->review((int)$issue['id'], $report, 'acknowledged', '已联系业务核查', 1);
    check($service->reconcile($date, '1234') === $report);
    $stream = statementStream($csv);
    check($service->import($date, '1234', $stream) === $report);
    fclose($stream);
    $stream = statementStream($csv . "\n");
    $next = $service->import($date, '1234', $stream);
    fclose($stream);
    check($next !== $report && !$service->detail($report, 1)['latest']);
    $newIssue = array_values(array_filter($service->detail($next, 1)['issues'], fn($r) => $r['kind'] === 'amount_mismatch'))[0];
    check($newIssue['review_status'] === 'acknowledged');
    expectError(fn() => $service->review((int)$issue['id'], $report, 'open', '', 1), 409);
    $stream = statementStream(str_replace('trade-b,12.00', 'trade-b,11.00', $csv));
    $changed = $service->import($date, '1234', $stream);
    fclose($stream);
    $changedIssue = array_values(array_filter($service->detail($changed, 1)['issues'], fn($r) => $r['kind'] === 'amount_mismatch'))[0];
    check($changedIssue['review_status'] === 'open');
    check($orders->find($pending['order_id'])['status'] === 'pending');
    check($service->runRecent(1)['errors'] === 0);
});

test('statement validation detects duplicates, wrong dates and merchant scopes', function () {
    [$config, $db, $app, $orders] = fixture();
    $date = ReportDate::today()->modify('-2 days')->format('Y-m-d');
    [$start] = ReportDate::bounds($date);
    $order = createOrder($config, $app);
    $orders->selectMethod(tokenOf($order), 'alipay');
    $orders->confirm(['order_id' => $order['order_id'], 'method' => 'alipay',
        'amount_minor' => 1234, 'provider_trade_no' => 'trade-x'], $start + 1);
    $service = new DailyStatements($config, $db);
    $header = "out_trade_no,trade_no,money\n";
    $stream = statementStream($header . $order['order_id'] . ",trade-x,12.34\n" . $order['order_id'] . ",trade-x,12.34\n");
    $report = $service->import($date, '1234', $stream);
    fclose($stream);
    $kinds = array_column($service->detail($report, 1)['issues'], 'kind');
    check(in_array('duplicate_order', $kinds, true) && in_array('duplicate_trade', $kinds, true));
    $csv = $header . $order['order_id'] . ",trade-x,12.34\n";
    $stream = statementStream($csv);
    $wrongPid = $service->import($date, '9999', $stream);
    fclose($stream);
    check(in_array('provider_mismatch', array_column($service->detail($wrongPid, 1)['issues'], 'kind'), true));
    $stream = statementStream($csv);
    $wrongDay = $service->import(ReportDate::today()->modify('-1 day')->format('Y-m-d'), '1234', $stream);
    fclose($stream);
    check(in_array('date_mismatch', array_column($service->detail($wrongDay, 1)['issues'], 'kind'), true));
    foreach (["bad\n", $header . "bad,trade,1.00\n", $header . $order['order_id'] . ",trade,1.001\n"] as $bad) {
        $stream = statementStream($bad);
        expectInvalidStatement(fn() => $service->import($date, '1234', $stream));
        fclose($stream);
    }
    expectInvalidStatement(fn() => $service->reconcile(ReportDate::today()->format('Y-m-d'), '1234'));
    expectInvalidStatement(fn() => $service->reconcile('2025-02-30', '1234'));
    expectInvalidStatement(fn() => $service->reconcile($date, 'invalid'));
});

test('business statistics distinguish creation cohorts and confirmation dates', function () {
    [$config, $db, $app, $orders] = fixture();
    $today = ReportDate::today()->format('Y-m-d');
    $yesterday = ReportDate::today()->modify('-1 day')->format('Y-m-d');
    [$start] = ReportDate::bounds($today);
    $a = createOrder($config, $app, 'app_a', 'stats-a', 'stats-idem-a');
    $b = createOrder($config, $app, 'app_b', 'stats-b', 'stats-idem-b', '商品', 2345);
    foreach ([[$a, 'stats-trade-a', 1234], [$b, 'stats-trade-b', 2345]] as [$order, $trade, $amount]) {
        $orders->selectMethod(tokenOf($order), 'alipay');
        $orders->confirm(['order_id' => $order['order_id'], 'method' => 'alipay',
            'amount_minor' => $amount, 'provider_trade_no' => $trade], $start + 1);
    }
    $db->pdo->prepare('UPDATE orders SET created_at = ? WHERE id = ?')->execute([$start - 1, $a['order_id']]);
    $db->pdo->prepare('UPDATE outbox SET state = ? WHERE order_id = ?')->execute(['dead', $a['order_id']]);
    $db->pdo->prepare('UPDATE outbox SET state = ? WHERE order_id = ?')->execute(['delivered', $b['order_id']]);
    $stats = new BusinessStatistics($db);
    $report = $stats->report($yesterday, $today);
    check($report['total']['created'] === 2 && $report['total']['payments'] === 2);
    check($report['total']['amount'] === 3579 && $report['total']['dead'] === 1 && $report['total']['delivered'] === 1);
    check($report['days'][$yesterday]['cohort_paid'] === 1 && $report['days'][$yesterday]['payments'] === 0);
    check($report['days'][$today]['payments'] === 2);
    check($stats->report($yesterday, $today, 'app_b')['total']['amount'] === 2345);
    expectInvalidStatement(fn() => $stats->report($today, $yesterday));
    expectInvalidStatement(fn() => $stats->report('2000-01-01', $today));
    expectInvalidStatement(fn() => $stats->report($today, $today, '../bad'));
});

test('statement and statistics admin pages require a session and validate actions', function () {
    withAdminFixture(function ($config, $db) {
        $app = new Cashier\App($config, $db);
        check($app->respond(adminRequest('GET', '/admin/statistics'))->status === 303);
        $login = $app->respond(adminRequest('GET', '/admin/login'));
        $cookie = explode(';', $login->headers['Set-Cookie'])[0];
        $response = $app->respond(adminRequest('POST', '/admin/login', ['csrf' => explode('=', $cookie, 2)[1],
            'username' => 'admin', 'password' => 'test-admin-password'], $cookie));
        $cookie = explode(';', $response->headers['Set-Cookie'])[0];
        $auth = new Cashier\AdminAuth($config, $db, Cashier\SecretBox::fromFile($config->adminKeyFile));
        $session = $auth->session(adminRequest('GET', '/admin/statements', [], $cookie));
        check($app->respond(adminRequest('GET', '/admin/statistics', [], $cookie))->status === 200);
        check($app->respond(adminRequest('GET', '/admin/statements', [], $cookie))->status === 200);
        check($app->respond(adminRequest('GET', '/admin/statistics?from=bad', [], $cookie))->status === 400);
        $form = ['csrf' => $session['csrf'], 'action' => 'statement_reconcile', 'date' => ReportDate::today()->modify('-1 day')->format('Y-m-d'),
            'pid' => '1234', 'password' => 'test-admin-password'];
        $response = $app->respond(adminRequest('POST', '/admin/action', $form, $cookie));
        check($response->status === 303);
        $path = explode('?', $response->headers['Location'])[0];
        check($app->respond(adminRequest('GET', $path, [], $cookie))->status === 200);
        $form['csrf'] = 'bad';
        check($app->respond(adminRequest('POST', '/admin/action', $form, $cookie))->status === 403);
    });
});
