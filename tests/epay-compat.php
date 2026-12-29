<?php
declare(strict_types=1);

use Cashier\AdminOperations;
use Cashier\App;
use Cashier\Config;
use Cashier\Database;
use Cashier\EpayCompat;
use Cashier\EpayProvider;
use Cashier\Orders;
use Cashier\Outbox;
use Cashier\Request;

function legacySigned(array $fields, string $key): array
{
    $fields['sign'] = EpayCompat::sign($fields, $key);
    $fields['sign_type'] = 'MD5';
    return $fields;
}

test('EPay V1 compatibility is opt-in, isolated and idempotent', function () {
    withAdminFixture(function (Config $config, Database $db, string $path, int $actor) {
        $form = ['app_id' => 'legacy_a', 'epay_pid' => '2001',
            'epay_notify_url' => 'https://legacy-a.example.com/notify',
            'epay_return_url' => 'https://legacy-a.example.com/return'];
        $ops = new AdminOperations($config, $db);
        $key = $ops->update('app_epay_create', $form, 0, $actor)['易支付密钥'];
        $config = Config::load($path);
        $form['app_id'] = 'legacy_b';
        $form['epay_pid'] = '2002';
        $form['epay_notify_url'] = 'https://legacy-b.example.com/notify';
        $form['epay_return_url'] = '';
        $otherKey = (new AdminOperations($config, $db))->update('app_epay_create', $form, 1, $actor)['易支付密钥'];
        $config = Config::load($path);
        $fields = ['pid' => '2001', 'type' => 'alipay', 'out_trade_no' => 'legacy-001',
            'notify_url' => 'https://legacy-a.example.com/notify', 'return_url' => 'https://legacy-a.example.com/return',
            'name' => '测试商品', 'money' => '12.34', 'param' => 'ref-1', 'sitename' => '测试'];
        $signed = legacySigned($fields, $key);
        $app = new App($config, $db);
        check($app->respond(formRequest('/mapi.php', $signed))->status === 404);
        (new AdminOperations($config, $db))->update('epay_compat_save', ['epay_compat_enabled' => '1'], 2, $actor);
        $config = Config::load($path);
        $app = new App($config, $db);
        $response = $app->respond(formRequest('/mapi.php', $signed));
        $result = json_decode($response->body, true, 16, JSON_THROW_ON_ERROR);
        check($response->status === 200 && $result['code'] === 1 && str_contains($result['payurl'], '/checkout/'));
        $id = $result['trade_no'];
        $again = $app->respond(new Request('GET', '/submit.php?' . http_build_query($signed), [], ''));
        check($again->status === 303 && $again->headers['Location'] === $result['payurl']);
        $changed = $fields; $changed['money'] = '99.00';
        $conflict = $app->respond(formRequest('/mapi.php', legacySigned($changed, $key)));
        check(json_decode($conflict->body, true)['code'] === 0);
        $bad = $signed; $bad['notify_url'] = 'https://other.example.com/notify';
        check(json_decode($app->respond(formRequest('/mapi.php', $bad))->body, true)['code'] === 0);
        check(json_decode($app->respond(formRequest('/mapi.php', legacySigned(
            array_replace($fields, ['notify_url' => 'https://other.example.com/notify']), $key)))->body, true)['code'] === 0);
        check(json_decode($app->respond(formRequest('/mapi.php', legacySigned($fields, $otherKey)))->body, true)['code'] === 0);
        $query = ['act' => 'order', 'pid' => '2001', 'out_trade_no' => 'legacy-001'];
        $found = $app->respond(formRequest('/api.php', legacySigned($query, $key)));
        check(json_decode($found->body, true)['trade_no'] === $id);
        $query['key'] = $key;
        check(json_decode($app->respond(formRequest('/api.php', $query))->body, true)['status'] === 0);
        check(json_decode($app->respond(new Request('GET', '/api.php?' . http_build_query($query), [], ''))->body, true)['code'] === 0);
        $query = ['act' => 'order', 'pid' => '2002', 'out_trade_no' => 'legacy-001'];
        check(json_decode($app->respond(formRequest('/api.php', legacySigned($query, $otherKey)))->body, true)['code'] === 0);
        check($app->respond(signedRequest($config, 'legacy_a', 'GET', '/v1/orders/' . $id))->status === 401);
        $orders = new Orders($config, $db);
        check($orders->find($id)['payment_method'] === 'alipay' && $orders->find($id)['status'] === 'pending');
        check(countRows($db, 'orders') === 1);
        $native = createOrder($config, $app);
        check($orders->find($native['order_id'])['app_id'] === 'app_a');
    });
});

test('EPay callbacks retain order credentials after rotation and disabling compatibility', function () {
    withAdminFixture(function (Config $config, Database $db, string $path, int $actor) {
        $ops = new AdminOperations($config, $db);
        $key = $ops->update('app_epay_create', ['app_id' => 'legacy', 'epay_pid' => '3001',
            'epay_notify_url' => 'https://legacy.example.com/notify?channel=one&source=shop',
            'epay_return_url' => 'https://legacy.example.com/return?from=checkout'], 0, $actor)['易支付密钥'];
        $config = Config::load($path);
        (new AdminOperations($config, $db))->update('epay_compat_save', ['epay_compat_enabled' => '1'], 1, $actor);
        $config = Config::load($path);
        $fields = legacySigned(['pid' => '3001', 'type' => 'wxpay', 'out_trade_no' => 'legacy-002',
            'notify_url' => 'https://legacy.example.com/notify?channel=one&source=shop',
            'return_url' => 'https://legacy.example.com/return?from=checkout',
            'name' => '测试', 'money' => '12.34', 'param' => 'ref-2'], $key);
        $app = new App($config, $db);
        $result = json_decode($app->respond(formRequest('/mapi.php', $fields))->body, true);
        $id = $result['trade_no'];
        $payment = ['pid' => '1234', 'out_trade_no' => $id, 'trade_no' => 'upstream-legacy-2',
            'type' => 'wxpay', 'money' => '12.34', 'trade_status' => 'TRADE_SUCCESS'];
        $compat = new EpayCompat($config, $db);
        check($compat->notificationUrl($id) === null);
        check($app->respond(callback($config, $payment, '/pay/epay/return'))->status === 200);
        (new AdminOperations($config, $db))->update('app_epay_rotate', ['app_id' => 'legacy'], 2, $actor);
        $config = Config::load($path);
        (new AdminOperations($config, $db))->update('epay_compat_save', [], 3, $actor);
        $config = Config::load($path);
        $app = new App($config, $db);
        check($app->respond(formRequest('/mapi.php', $fields))->status === 404);
        check($app->respond(callback($config, $payment))->body === 'success');
        check($app->respond(callback($config, $payment))->body === 'success');
        $compat = new EpayCompat($config, $db);
        $url = $compat->notificationUrl($id);
        check(str_starts_with($url, 'https://legacy.example.com/notify?channel=one&source=shop&'));
        parse_str(parse_url($url, PHP_URL_QUERY), $notice);
        check($notice['sign'] === EpayCompat::sign($notice, $key));
        check($notice['trade_no'] === $id && $notice['param'] === 'ref-2' && $notice['trade_status'] === 'TRADE_SUCCESS');
        $return = $app->respond(callback($config, $payment, '/pay/epay/return'));
        check($return->status === 303 && str_starts_with($return->headers['Location'], 'https://legacy.example.com/return?'));
        parse_str(parse_url($return->headers['Location'], PHP_URL_QUERY), $returned);
        check($returned['sign'] === EpayCompat::sign($returned, $key) && $returned['from'] === 'checkout');
        $calls = [];
        $outbox = new Outbox($db);
        check($outbox->runOne(static function ($appId, $body, $event, $time, $orderId) use (&$calls) {
            $calls[] = [$appId, $orderId]; return true;
        }) === 'delivered');
        check($calls === [['legacy', $id]] && $outbox->runOne(static fn() => true) === null);
    });
});

test('EPay administration validates merchant IDs, preserves settings and protects native access', function () {
    withAdminFixture(function (Config $config, Database $db, string $path, int $actor) {
        $ops = new AdminOperations($config, $db);
        $fields = ['app_id' => 'legacy', 'epay_pid' => '4001', 'epay_notify_url' => 'https://legacy.example.com/notify',
            'epay_return_url' => ''];
        $key = $ops->update('app_epay_create', $fields, 0, $actor)['易支付密钥'];
        $config = Config::load($path);
        $ops = new AdminOperations($config, $db);
        expectError(fn() => $ops->update('app_epay_create', array_replace($fields, ['app_id' => 'another']), 1, $actor), 400);
        expectError(fn() => $ops->update('app_epay_save', array_replace($fields,
            ['epay_notify_url' => 'https://legacy.example.com/notify?pid=1']), 1, $actor), 400);
        $ops->update('epay_compat_save', ['epay_compat_enabled' => '1'], 1, $actor);
        $config = Config::load($path);
        check($config->epayCompatEnabled && $config->apps['legacy']['epay']['key'] === $key);
        (new AdminOperations($config, $db))->update('app_update', ['app_id' => 'legacy',
            'webhook_url' => 'https://legacy.example.com/json'], 2, $actor);
        $config = Config::load($path);
        check($config->apps['legacy']['native_enabled'] === true && $config->epayCompatEnabled);
        $app = new App($config, $db);
        $order = createOrder($config, $app, 'legacy');
        check($order['status'] === 'pending');
    });
});
