<?php
declare(strict_types=1);
use Cashier\AdminAuth;
use Cashier\AdminOperations;
use Cashier\AdminSettings;
use Cashier\App;
use Cashier\Config;
use Cashier\Database;
use Cashier\EpayProvider;
use Cashier\Orders;
use Cashier\Request;
use Cashier\SecretBox;

function withAdminFixture(callable $test): void
{
    $dir = sys_get_temp_dir() . '/cashier-admin-test-' . bin2hex(random_bytes(12));
    mkdir($dir, 0700);
    $key = $dir . '/master.key';
    file_put_contents($key, base64_encode(random_bytes(32)) . "\n");
    chmod($key, 0600);
    $data = ['environment' => 'development', 'public_base_url' => 'http://127.0.0.1:8080',
        'checkout_secret' => str_repeat('c', 64), 'database' => ['dsn' => 'sqlite:' . $dir . '/db.sqlite'],
        'admin' => ['enabled' => true, 'key_file' => $key],
        'provider' => ['driver' => 'epay', 'pid' => '1234', 'key' => str_repeat('p', 32),
            'submit_url' => 'https://provider.example.com/submit.php', 'query_url' => 'https://provider.example.com/api.php',
            'methods' => ['alipay', 'wxpay']],
        'apps' => ['app_a' => ['keys' => ['key1' => str_repeat('a', 32)], 'webhook_secret' => str_repeat('w', 32),
            'webhook_url' => 'https://business.example.com/notify', 'return_url' => 'https://business.example.com/return']]];
    $path = $dir . '/config.json';
    file_put_contents($path, json_encode($data, JSON_THROW_ON_ERROR));
    try {
        $config = Config::loadBase($path);
        $db = new Database($config->database);
        $db->migrate();
        $stmt = $db->pdo->prepare('INSERT INTO admin_users (username, password_hash, enabled, created_at, updated_at) VALUES (?, ?, 1, ?, ?)');
        $stmt->execute(['admin', AdminAuth::passwordHash('test-admin-password'), time(), time()]);
        $test($config, $db, $path, (int)$db->pdo->lastInsertId());
    } finally {
        foreach (glob($dir . '/*') as $file) { unlink($file); }
        rmdir($dir);
    }
}

function adminRequest(string $method, string $path, array $form = [], string $cookie = '', string $peer = '127.0.0.1'): Request
{
    $headers = $cookie === '' ? [] : ['cookie' => $cookie];
    if ($method === 'POST') { $headers['content-type'] = 'application/x-www-form-urlencoded'; }
    return new Request($method, $path, $headers, $method === 'POST' ? http_build_query($form) : '', $peer);
}

test('admin login, CSRF, session expiry and password confirmation', function () {
    withAdminFixture(function (Config $config, Database $db) {
        $app = new App($config, $db);
        $login = $app->respond(adminRequest('GET', '/admin/login'));
        check($login->status === 200);
        $cookie = explode(';', $login->headers['Set-Cookie'])[0];
        $csrf = explode('=', $cookie, 2)[1];
        check($app->respond(adminRequest('POST', '/admin/login', ['csrf' => 'bad', 'username' => 'admin',
            'password' => 'test-admin-password'], $cookie))->status === 403);
        $response = $app->respond(adminRequest('POST', '/admin/login', ['csrf' => $csrf, 'username' => 'admin',
            'password' => 'test-admin-password'], $cookie));
        check($response->status === 303);
        $sessionCookie = explode(';', $response->headers['Set-Cookie'])[0];
        $auth = new AdminAuth($config, $db, SecretBox::fromFile($config->adminKeyFile));
        $session = $auth->session(adminRequest('GET', '/admin/orders', [], $sessionCookie));
        check($session !== null);
        check($app->respond(adminRequest('GET', '/admin/orders', [], $sessionCookie))->status === 200);
        check($app->respond(adminRequest('POST', '/admin/action', ['csrf' => $session['csrf'], 'action' => 'app_toggle',
            'app_id' => 'app_a', 'revision' => '0', 'password' => 'wrong'], $sessionCookie))->status === 403);
        $db->pdo->exec('UPDATE admin_sessions SET last_seen = 0');
        check($auth->session(adminRequest('GET', '/admin/orders', [], $sessionCookie)) === null);
        for ($i = 0; $i < 8; $i++) { check($auth->verify('unknown', 'wrong', '192.0.2.1', 'login') === null); }
        expectError(fn() => $auth->verify('admin', 'test-admin-password', '192.0.2.1', 'login'), 429);
    });
});

test('admin settings encrypt secrets, rotate keys and reject stale writes', function () {
    withAdminFixture(function (Config $config, Database $db, string $path, int $actor) {
        $ops = new AdminOperations($config, $db);
        $secrets = $ops->update('app_create', ['app_id' => 'app_b', 'webhook_url' => 'https://b.example.com/notify',
            'return_url' => 'https://b.example.com/return'], 0, $actor);
        check(count($secrets) === 2);
        $next = Config::load($path);
        check($next->settingsRevision === 1 && isset($next->apps['app_b']));
        $ciphertext = $db->pdo->query('SELECT ciphertext FROM admin_settings_history WHERE revision = 1')->fetchColumn();
        foreach ($secrets as $secret) { check(!str_contains($ciphertext, $secret)); }
        check(!str_contains($ciphertext, $config->provider['key']));
        expectError(fn() => $ops->update('app_toggle', ['app_id' => 'app_a'], 0, $actor), 409);
        $ops = new AdminOperations($next, $db);
        $key = $ops->update('key_add', ['app_id' => 'app_b', 'key_id' => 'key2'], 1, $actor);
        check(count($key) === 1);
        $next = Config::load($path);
        (new AdminOperations($next, $db))->update('key_remove', ['app_id' => 'app_b', 'key_id' => 'key1'], 2, $actor);
        $next = Config::load($path);
        check(!isset($next->apps['app_b']['keys']['key1']) && isset($next->apps['app_b']['keys']['key2']));
        expectError(fn() => (new AdminOperations($next, $db))->update('key_remove', ['app_id' => 'app_b', 'key_id' => 'key2'], 3, $actor), 400);
        check((int)$db->pdo->query('SELECT COUNT(*) FROM admin_audit')->fetchColumn() === 3);
    });
});

test('provider revisions preserve old order callbacks after rotation', function () {
    withAdminFixture(function (Config $config, Database $db, string $path, int $actor) {
        $orders = new Orders($config, $db);
        [$old] = $orders->create('app_a', 'idem-old-001', ['merchant_order_no' => 'old-001', 'name' => '旧订单', 'amount_minor' => 123]);
        $form = ['pid' => '9876', 'provider_key' => str_repeat('q', 32), 'submit_url' => 'https://next.example.com/submit.php',
            'query_url' => 'https://next.example.com/api.php', 'methods' => 'alipay,wxpay'];
        (new AdminOperations($config, $db))->update('provider_save', $form, 0, $actor);
        $next = Config::load($path);
        $orders = new Orders($next, $db);
        [$new] = $orders->create('app_a', 'idem-new-001', ['merchant_order_no' => 'new-001', 'name' => '新订单', 'amount_minor' => 123]);
        check($orders->providerConfig($old['order_id'])->provider['pid'] === '1234');
        check($orders->providerConfig($new['order_id'])->provider['pid'] === '9876');
        $form['pid'] = '5555'; $form['provider_key'] = str_repeat('r', 32);
        (new AdminOperations($next, $db))->update('provider_save', $form, 1, $actor);
        $latest = Config::load($path);
        $orders = new Orders($latest, $db);
        check($orders->providerConfig($new['order_id'])->provider['pid'] === '9876');
        $orders->selectMethod($orders->token($old['order_id']), 'alipay');
        $fields = ['pid' => '1234', 'out_trade_no' => $old['order_id'], 'trade_no' => 'trade-001',
            'type' => 'alipay', 'money' => '1.23', 'trade_status' => 'TRADE_SUCCESS'];
        $fields['sign'] = EpayProvider::sign($fields, $config->provider['key']);
        $fields['sign_type'] = 'MD5';
        $response = (new App($latest, $db))->respond(new Request('GET', '/pay/epay/notify?' . http_build_query($fields), [], ''));
        check($response->status === 200 && $response->body === 'success');
        check($orders->find($old['order_id'])['status'] === 'paid');
    });
});

test('payment proxy settings require admin confirmation and are versioned for new orders', function () {
    withAdminFixture(function (Config $config, Database $db, string $path, int $actor) {
        $auth = new AdminAuth($config, $db, SecretBox::fromFile($config->adminKeyFile));
        $user = $db->pdo->query('SELECT * FROM admin_users LIMIT 1')->fetch();
        $cookie = explode(';', $auth->start($user))[0];
        $session = $auth->session(adminRequest('GET', '/admin/provider', [], $cookie));
        $app = new App($config, $db);
        $page = $app->respond(adminRequest('GET', '/admin/provider', [], $cookie));
        check(str_contains($page->body, 'provider_proxy_save') && str_contains($page->body, 'name="page_proxy_enabled"'));
        $orders = new Orders($config, $db);
        [$old] = $orders->create('app_a', 'idem-proxy-old', ['merchant_order_no' => 'proxy-old', 'name' => '旧订单', 'amount_minor' => 123]);
        $form = ['action' => 'provider_proxy_save', 'revision' => '0', 'password' => 'wrong',
            'csrf' => $session['csrf'], 'page_proxy_enabled' => '1',
            'page_proxy_replacements' => '[{"find":"旧文字","replace":"新文字"}]'];
        check($app->respond(adminRequest('POST', '/admin/action', $form, $cookie))->status === 403);
        $form['password'] = 'test-admin-password';
        $result = $app->respond(adminRequest('POST', '/admin/action', $form, $cookie));
        check($result->status === 303 && str_starts_with($result->headers['Location'], '/admin/provider'));
        $next = Config::load($path);
        check($next->provider['page_proxy_enabled'] === true);
        check($next->provider['page_proxy_replacements'][0]['replace'] === '新文字');
        $orders = new Orders($next, $db);
        [$new] = $orders->create('app_a', 'idem-proxy-new', ['merchant_order_no' => 'proxy-new', 'name' => '新订单', 'amount_minor' => 123]);
        check(($orders->providerConfig($old['order_id'])->provider['page_proxy_enabled'] ?? false) === false);
        check($orders->providerConfig($new['order_id'])->provider['page_proxy_enabled'] === true);
        $ops = new AdminOperations($next, $db);
        foreach (['{}', 'null', '[{"find":"","replace":"x"}]', 'not-json'] as $bad) {
            expectError(fn() => $ops->update('provider_proxy_save', ['page_proxy_replacements' => $bad], 1, $actor), 400);
        }
        $ops->update('provider_proxy_save', ['page_proxy_replacements' => '[]'], 1, $actor);
        check(Config::load($path)->provider['page_proxy_enabled'] === false);
    });
});

test('admin reconciliation checks upstream amount and requeues only dead notifications', function () {
    withAdminFixture(function (Config $config, Database $db, string $path, int $actor) {
        $orders = new Orders($config, $db);
        [$order] = $orders->create('app_a', 'idem-reconcile', ['merchant_order_no' => 'reconcile-1', 'name' => '订单', 'amount_minor' => 123]);
        $id = $order['order_id'];
        $orders->selectMethod($orders->token($id), 'alipay');
        $pending = new AdminOperations($config, $db, static fn() => null);
        check($pending->reconcile($id, $actor) === 'still_pending');
        $bad = new AdminOperations($config, $db, static fn() => ['order_id' => $id, 'method' => 'alipay',
            'amount_minor' => 124, 'provider_trade_no' => 'trade-1']);
        expectError(fn() => $bad->reconcile($id, $actor), 502);
        check($orders->find($id)['status'] === 'pending');
        $paid = new AdminOperations($config, $db, static fn() => ['order_id' => $id, 'method' => 'alipay',
            'amount_minor' => 123, 'provider_trade_no' => 'trade-1']);
        check($paid->reconcile($id, $actor) === 'reconciled');
        check($paid->reconcile($id, $actor) === 'already_paid');
        $event = $db->pdo->query('SELECT event_id FROM outbox')->fetchColumn();
        expectError(fn() => $paid->requeue($event, $actor), 409);
        $db->pdo->exec("UPDATE outbox SET state = 'dead', attempts = 12");
        check($paid->requeue($event, $actor) === $id);
        check($db->pdo->query('SELECT state FROM outbox')->fetchColumn() === 'pending');
    });
});

test('admin pages retain accessible navigation, forms and local assets', function () {
    withAdminFixture(function (Config $config, Database $db) {
        $auth = new AdminAuth($config, $db, SecretBox::fromFile($config->adminKeyFile));
        $user = $db->pdo->query('SELECT * FROM admin_users LIMIT 1')->fetch();
        $cookie = explode(';', $auth->start($user))[0];
        $app = new App($config, $db);
        $pages = [
            '/admin/orders' => ['订单管理', '订单列表', 'name="q"'],
            '/admin/apps' => ['业务与密钥', 'app_create', 'key_add'],
            '/admin/provider' => ['上游设置', 'provider_save', 'name="provider_key"'],
            '/admin/audit' => ['操作记录', '最近操作', 'scope="col"'],
            '/admin/account' => ['账号安全', 'password_change', 'name="new_password"'],
        ];
        foreach ($pages as $path => $expected) {
            $response = $app->respond(adminRequest('GET', $path, [], $cookie));
            check($response->status === 200);
            foreach (array_merge($expected, ['class="desktop-nav"', 'class="mobile-menu"',
                'aria-current="page"', '/admin.css?v=', '/admin.js?v=']) as $fragment) {
                check(str_contains($response->body, $fragment), 'Missing page element ' . $fragment);
            }
            check(!str_contains($response->body, $config->provider['key']));
        }
        $login = $app->respond(adminRequest('GET', '/admin/login'));
        check($login->status === 200 && str_contains($login->body, 'autocomplete="current-password"'));
        check(!str_contains($login->body, 'class="desktop-nav"'));
    });
});
