<?php
declare(strict_types=1);

use Cashier\EpayProvider;
use Cashier\PaymentPageProxy;

function expectProxyFailure(callable $fn): void
{
    try {
        $fn();
    } catch (RuntimeException|InvalidArgumentException $e) {
        return;
    }
    throw new RuntimeException('Expected payment page proxy failure');
}

function proxyPng(): string
{
    return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/aX8AAAAASUVORK5CYII=', true);
}

test('payment page proxy renders static content with bounded literal replacements and local images', function () {
    $calls = [];
    $proxy = new PaymentPageProxy(static function ($method, $url, $fields) use (&$calls) {
        $calls[] = [$method, $url, $fields];
        if ($method === 'POST') {
            return ['status' => 302, 'location' => '/pay/page', 'body' => '', 'type' => ''];
        }
        if ($url === 'https://provider.example.com/pay/page') {
            return ['status' => 200, 'type' => 'text/html; charset=utf-8', 'body' =>
                '<html><head><style>.qr{width:100px}</style><link rel="stylesheet" href="/pay/site.css">' .
                '<script>alert(1)</script></head>' .
                '<body onload="alert(1)"><div id="notice">原文字</div>' .
                '<img class="qr" src="../qr.png" onerror="alert(1)">' .
                '<a href="https://other.example/">提示</a><iframe src="https://other.example/"></iframe></body></html>'];
        }
        if ($url === 'https://provider.example.com/pay/site.css') {
            return ['status' => 200, 'type' => 'text/css', 'body' => '.notice{color:green}'];
        }
        return ['status' => 200, 'type' => 'image/png', 'body' => proxyPng()];
    });
    $provider = ['page_proxy_enabled' => true,
        'page_proxy_replacements' => [['find' => '<div id="notice">原文字</div>', 'replace' => '<div id="notice">新文字</div>']]];
    $form = ['action' => 'https://provider.example.com/submit.php', 'fields' => ['pid' => '1234', 'sign' => 'signed']];
    $response = $proxy->render($form, $provider);
    check($response->status === 200 && str_contains(html_entity_decode($response->body, ENT_QUOTES | ENT_HTML5, 'UTF-8'), '新文字'));
    check(str_contains($response->body, 'data:image/png;base64,') && str_contains($response->body, '.qr') &&
        str_contains($response->body, '.notice{color:green}'));
    foreach (['<script', '<iframe', 'onload', 'onerror', 'href=', 'other.example'] as $blocked) {
        check(!str_contains($response->body, $blocked), 'Unexpected active content: ' . $blocked);
    }
    check(str_contains($response->headers['Content-Security-Policy'], 'sandbox'));
    check($calls[0] === ['POST', $form['action'], $form['fields']]);
    check($calls[1] === ['GET', 'https://provider.example.com/pay/page', null]);
    check($calls[2] === ['GET', 'https://provider.example.com/pay/site.css', null]);
    check($calls[3] === ['GET', 'https://provider.example.com/pay/../qr.png', null]);
    check(count($calls) === 4);
});

test('payment page proxy refuses cross-origin, interactive, oversized and unsafe responses', function () {
    $form = ['action' => 'https://provider.example.com/submit.php', 'fields' => []];
    $settings = ['page_proxy_enabled' => true];
    $calls = 0;
    $redirect = new PaymentPageProxy(static function () use (&$calls) {
        $calls++;
        return ['status' => 302, 'location' => 'https://other.example/pay', 'body' => '', 'type' => ''];
    });
    expectProxyFailure(fn() => $redirect->render($form, $settings));
    check($calls === 1);
    foreach ([
        '<body><form><input type="password"></form></body>',
        '<body><img src="https://other.example/qr.png"></body>',
        '<body><img src="data:image/svg+xml;base64,PHN2Zz4="></body>',
        '<body><script>document.write("payment")</script></body>',
        '<body>' . str_repeat('x', 1048577) . '</body>',
    ] as $html) {
        $proxy = new PaymentPageProxy(static fn() => ['status' => 200, 'type' => 'text/html', 'body' => $html]);
        expectProxyFailure(fn() => $proxy->render($form, $settings));
    }
    $proxy = new PaymentPageProxy(static fn() => ['status' => 200, 'type' => 'text/html', 'body' => '<div>aaaa</div>']);
    expectProxyFailure(fn() => $proxy->render($form, ['page_proxy_enabled' => true,
        'page_proxy_replacements' => [['find' => 'a', 'replace' => str_repeat('x', 512)],
            ['find' => 'x', 'replace' => str_repeat('y', 512)]]]));
    expectProxyFailure(fn() => $proxy->render($form, []));
});

test('checkout proxy is opt-in and exposes an explicit direct fallback', function () {
    $calls = 0;
    $proxy = new PaymentPageProxy(static function ($method, $url, $fields) use (&$calls) {
        $calls++;
        check($method === 'POST' && $fields['type'] === 'alipay');
        $sign = $fields['sign'];
        check($sign === EpayProvider::sign($fields, str_repeat('p', 32)));
        check(!in_array(str_repeat('p', 32), $fields, true));
        return ['status' => 200, 'type' => 'text/html', 'body' => '<body><div>支付提示</div></body>'];
    });
    [$config, , $app, $orders] = fixture('epay', ['page_proxy_enabled' => true], $proxy);
    $order = createOrder($config, $app);
    $token = tokenOf($order);
    $form = ['csrf' => $app->csrf($token, 'checkout-post-v1'), 'method' => 'alipay'];
    check($app->respond(formRequest('/checkout/' . $token, $form))->status === 200 && $calls === 1);
    $form['direct'] = '1';
    $direct = $app->respond(formRequest('/checkout/' . $token, $form));
    check($direct->status === 200 && str_contains($direct->body, 'provider-form') && $calls === 1);
    check($orders->find($order['order_id'])['status'] === 'pending');
    $form['direct'] = '0';
    check($app->respond(formRequest('/checkout/' . $token, $form))->status === 400);

    $fail = new PaymentPageProxy(static fn() => ['status' => 503, 'type' => 'text/html', 'body' => '']);
    [$config, , $app] = fixture('epay', ['page_proxy_enabled' => true], $fail);
    $order = createOrder($config, $app);
    $token = tokenOf($order);
    $response = $app->respond(formRequest('/checkout/' . $token,
        ['csrf' => $app->csrf($token, 'checkout-post-v1'), 'method' => 'alipay']));
    check($response->status === 200 && str_contains($response->body, '使用上游原支付页') &&
        str_contains($response->body, 'http_503'));
    [$config, , $app] = fixture('epay', [], $proxy);
    $order = createOrder($config, $app);
    selectMethod($app, $order);
    check($calls === 1);
});

test('payment page proxy diagnostics expose only fixed codes', function () {
    check(PaymentPageProxy::failureCode(new RuntimeException('Payment page request failed (curl=28)')) === 'curl_28');
    check(PaymentPageProxy::failureCode(new RuntimeException('Cross-origin payment page resource')) === 'cross_origin');
    check(PaymentPageProxy::failureCode(new RuntimeException('secret URL or credential')) === 'unexpected');
});
