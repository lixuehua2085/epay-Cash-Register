<?php
declare(strict_types=1);
namespace Cashier;

final class EpayProvider
{
    public function __construct(private Config $config) {}

    public static function sign(array $fields, string $key): string
    {
        unset($fields['sign'], $fields['sign_type']);
        ksort($fields, SORT_STRING);
        $pairs = [];
        foreach ($fields as $k => $v) {
            if (!is_string($k) || !is_string($v) || str_contains($v, '&')) {
                throw new HttpError(400, 'invalid_provider_fields');
            }
            if ($v !== '') {
                $pairs[] = $k . '=' . $v;
            }
        }
        return md5(implode('&', $pairs) . $key);
    }

    public function checkout(array $order, string $method): array
    {
        $p = $this->config->provider;
        $fields = [
            'pid' => (string)$p['pid'],
            'type' => $method,
            'notify_url' => $this->config->baseUrl . '/pay/epay/notify',
            'return_url' => $this->config->baseUrl . '/pay/epay/return',
            'out_trade_no' => $order['id'],
            'name' => str_replace('&', '＆', $order['name']),
            'money' => Money::decimal((int)$order['amount_minor']),
        ];
        $fields['sign'] = self::sign($fields, $p['key']);
        $fields['sign_type'] = 'MD5';
        return ['action' => $p['submit_url'], 'fields' => $fields];
    }

    public function verify(array $fields): ?array
    {
        $p = $this->config->provider;
        if (count($fields) > 32) {
            throw new HttpError(400, 'invalid_provider_fields');
        }
        foreach ($fields as $k => $v) {
            if (!is_string($k) || !preg_match('/^[A-Za-z0-9_]{1,64}$/D', $k) ||
                !is_string($v) || strlen($v) > 2048) {
                throw new HttpError(400, 'invalid_provider_fields');
            }
        }
        $signature = $fields['sign'] ?? '';
        if (($fields['sign_type'] ?? '') !== 'MD5' ||
            !preg_match('/^[a-f0-9]{32}$/D', $signature) ||
            !hash_equals(self::sign($fields, $p['key']), $signature) ||
            !hash_equals((string)$p['pid'], $fields['pid'] ?? '')) {
            throw new HttpError(400, 'invalid_provider_signature');
        }
        if (($fields['trade_status'] ?? '') !== 'TRADE_SUCCESS') {
            return null;
        }
        return $this->payment($fields);
    }

    private function payment(array $fields): array
    {
        $id = $fields['out_trade_no'] ?? '';
        $trade = $fields['trade_no'] ?? '';
        $method = $fields['type'] ?? '';
        if (!preg_match('/^[a-f0-9]{32}$/D', $id) ||
            !preg_match('/^[A-Za-z0-9._:-]{1,128}$/D', $trade) ||
            !in_array($method, $this->config->provider['methods'], true)) {
            throw new HttpError(400, 'invalid_provider_fields');
        }
        return ['order_id' => $id, 'provider_trade_no' => $trade, 'method' => $method,
            'amount_minor' => Money::parse($fields['money'] ?? '')];
    }

    // This legacy API contract must be checked against the actual provider.
    public function query(string $orderId): ?array
    {
        $p = $this->config->provider;
        if (empty($p['query_url']) || !preg_match('/^[a-f0-9]{32}$/D', $orderId)) {
            throw new \RuntimeException('Provider query is not configured');
        }
        if (!extension_loaded('curl')) {
            throw new \RuntimeException('cURL is required');
        }
        $url = Url::addQuery($p['query_url'], [
            'act' => 'order', 'pid' => (string)$p['pid'], 'key' => $p['key'], 'out_trade_no' => $orderId,
        ]);
        $parts = Url::parts($p['query_url']);
        $ip = NetworkPolicy::resolve($parts['host'], []);
        $port = $parts['port'] ?? 443;
        $ch = curl_init($url);
        $body = '';
        $options = [CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 10,
            CURLOPT_PROXY => '', CURLOPT_USERAGENT => 'PayGateway/1.0',
            CURLOPT_RESOLVE => [$parts['host'] . ':' . $port . ':' . $ip],
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 65536) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            }];
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $options[CURLOPT_PROTOCOLS_STR] = 'https';
        } else {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
        }
        curl_setopt_array($ch, $options);
        $ok = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($ok === false || $code !== 200) {
            throw new \RuntimeException('Provider query failed');
        }
        $data = json_decode($body, true);
        if (!is_array($data) || (string)($data['code'] ?? '') !== '1' ||
            (string)($data['pid'] ?? '') !== (string)$p['pid'] ||
            (string)($data['out_trade_no'] ?? '') !== $orderId) {
            throw new \RuntimeException('Unexpected provider query response');
        }
        $status = (string)($data['status'] ?? '');
        if ($status === '0') {
            return null;
        }
        if ($status !== '1') {
            throw new \RuntimeException('Unexpected provider order status');
        }
        foreach (['out_trade_no', 'trade_no', 'type', 'money'] as $field) {
            if (!isset($data[$field]) || !is_string($data[$field])) {
                throw new \RuntimeException('Unexpected provider query response');
            }
        }
        return $this->payment($data);
    }
}
