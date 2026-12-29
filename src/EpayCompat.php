<?php
declare(strict_types=1);
namespace Cashier;

// Downstream EPay V1 compatibility. Merchant credentials are independent of upstream credentials.
final class EpayCompat
{
    private const RESERVED = ['pid', 'trade_no', 'out_trade_no', 'type', 'name', 'money', 'trade_status',
        'param', 'sign', 'sign_type', 'notify_url', 'return_url', 'sitename', 'clientip', 'device', 'act', 'key'];
    private Orders $orders;

    public function __construct(private Config $config, private Database $db)
    {
        $this->orders = new Orders($config, $db);
    }

    // Fixed callback query parameters are included in the notification signature.
    public static function callbackParameters(string $url): array
    {
        $parts = Url::parts($url);
        if (!isset($parts['query'])) { return []; }
        try {
            $params = Form::parse($parts['query']);
        } catch (HttpError $e) {
            throw new \InvalidArgumentException('Invalid EPay callback query');
        }
        if (array_intersect(array_keys($params), self::RESERVED)) {
            throw new \InvalidArgumentException('Reserved EPay callback query field');
        }
        foreach ($params as $value) {
            if (!preg_match('//u', $value) || preg_match('/[\x00-\x1f\x7f]/', $value) || str_contains($value, '&')) {
                throw new \InvalidArgumentException('Invalid EPay callback query value');
            }
        }
        return $params;
    }

    public static function sign(array $fields, string $key): string
    {
        unset($fields['sign'], $fields['sign_type']);
        ksort($fields, SORT_STRING);
        $pairs = [];
        foreach ($fields as $name => $value) {
            if (!is_string($name) || !is_string($value) ||
                (str_contains($value, '&') && !in_array($name, ['notify_url', 'return_url'], true))) {
                throw new HttpError(400, 'invalid_fields');
            }
            if ($value !== '') { $pairs[] = $name . '=' . $value; }
        }
        return md5(implode('&', $pairs) . $key);
    }

    private function merchant(string $pid): array
    {
        if (!preg_match('/^[1-9][0-9]{0,15}$/D', $pid)) {
            throw new HttpError(401, 'invalid_credentials');
        }
        foreach ($this->config->apps as $id => $app) {
            if (($app['enabled'] ?? true) === true && isset($app['epay']) &&
                hash_equals($app['epay']['pid'], $pid)) {
                return [$id, $app['epay']];
            }
        }
        throw new HttpError(401, 'invalid_credentials');
    }

    private function signedMerchant(array $fields): array
    {
        [$id, $merchant] = $this->merchant($fields['pid'] ?? '');
        $sign = $fields['sign'] ?? '';
        if (($fields['sign_type'] ?? '') !== 'MD5' || !preg_match('/^[a-f0-9]{32}$/D', $sign) ||
            !hash_equals(self::sign($fields, $merchant['key']), $sign)) {
            throw new HttpError(401, 'invalid_credentials');
        }
        return [$id, $merchant];
    }

    private static function fields(Request $request, bool $allowGet): array
    {
        $hasQuery = str_contains($request->target, '?');
        if ($allowGet && $request->method === 'GET' && $request->body === '') {
            return Form::parse(explode('?', $request->target, 2)[1] ?? '');
        }
        if ($request->method === 'POST' && !$hasQuery) {
            return Form::fromPost($request);
        }
        throw new HttpError(405, 'method_not_allowed');
    }

    public function handle(Request $request, string $path): Response
    {
        if (!$this->config->epayCompatEnabled) {
            throw new HttpError(404, 'route_not_found');
        }
        if ($path === '/api.php') {
            return $this->query(self::fields($request, false));
        }
        $fields = self::fields($request, $path === '/submit.php');
        $allowed = ['pid', 'type', 'out_trade_no', 'notify_url', 'return_url', 'name', 'money',
            'sitename', 'param', 'clientip', 'device', 'sign', 'sign_type'];
        if (array_diff(array_keys($fields), $allowed)) {
            throw new HttpError(400, 'unknown_field');
        }
        foreach ($fields as $name => $value) {
            if (!preg_match('//u', $value) || preg_match('/[\x00-\x1f\x7f]/', $value) ||
                (str_contains($value, '&') && !in_array($name, ['notify_url', 'return_url'], true))) {
                throw new HttpError(400, 'invalid_fields');
            }
        }
        [$appId, $merchant] = $this->signedMerchant($fields);
        $type = $fields['type'] ?? '';
        $notify = $fields['notify_url'] ?? '';
        $return = $fields['return_url'] ?? '';
        $param = $fields['param'] ?? '';
        if ($notify !== $merchant['notify_url'] || ($return !== '' && $return !== $merchant['return_url']) ||
            strlen($param) > 256 || strlen($fields['sitename'] ?? '') > 128 ||
            (($fields['clientip'] ?? '') !== '' && filter_var($fields['clientip'], FILTER_VALIDATE_IP) === false) ||
            (($fields['device'] ?? '') !== '' && !preg_match('/^[a-z0-9_-]{1,32}$/D', $fields['device'])) ||
            ($type !== '' && !in_array($type, $this->config->provider['methods'], true)) ||
            ($path === '/mapi.php' && $type === '')) {
            throw new HttpError(400, 'invalid_fields');
        }
        $no = $fields['out_trade_no'] ?? '';
        $metadata = ['pid' => $merchant['pid'], 'type' => $type, 'notify_url' => $notify,
            'return_url' => $return, 'param' => $param];
        [$order, $created] = $this->orders->create($appId, 'epay:' . hash('sha256', $no), [
            'merchant_order_no' => $no, 'name' => $fields['name'] ?? '',
            'amount_minor' => Money::parse($fields['money'] ?? ''), 'currency' => 'CNY',
        ], null, $metadata);
        if ($order['status'] !== 'pending') {
            if ($path === '/mapi.php') { return Response::json(['code' => 0, 'msg' => '订单已支付']); }
            return Response::html(View::message('订单已支付', '请以业务系统的订单状态为准。'));
        }
        if ($path === '/mapi.php') {
            return Response::json(['code' => 1, 'msg' => 'OK', 'trade_no' => $order['order_id'],
                'out_trade_no' => $order['merchant_order_no'], 'payurl' => $order['checkout_url']]);
        }
        return Response::redirect($order['checkout_url']);
    }

    private function query(array $fields): Response
    {
        if (array_diff(array_keys($fields), ['act', 'pid', 'key', 'sign', 'sign_type', 'out_trade_no', 'trade_no']) ||
            ($fields['act'] ?? '') !== 'order') {
            throw new HttpError(400, 'invalid_fields');
        }
        if (isset($fields['key'])) {
            if (isset($fields['sign']) || isset($fields['sign_type'])) { throw new HttpError(400, 'invalid_fields'); }
            [$appId, $merchant] = $this->merchant($fields['pid'] ?? '');
            if (!hash_equals($merchant['key'], $fields['key'])) { throw new HttpError(401, 'invalid_credentials'); }
        } else {
            [$appId, $merchant] = $this->signedMerchant($fields);
        }
        $no = $fields['out_trade_no'] ?? '';
        $id = $fields['trade_no'] ?? '';
        if (($no === '' && $id === '') ||
            ($no !== '' && !preg_match('/^[A-Za-z0-9._:-]{1,128}$/D', $no)) ||
            ($id !== '' && !preg_match('/^[a-f0-9]{32}$/D', $id))) {
            throw new HttpError(400, 'invalid_fields');
        }
        $sql = 'SELECT o.* FROM orders o JOIN epay_orders e ON e.order_id = o.id WHERE o.app_id = ? AND ';
        $args = [$appId];
        if ($no !== '') { $sql .= 'o.merchant_order_no = ?'; $args[] = $no; }
        else { $sql .= 'o.id = ?'; $args[] = $id; }
        $stmt = $this->db->pdo->prepare($sql);
        $stmt->execute($args);
        $order = $stmt->fetch();
        if (!$order || ($id !== '' && $id !== $order['id'])) { throw new HttpError(404, 'order_not_found'); }
        $zone = new \DateTimeZone('Asia/Shanghai');
        $time = static fn(int $t): string => (new \DateTimeImmutable('@' . $t))->setTimezone($zone)->format('Y-m-d H:i:s');
        return Response::json(['code' => 1, 'trade_no' => $order['id'], 'out_trade_no' => $order['merchant_order_no'],
            'pid' => $merchant['pid'], 'type' => $order['payment_method'] ?? '', 'name' => $order['name'],
            'money' => Money::decimal((int)$order['amount_minor']), 'status' => $order['status'] === 'paid' ? 1 : 0,
            'add_time' => $time((int)$order['created_at']),
            'end_time' => $order['paid_at'] === null ? '' : $time((int)$order['paid_at'])]);
    }

    public function record(string $orderId): ?array
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM epay_orders WHERE order_id = ?');
        $stmt->execute([$orderId]);
        return $stmt->fetch() ?: null;
    }

    private function callbackFields(array $order, array $record, string $url): array
    {
        $app = $this->config->appAtRevision($order['app_id'], $this->orders->settingsRevision($order['id']), $this->db);
        $key = $app['epay']['key'] ?? null;
        if (!is_string($key) || ($app['epay']['pid'] ?? '') !== $record['pid']) {
            throw new \RuntimeException('Historical EPay credentials are unavailable');
        }
        $fields = ['pid' => $record['pid'], 'trade_no' => $order['id'], 'out_trade_no' => $order['merchant_order_no'],
            'type' => $order['payment_method'], 'name' => $order['name'],
            'money' => Money::decimal((int)$order['amount_minor']), 'trade_status' => 'TRADE_SUCCESS'];
        if ($record['param'] !== '') { $fields['param'] = $record['param']; }
        $fields['sign'] = self::sign(array_merge(self::callbackParameters($url), $fields), $key);
        $fields['sign_type'] = 'MD5';
        return $fields;
    }

    public function browserReturn(array $order): ?Response
    {
        $record = $this->record($order['id']);
        if ($record === null) { return null; }
        if ($order['status'] !== 'paid') {
            return Response::html(View::message('正在确认支付', '请等待业务系统收到支付通知。'));
        }
        if ($record['return_url'] === '') {
            return Response::html(View::message('支付已确认', '请返回业务系统查看订单。'));
        }
        return Response::redirect(Url::addQuery($record['return_url'],
            $this->callbackFields($order, $record, $record['return_url'])));
    }

    public function notificationUrl(string $orderId): ?string
    {
        $record = $this->record($orderId);
        if ($record === null) { return null; }
        $order = $this->orders->find($orderId);
        if ($order['status'] !== 'paid') { return null; }
        return Url::addQuery($record['notify_url'], $this->callbackFields($order, $record, $record['notify_url']));
    }

    public function notify(string $orderId): bool
    {
        $url = $this->notificationUrl($orderId);
        if ($url === null || !extension_loaded('curl')) { return false; }
        $record = $this->record($orderId);
        $parts = Url::parts($record['notify_url']);
        $ip = NetworkPolicy::resolve($parts['host'], $this->config->privateWebhookIps);
        $ch = curl_init($url);
        $body = '';
        $options = [
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 10, CURLOPT_PROXY => '',
            CURLOPT_USERAGENT => 'PayGateway/1.0',
            CURLOPT_RESOLVE => [$parts['host'] . ':' . ($parts['port'] ?? 443) . ':' . $ip],
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 4096) { return 0; }
                $body .= $chunk;
                return strlen($chunk);
            },
        ];
        if (defined('CURLOPT_PROTOCOLS_STR')) { $options[CURLOPT_PROTOCOLS_STR] = 'https'; }
        else { $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS; }
        curl_setopt_array($ch, $options);
        $ok = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return $ok !== false && $status >= 200 && $status < 300 && trim($body) === 'success';
    }
}
