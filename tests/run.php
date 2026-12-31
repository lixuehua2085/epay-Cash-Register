<?php
declare(strict_types=1);
use Cashier\App;
use Cashier\Auth;
use Cashier\ClientSigner;
use Cashier\Config;
use Cashier\Database;
use Cashier\EpayProvider;
use Cashier\Form;
use Cashier\HttpError;
use Cashier\Money;
use Cashier\NetworkPolicy;
use Cashier\Orders;
use Cashier\Outbox;
use Cashier\PaymentPageProxy;
use Cashier\Request;
use Cashier\Url;
use Cashier\WebhookSender;
use Cashier\WebhookVerifier;
require dirname(__DIR__) . '/src/bootstrap.php';

$passed = 0;
$failed = 0;
function check(bool $condition, string $message = 'Assertion failed'): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
function test(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $fn();
        $passed++;
        echo "PASS $name\n";
    } catch (Throwable $e) {
        $failed++;
        echo "FAIL $name: " . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
    }
}
function expectError(callable $fn, int $status): void
{
    try {
        $fn();
    } catch (HttpError $e) {
        check($e->status === $status, 'Unexpected error status ' . $e->status);
        return;
    }
    throw new RuntimeException('Expected HttpError');
}
function fixture(string $driver = 'epay', array $providerOptions = [], ?PaymentPageProxy $proxy = null): array
{
    $apps = [];
    foreach (['app_a' => 'a', 'app_b' => 'b'] as $id => $letter) {
        $apps[$id] = ['keys' => ['key1' => str_repeat($letter, 64)],
            'webhook_secret' => str_repeat($letter . 'w', 32),
            'webhook_url' => 'https://' . str_replace('_', '-', $id) . '.example.com/hook',
            'return_url' => 'https://' . str_replace('_', '-', $id) . '.example.com/return'];
    }
    $provider = ['driver' => $driver, 'methods' => ['alipay', 'wxpay']];
    if ($driver === 'epay') {
        $provider += ['pid' => '1234', 'key' => str_repeat('p', 32),
            'submit_url' => 'https://provider.example.com/submit.php',
            'query_url' => 'https://provider.example.com/api.php'];
    }
    $provider = array_replace($provider, $providerOptions);
    $config = new Config(['environment' => 'development', 'public_base_url' => 'http://127.0.0.1:8080',
        'checkout_secret' => str_repeat('c', 64), 'database' => ['dsn' => 'sqlite::memory:'],
        'provider' => $provider, 'apps' => $apps]);
    $db = new Database($config->database);
    $db->migrate();
    return [$config, $db, new App($config, $db, $proxy), new Orders($config, $db)];
}
function signedRequest(Config $config, string $app, string $method, string $path, string $body = '',
    string $idem = '', ?int $time = null, ?string $nonce = null): Request
{
    $headers = ClientSigner::headers($method, $path, $body, $app, 'key1',
        $config->apps[$app]['keys']['key1'], $idem, $time, $nonce);
    $headers = array_change_key_case($headers, CASE_LOWER);
    if ($method === 'POST') {
        $headers['content-type'] = 'application/json';
    }
    return new Request($method, $path, $headers, $body);
}
function createOrder(Config $config, App $app, string $appId = 'app_a', string $no = 'order-001',
    string $idem = 'idem-0001', string $name = '商品', int $amount = 1234): array
{
    $body = json_encode(['merchant_order_no' => $no, 'name' => $name,
        'amount_minor' => $amount, 'currency' => 'CNY'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $response = $app->respond(signedRequest($config, $appId, 'POST', '/v1/orders', $body, $idem));
    check($response->status === 201, 'Create status ' . $response->status . ' ' . $response->body);
    return json_decode($response->body, true, 16, JSON_THROW_ON_ERROR);
}
function formRequest(string $path, array $fields): Request
{
    return new Request('POST', $path, ['content-type' => 'application/x-www-form-urlencoded'],
        http_build_query($fields, '', '&', PHP_QUERY_RFC3986));
}
function tokenOf(array $order): string
{
    return basename(parse_url($order['checkout_url'], PHP_URL_PATH));
}
function callback(Config $config, array $fields, string $path = '/pay/epay/notify'): Request
{
    $fields['sign'] = EpayProvider::sign($fields, $config->provider['key']);
    $fields['sign_type'] = 'MD5';
    return new Request('GET', $path . '?' . http_build_query($fields, '', '&', PHP_QUERY_RFC3986), [], '');
}
function paymentFields(array $order, string $trade = 'upstream-001'): array
{
    return ['pid' => '1234', 'out_trade_no' => $order['order_id'], 'trade_no' => $trade,
        'trade_status' => 'TRADE_SUCCESS', 'type' => 'alipay', 'money' => '12.34'];
}
function selectMethod(App $app, array $order, string $method = 'alipay'): void
{
    $token = tokenOf($order);
    $r = $app->respond(formRequest('/checkout/' . $token,
        ['csrf' => $app->csrf($token, 'checkout-post-v1'), 'method' => $method]));
    check($r->status === 200, 'Checkout status ' . $r->status);
}
function countRows(Database $db, string $table): int
{
    check(in_array($table, ['orders', 'outbox', 'audit_log', 'request_nonces'], true));
    return (int)$db->pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
}

test('authentication covers body, path, app, timestamp and replay', function () {
    [$c, $db, $app] = fixture();
    $body = '{"merchant_order_no":"one","name":"item","amount_minor":100}';
    $request = signedRequest($c, 'app_a', 'POST', '/v1/orders', $body, 'idem-0001');
    $tampered = new Request('POST', '/v1/orders', $request->headers, str_replace('100', '999', $body));
    check($app->respond($tampered)->status === 401);
    $swapped = $request->headers; $swapped['x-app-id'] = 'app_b';
    check($app->respond(new Request('POST', '/v1/orders', $swapped, $body))->status === 401);
    check($app->respond($request)->status === 201);
    check($app->respond($request)->status === 409);
    check($app->respond(signedRequest($c, 'app_a', 'POST', '/v1/orders', $body, 'idem-0002', time() - 301))->status === 401);
    check($app->respond(new Request('POST', '/v1/orders?x=1', $request->headers, $body))->status === 400);
    check(countRows($db, 'orders') === 1);
});

test('idempotency and tenant isolation', function () {
    [$c, $db, $app] = fixture();
    $one = createOrder($c, $app);
    $body = json_encode(['merchant_order_no' => 'order-001', 'name' => '商品', 'amount_minor' => 1234,
        'currency' => 'CNY'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $retry = $app->respond(signedRequest($c, 'app_a', 'POST', '/v1/orders', $body, 'idem-0001'));
    check($retry->status === 200 && json_decode($retry->body, true)['order_id'] === $one['order_id']);
    $changed = str_replace('1234', '9999', $body);
    check($app->respond(signedRequest($c, 'app_a', 'POST', '/v1/orders', $changed, 'idem-0001'))->status === 409);
    check($app->respond(signedRequest($c, 'app_a', 'POST', '/v1/orders', $body, 'idem-0002'))->status === 409);
    $two = createOrder($c, $app, 'app_b');
    check($two['order_id'] !== $one['order_id'] && countRows($db, 'orders') === 2);
    $path = '/v1/orders/' . $one['order_id'];
    check($app->respond(signedRequest($c, 'app_b', 'GET', $path))->status === 404);
    check($app->respond(signedRequest($c, 'app_a', 'GET', $path))->status === 200);
});

test('input validation and integer money', function () {
    [$c, $db, $app] = fixture();
    foreach (['0', '-1', '1.234', '01.00', '1e3'] as $bad) {
        expectError(fn() => Money::parse($bad), 400);
    }
    check(Money::parse('0.01') === 1 && Money::parse('12.3') === 1230);
    check(Money::decimal(1234) === '12.34');
    foreach (['{"merchant_order_no":"x","name":"x","amount_minor":1.5}',
        '{"merchant_order_no":"x","name":"x","amount_minor":0}',
        '{"merchant_order_no":"x","name":"x","amount_minor":10,"return_url":"https://evil.example"}'] as $body) {
        check($app->respond(signedRequest($c, 'app_a', 'POST', '/v1/orders', $body, 'idem-0001'))->status === 400);
    }
    check(countRows($db, 'orders') === 0);
    expectError(fn() => Form::parse('a=1&a=2'), 400);
    expectError(fn() => Form::parse('a=%ZZ'), 400);
});

test('checkout capability, CSRF, escaping and method locking', function () {
    [$c, $db, $app, $orders] = fixture();
    $order = createOrder($c, $app, 'app_a', 'xss-001', 'idem-0001', '<img src=x onerror=alert(1)>');
    $token = tokenOf($order);
    $page = $app->respond(new Request('GET', '/checkout/' . $token, [], ''));
    check($page->status === 200 && str_contains($page->body, '&lt;img') && !str_contains($page->body, '<img'));
    check($app->respond(new Request('GET', '/checkout/' . substr($token, 0, -1) . 'z', [], ''))->status === 404);
    check($app->respond(formRequest('/checkout/' . $token, ['csrf' => 'wrong', 'method' => 'alipay']))->status === 403);
    expectError(fn() => $orders->checkoutOrder($token, time() + Orders::CHECKOUT_TTL + 1), 410);
    selectMethod($app, $order);
    $csrf = $app->csrf($token, 'checkout-post-v1');
    check($app->respond(formRequest('/checkout/' . $token, ['csrf' => $csrf, 'method' => 'wxpay']))->status === 409);
    check($app->respond(formRequest('/checkout/' . $token, ['csrf' => $csrf, 'method' => 'evil']))->status === 400);
    check($app->respond(formRequest('/checkout/' . $token, ['csrf' => $csrf, 'method' => 'alipay" onclick="x']))->status === 400);
    check((int)$db->pdo->query("SELECT COUNT(*) FROM audit_log WHERE action='method_selected'")->fetchColumn() === 1);
});

test('provider confirmation validates signature, merchant, amount and method', function () {
    [$c, $db, $app, $orders] = fixture();
    $order = createOrder($c, $app);
    selectMethod($app, $order);
    $fields = paymentFields($order);
    $bad = callback($c, $fields);
    $bad = new Request('GET', str_replace('money=12.34', 'money=99.99', $bad->target), [], '');
    check($app->respond($bad)->status === 400);
    check($app->respond(callback($c, array_merge($fields, ['pid' => '9999'])))->status === 400);
    check($app->respond(callback($c, array_merge($fields, ['money' => '99.99'])))->status === 409);
    check($app->respond(callback($c, array_merge($fields, ['type' => 'wxpay'])))->status === 409);
    check($orders->find($order['order_id'])['status'] === 'pending' && countRows($db, 'outbox') === 0);
    $browser = $app->respond(callback($c, $fields, '/pay/epay/return'));
    check($browser->status === 303 && str_starts_with($browser->headers['Location'], 'https://app-a.example.com/return?'));
    check($orders->find($order['order_id'])['status'] === 'pending');
    check($app->respond(callback($c, $fields))->body === 'success');
    check($app->respond(callback($c, $fields))->body === 'success');
    check($orders->find($order['order_id'])['status'] === 'paid' && countRows($db, 'outbox') === 1);
    check($app->respond(callback($c, array_merge($fields, ['trade_no' => 'other'])))->status === 409);
    check((int)$db->pdo->query("SELECT COUNT(*) FROM audit_log WHERE action='paid'")->fetchColumn() === 1);
});

test('provider transaction ID is unique and failed commit rolls back', function () {
    [$c, $db, $app, $orders] = fixture();
    $one = createOrder($c, $app);
    $two = createOrder($c, $app, 'app_a', 'order-002', 'idem-0002');
    selectMethod($app, $one); selectMethod($app, $two);
    check($app->respond(callback($c, paymentFields($one)))->status === 200);
    check($app->respond(callback($c, paymentFields($two)))->status === 409);
    check($orders->find($two['order_id'])['status'] === 'pending' && countRows($db, 'outbox') === 1);
    $db->pdo->exec("CREATE TRIGGER fail_outbox BEFORE INSERT ON outbox BEGIN SELECT RAISE(ABORT, 'test failure'); END");
    try {
        $orders->confirm(['order_id' => $two['order_id'], 'method' => 'alipay',
            'amount_minor' => 1234, 'provider_trade_no' => 'upstream-002']);
        throw new RuntimeException('Expected rollback');
    } catch (PDOException) {}
    check($orders->find($two['order_id'])['status'] === 'pending' && countRows($db, 'outbox') === 1);
});

test('outbox retries, signs, deduplicates and requeues dead events', function () {
    [$c, $db, $app] = fixture();
    $order = createOrder($c, $app); selectMethod($app, $order);
    check($app->respond(callback($c, paymentFields($order)))->status === 200);
    $outbox = new Outbox($db);
    $now = time() + 1;
    check($outbox->runOne(fn() => false, $now) === 'retry');
    check($outbox->runOne(fn() => true, $now) === null);
    $job = $db->pdo->query('SELECT * FROM outbox')->fetch();
    $next = (int)$job['next_attempt_at'];
    $sent = [];
    check($outbox->runOne(function ($appId, $body, $eventId, $ts) use (&$sent, $c) {
        $sent = [$appId, json_decode($body, true), $eventId,
            WebhookSender::signature($body, $eventId, $ts, $c->apps[$appId]['webhook_secret'])];
        return true;
    }, $next) === 'delivered');
    check($sent[0] === 'app_a' && $sent[1]['event_id'] === $sent[2] && strlen($sent[3]) === 64);
    check($outbox->runOne(fn() => true, $next + 100) === null);
    $db->pdo->exec("UPDATE outbox SET state='pending', attempts=11, next_attempt_at=0, delivered_at=NULL");
    check($outbox->runOne(fn() => false, $next + 100) === 'dead');
    check($outbox->requeue($job['event_id'], $next + 200));
    check(!$outbox->requeue($job['event_id'], $next + 200));
    check($outbox->runOne(fn() => true, $next + 200) === 'delivered');
});

test('webhook network policy and URL constraints', function () {
    foreach (['127.0.0.1', '169.254.169.254', '0.0.0.0', '100.64.0.1', '192.0.2.1',
        '224.0.0.1', '::1', '10.0.0.1'] as $ip) {
        check(!NetworkPolicy::allowed($ip, []), 'Unexpectedly allowed ' . $ip);
    }
    check(NetworkPolicy::allowed('10.1.2.3', ['10.1.2.3']));
    check(!NetworkPolicy::allowed('10.1.2.4', ['10.1.2.3']));
    check(NetworkPolicy::allowed('8.8.8.8', []));
    foreach (['http://evil.example', 'https://user@evil.example/', "https://example.com/\r\nX: y", 'https://[::1]/'] as $url) {
        try { Url::parts($url); throw new RuntimeException('URL unexpectedly accepted'); }
        catch (InvalidArgumentException) {}
    }
    check(EpayProvider::sign(['b' => '2', 'a' => '1', 'sign' => 'ignored'], 'test-key') === md5('a=1&b=2test-key'));
    expectError(fn() => EpayProvider::sign(['name' => 'a&b=2'], 'test-key'), 400);
});

test('configuration rejects shared secrets across applications', function () {
    $secret = str_repeat('a', 64);
    try {
        new Config(['environment' => 'development', 'public_base_url' => 'http://127.0.0.1:8080',
            'checkout_secret' => str_repeat('c', 64), 'database' => ['dsn' => 'sqlite::memory:'],
            'provider' => ['driver' => 'demo', 'methods' => ['alipay']],
            'apps' => [
                'app_a' => ['keys' => ['key1' => $secret], 'webhook_secret' => str_repeat('w', 64),
                    'webhook_url' => 'https://a.example.com/hook'],
                'app_b' => ['keys' => ['key1' => $secret], 'webhook_secret' => str_repeat('v', 64),
                    'webhook_url' => 'https://b.example.com/hook'],
            ]]);
        throw new RuntimeException('Shared secret accepted');
    } catch (InvalidArgumentException) {}
});

test('webhook verification rejects tampering and stale signatures', function () {
    $secret = str_repeat('w', 64);
    $eventId = str_repeat('a', 32);
    $now = time();
    $body = json_encode(['event_id' => $eventId, 'type' => 'order.paid', 'data' => ['order_id' => 'test']], JSON_THROW_ON_ERROR);
    $signature = WebhookSender::signature($body, $eventId, $now, $secret);
    check(WebhookVerifier::verify($body, $eventId, (string)$now, $signature, $secret, $now)['event_id'] === $eventId);
    expectError(fn() => WebhookVerifier::verify($body . ' ', $eventId, (string)$now, $signature, $secret, $now), 401);
    expectError(fn() => WebhookVerifier::verify($body, $eventId, (string)$now, $signature, $secret, $now + 301), 401);
    expectError(fn() => WebhookVerifier::verify($body, str_repeat('b', 32), (string)$now, $signature, $secret, $now), 401);
});

test('demo payment is explicitly local and uses the same order flow', function () {
    [$c, $db, $app, $orders] = fixture('demo');
    $order = createOrder($c, $app);
    selectMethod($app, $order);
    $token = tokenOf($order);
    check($app->respond(formRequest('/demo/confirm/' . $token, ['csrf' => 'wrong']))->status === 403);
    $r = $app->respond(formRequest('/demo/confirm/' . $token,
        ['csrf' => $app->csrf($token, 'demo-confirm-v1')]));
    check($r->status === 303 && $orders->find($order['order_id'])['status'] === 'paid');
    check(countRows($db, 'outbox') === 1);
    check($app->respond(formRequest('/demo/confirm/' . $token,
        ['csrf' => $app->csrf($token, 'demo-confirm-v1')]))->status === 409);
});

require __DIR__ . '/page-proxy.php';
require __DIR__ . '/admin.php';
require __DIR__ . '/epay-compat.php';
require __DIR__ . '/qr-payment.php';
require __DIR__ . '/statements.php';

echo "$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
