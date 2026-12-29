<?php
declare(strict_types=1);

use Cashier\AdminOperations;
use Cashier\App;
use Cashier\Config;
use Cashier\Database;
use Cashier\EpayProvider;
use Cashier\Orders;
use Cashier\QrPayment;
use Cashier\Request;

test('API QR mode creates once, encrypts the code and displays it on the gateway', function () {
    [$config, $db, , $orders] = fixture('epay', ['page_proxy_enabled' => true, 'page_proxy_mode' => 'api_qr',
        'page_proxy_api_url' => 'https://provider.example.com/mapi.php']);
    $calls = 0;
    $qr = new QrPayment($config, $db, static function ($url, $fields) use (&$calls) {
        $calls++;
        check($url === 'https://provider.example.com/mapi.php');
        check($fields['sign'] === EpayProvider::sign($fields, str_repeat('p', 32)));
        return ['status' => 200, 'body' => json_encode(['code' => 200, 'out_trade_no' => $fields['out_trade_no'],
            'type' => $fields['type'], 'money' => $fields['money'], 'qrcode' => 'weixin://wxpay/bizpayurl?pr=test&x=1'])];
    });
    $app = new App($config, $db, null, $qr);
    $order = createOrder($config, $app);
    $token = tokenOf($order);
    $form = ['csrf' => $app->csrf($token, 'checkout-post-v1'), 'method' => 'wxpay'];
    $response = $app->respond(formRequest('/checkout/' . $token, $form));
    check($response->status === 303 && $response->headers['Location'] === '/checkout/' . $token . '/code');
    $page = $app->respond(new Request('GET', $response->headers['Location'], [], ''));
    check($page->status === 200 && str_contains($page->body, '扫码支付') && str_contains($page->body, '/payment-qr.js'));
    check(str_contains(html_entity_decode($page->body, ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'weixin://wxpay/bizpayurl?pr=test&x=1'));
    $stored = $db->pdo->query('SELECT payload FROM payment_qr')->fetchColumn();
    check(is_string($stored) && !str_contains($stored, 'weixin://'));
    check($app->respond(formRequest('/checkout/' . $token, $form))->status === 303 && $calls === 1);
    check($orders->find($order['order_id'])['status'] === 'pending');
    $orders->confirm(['order_id' => $order['order_id'], 'method' => 'wxpay', 'amount_minor' => 1234,
        'provider_trade_no' => 'qr-test-1']);
    check(str_contains($app->respond(new Request('GET', $response->headers['Location'], [], ''))->body, '支付已确认'));
});

test('API QR failures and interrupted requests never resubmit automatically', function () {
    [$config, $db] = fixture('epay', ['page_proxy_enabled' => true, 'page_proxy_mode' => 'api_qr',
        'page_proxy_api_url' => 'https://provider.example.com/mapi.php']);
    $calls = 0;
    $qr = new QrPayment($config, $db, static function () use (&$calls) {
        $calls++;
        throw new RuntimeException('sensitive transport details');
    });
    $app = new App($config, $db, null, $qr);
    $order = createOrder($config, $app);
    $token = tokenOf($order);
    $form = ['csrf' => $app->csrf($token, 'checkout-post-v1'), 'method' => 'alipay'];
    $app->respond(formRequest('/checkout/' . $token, $form));
    $page = $app->respond(new Request('GET', '/checkout/' . $token . '/code', [], ''));
    check(str_contains($page->body, 'api_network') && str_contains($page->body, 'action="/checkout/' . $token . '"'));
    check(!str_contains($page->body, 'sensitive transport details'));
    $app->respond(formRequest('/checkout/' . $token, $form));
    check($calls === 1);
    $form['direct'] = '1';
    check(str_contains($app->respond(formRequest('/checkout/' . $token, $form))->body, 'provider-form') && $calls === 1);
    $db->pdo->exec("UPDATE payment_qr SET state = 'creating', created_at = 0");
    check($qr->read($order['order_id'])['reason'] === 'api_interrupted');
    unset($form['direct']);
    $app->respond(formRequest('/checkout/' . $token, $form));
    check($calls === 1);
});

test('API QR settings validate and are versioned', function () {
    withAdminFixture(function (Config $config, Database $db, string $path, int $actor) {
        $ops = new AdminOperations($config, $db);
        expectError(fn() => $ops->update('provider_proxy_save', ['page_proxy_enabled' => '1',
            'page_proxy_mode' => 'api_qr', 'page_proxy_api_url' => 'http://example.com/mapi.php'], 0, $actor), 400);
        $ops->update('provider_proxy_save', ['page_proxy_enabled' => '1', 'page_proxy_mode' => 'api_qr',
            'page_proxy_api_url' => 'https://provider.example.com/mapi.php'], 0, $actor);
        $next = Config::load($path);
        check($next->provider['page_proxy_mode'] === 'api_qr');
        check(QrPayment::suggestUrl('https://provider.example.com/submit.php') === 'https://provider.example.com/mapi.php');
        check(QrPayment::suggestUrl('https://provider.example.com/pay') === '');
    });
});

test('API QR rejects mismatched and malformed responses', function () {
    foreach (['order', 'amount', 'method', 'scheme', 'code', 'json'] as $case) {
        [$config, $db] = fixture('epay', ['page_proxy_enabled' => true, 'page_proxy_mode' => 'api_qr',
            'page_proxy_api_url' => 'https://provider.example.com/mapi.php']);
        $qr = new QrPayment($config, $db, static function ($url, $fields) use ($case) {
            $data = ['code' => 200, 'out_trade_no' => $fields['out_trade_no'], 'type' => $fields['type'],
                'money' => $fields['money'], 'qrcode' => 'weixin://wxpay/test'];
            if ($case === 'order') { $data['out_trade_no'] = 'wrong'; }
            if ($case === 'amount') { $data['money'] = ['invalid']; }
            if ($case === 'method') { $data['type'] = 'alipay'; }
            if ($case === 'scheme') { $data['qrcode'] = 'javascript:alert(1)'; }
            if ($case === 'code') { $data['code'] = ['200']; }
            return ['status' => 200, 'body' => $case === 'json' ? '{' : json_encode($data)];
        });
        $app = new App($config, $db, null, $qr);
        $order = createOrder($config, $app);
        $token = tokenOf($order);
        $app->respond(formRequest('/checkout/' . $token, [
            'csrf' => $app->csrf($token, 'checkout-post-v1'), 'method' => 'wxpay']));
        $row = $qr->read($order['order_id']);
        check($row['state'] === 'failed' && $row['reason'] === ($case === 'scheme' ? 'api_no_qr' : 'api_response'));
    }
});
