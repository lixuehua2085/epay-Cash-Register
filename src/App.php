<?php
declare(strict_types=1);
namespace Cashier;

final class App
{
    private Orders $orders;
    private Auth $auth;

    public function __construct(private Config $config, private Database $db, private ?PaymentPageProxy $pageProxy = null,
        private ?QrPayment $qrPayment = null)
    {
        $this->orders = new Orders($config, $db);
        $this->auth = new Auth($config, $db);
    }

    public function csrf(string $token, string $purpose): string
    {
        return hash_hmac('sha256', $purpose . "\n" . $token, $this->config->checkoutSecret);
    }

    private function checkCsrf(string $token, string $purpose, array $form): void
    {
        if (!isset($form['csrf']) || !hash_equals($this->csrf($token, $purpose), $form['csrf'])) {
            throw new HttpError(403, 'invalid_csrf');
        }
    }

    private function returnToApp(array $order): Response
    {
        $legacy = (new EpayCompat($this->config, $this->db))->browserReturn($order);
        if ($legacy !== null) { return $legacy; }
        $url = $this->config->apps[$order['app_id']]['return_url'] ?? '';
        if ($url !== '') {
            return Response::redirect(Url::addQuery($url, ['order_id' => $order['id'],
                'merchant_order_no' => $order['merchant_order_no']]));
        }
        return Response::html(View::message($order['status'] === 'paid' ? '支付已确认' : '正在确认支付',
            '请以业务系统查询到的订单状态为准。'));
    }

    public function handle(Request $request): Response
    {
        [$path, $query] = array_pad(explode('?', $request->target, 2), 2, '');
        $method = $request->method;
        if ($path === '/admin' || str_starts_with($path, '/admin/')) {
            if (!$this->config->adminEnabled) {
                throw new HttpError(404, 'route_not_found');
            }
            return (new AdminController($this->config, $this->db))->handle($request, $path, $query);
        }
        if ($path === '/healthz' && $method === 'GET' && $query === '') {
            $this->db->pdo->query('SELECT 1');
            return Response::json(['status' => 'ok']);
        }
        if (in_array($path, ['/submit.php', '/mapi.php', '/api.php'], true)) {
            return (new EpayCompat($this->config, $this->db))->handle($request, $path);
        }
        if (str_starts_with($path, '/v1/')) {
            if ($query !== '' || str_contains($request->target, '?')) {
                throw new HttpError(400, 'query_not_allowed');
            }
            if ($path === '/v1/orders' && $method === 'POST') {
                $app = $this->auth->authenticate($request);
                [$order, $created] = $this->orders->create($app, $request->headers['idempotency-key'] ?? '',
                    $request->json());
                return Response::json($order, $created ? 201 : 200);
            }
            if (preg_match('~^/v1/orders/([a-f0-9]{32})$~D', $path, $m) && $method === 'GET') {
                if ($request->body !== '' || isset($request->headers['idempotency-key'])) {
                    throw new HttpError(400, 'unexpected_request_data');
                }
                $app = $this->auth->authenticate($request);
                return Response::json($this->orders->forApp($app, $m[1]));
            }
            throw new HttpError(404, 'route_not_found');
        }
        if (preg_match('~^/checkout/([^/]+)/code$~D', $path, $m) && $query === '' && $method === 'GET') {
            $token = $m[1];
            $order = $this->orders->checkoutStatus($token);
            if ($order['status'] === 'paid') {
                return Response::html(View::message('支付已确认', '请返回业务系统查看订单。'));
            }
            if ((int)$order['expires_at'] <= time()) {
                return Response::html(View::message('订单已过期', '请先在业务系统确认订单状态。'));
            }
            $qr = ($this->qrPayment ?? new QrPayment($this->config, $this->db))->read($order['id']);
            if ($qr === null) { throw new HttpError(404, 'payment_code_not_found'); }
            if ($qr['state'] === 'creating') {
                return Response::html(View::message('正在生成支付码', '请稍后刷新此页面。'));
            }
            if ($qr['state'] !== 'ready') {
                return Response::html(View::proxyUnavailable($order['payment_method'],
                    $this->csrf($token, 'checkout-post-v1'), $qr['reason'], '/checkout/' . $token));
            }
            return Response::html(View::qrPayment($order, $qr['qr']));
        }
        if (preg_match('~^/checkout/([^/]+)$~D', $path, $m) && $query === '') {
            $token = $m[1];
            if ($method === 'GET') {
                $order = $this->orders->checkoutOrder($token);
                return Response::html(View::checkout($order, $this->orders->providerConfig($order['id'])->provider['methods'],
                    $this->csrf($token, 'checkout-post-v1')));
            }
            if ($method === 'POST') {
                $form = Form::fromPost($request);
                $this->checkCsrf($token, 'checkout-post-v1', $form);
                if (isset($form['direct']) && $form['direct'] !== '1') {
                    throw new HttpError(400, 'invalid_checkout');
                }
                $direct = isset($form['direct']);
                $order = $this->orders->selectMethod($token, $form['method'] ?? '');
                $providerConfig = $this->orders->providerConfig($order['id']);
                if ($providerConfig->provider['driver'] === 'demo') {
                    return Response::html(View::demo($order, $this->csrf($token, 'demo-confirm-v1'),
                        '/demo/confirm/' . $token));
                }
                $providerForm = (new EpayProvider($providerConfig))->checkout($order, $order['payment_method']);
                if (($providerConfig->provider['page_proxy_enabled'] ?? false) === true && !$direct) {
                    if (($providerConfig->provider['page_proxy_mode'] ?? 'static') === 'api_qr') {
                        ($this->qrPayment ?? new QrPayment($this->config, $this->db))
                            ->prepare($order, $providerForm, $providerConfig->provider['page_proxy_api_url']);
                        return Response::redirect('/checkout/' . $token . '/code');
                    }
                    try {
                        return ($this->pageProxy ?? new PaymentPageProxy())->render($providerForm, $providerConfig->provider);
                    } catch (\RuntimeException|\InvalidArgumentException $e) {
                        $reason = PaymentPageProxy::failureCode($e);
                        error_log('cashier payment page proxy unavailable: reason=' . $reason . ' order=' . $order['id']);
                        return Response::html(View::proxyUnavailable($order['payment_method'],
                            $this->csrf($token, 'checkout-post-v1'), $reason));
                    }
                }
                return Response::html(View::providerForm($providerForm));
            }
            throw new HttpError(405, 'method_not_allowed');
        }
        if ($this->config->provider['driver'] === 'demo' &&
            preg_match('~^/demo/confirm/([^/]+)$~D', $path, $m) && $query === '' && $method === 'POST') {
            $token = $m[1];
            $form = Form::fromPost($request);
            $this->checkCsrf($token, 'demo-confirm-v1', $form);
            $order = $this->orders->checkoutOrder($token);
            if ($order['payment_method'] === null) {
                throw new HttpError(409, 'payment_method_required');
            }
            $this->orders->confirm(['order_id' => $order['id'], 'method' => $order['payment_method'],
                'amount_minor' => (int)$order['amount_minor'], 'provider_trade_no' => 'demo_' . $order['id']]);
            return $this->returnToApp($this->orders->find($order['id']));
        }
        if (in_array($path, ['/pay/epay/notify', '/pay/epay/return'], true) &&
            $this->config->provider['driver'] === 'epay') {
            if ($method === 'GET' && $request->body === '') {
                $fields = Form::parse($query);
            } elseif ($method === 'POST' && $query === '') {
                $fields = Form::fromPost($request);
            } else {
                throw new HttpError(400, 'invalid_provider_request');
            }
            $orderId = $fields['out_trade_no'] ?? '';
            $this->orders->find($orderId);
            $payment = (new EpayProvider($this->orders->providerConfig($orderId)))->verify($fields);
            if ($path === '/pay/epay/notify') {
                if ($payment !== null) {
                    $this->orders->confirm($payment);
                }
                return Response::text('success');
            }
            if ($payment === null) {
                return Response::html(View::message('支付待确认', '请返回业务系统查询订单状态。'));
            }
            $order = $this->orders->find($payment['order_id']);
            if ((int)$order['amount_minor'] !== $payment['amount_minor'] ||
                $order['payment_method'] !== $payment['method']) {
                throw new HttpError(409, 'payment_mismatch');
            }
            // A browser return never changes payment state.
            return $this->returnToApp($order);
        }
        throw new HttpError(404, 'route_not_found');
    }

    public function respond(Request $request): Response
    {
        try {
            return $this->handle($request);
        } catch (HttpError $e) {
            $path = explode('?', $request->target, 2)[0];
            if (in_array($path, ['/mapi.php', '/api.php'], true)) {
                return Response::json(['code' => 0, 'msg' => '请求未通过校验'], $e->status === 404 ? 404 : 200);
            }
            if (str_starts_with($path, '/v1/')) {
                return Response::json(['error' => ['code' => $e->errorCode]], $e->status);
            }
            if ($path === '/pay/epay/notify') {
                return Response::text('fail', $e->status);
            }
            return Response::html(View::message('请求未完成', '请检查订单状态或联系业务方。'), $e->status);
        } catch (\Throwable $e) {
            $path = explode('?', $request->target, 2)[0];
            error_log('cashier internal error: ' . get_class($e));
            if (in_array($path, ['/mapi.php', '/api.php'], true)) {
                return Response::json(['code' => 0, 'msg' => '服务暂不可用'], 500);
            }
            if (str_starts_with($path, '/v1/')) {
                return Response::json(['error' => ['code' => 'internal_error']], 500);
            }
            return $path === '/pay/epay/notify' ? Response::text('fail', 500) :
                Response::html(View::message('暂时无法处理', '请稍后重试。'), 500);
        }
    }
}
