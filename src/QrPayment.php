<?php
declare(strict_types=1);
namespace Cashier;

// Generate a payment code through the configured provider API, once per gateway order.
final class QrPayment
{
    private ?\Closure $transport;
    private SecretBox $box;

    public function __construct(private Config $config, private Database $db, ?callable $transport = null)
    {
        $this->transport = $transport === null ? null : \Closure::fromCallable($transport);
        $this->box = SecretBox::forPaymentQr($config->checkoutSecret);
    }

    public static function validateSettings(array $provider): void
    {
        $mode = $provider['page_proxy_mode'] ?? 'static';
        $url = $provider['page_proxy_api_url'] ?? '';
        if (!in_array($mode, ['static', 'api_qr'], true) || !is_string($url) ||
            ($mode === 'api_qr' && $url === '')) {
            throw new \InvalidArgumentException('Invalid payment proxy mode');
        }
        if ($url !== '' && isset(Url::parts($url)['query'])) {
            throw new \InvalidArgumentException('Invalid payment API URL');
        }
    }

    public static function suggestUrl(string $submitUrl): string
    {
        return preg_match('~/submit\.php$~D', $submitUrl) ? substr($submitUrl, 0, -11) . '/mapi.php' : '';
    }

    public function prepare(array $order, array $form, string $apiUrl): void
    {
        $now = time();
        try {
            $stmt = $this->db->pdo->prepare(
                "INSERT INTO payment_qr (order_id, state, reason, payload, created_at, expires_at)
                 VALUES (?, 'creating', '', NULL, ?, ?)"
            );
            $stmt->execute([$order['id'], $now, $order['expires_at']]);
        } catch (\PDOException $e) {
            if (Database::uniqueViolation($e)) { return; }
            throw $e;
        }
        try {
            $response = $this->request($apiUrl, $form['fields']);
            $status = (int)($response['status'] ?? 0);
            if ($status !== 200) {
                throw new \RuntimeException($status >= 100 && $status <= 599 ? 'api_http_' . $status : 'api_network');
            }
            $data = json_decode($response['body'] ?? '', true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($data) || !in_array($data['code'] ?? null, [1, 200, '1', '200'], true) ||
                ($data['out_trade_no'] ?? null) !== $order['id'] ||
                (isset($data['type']) && $data['type'] !== $order['payment_method']) ||
                (isset($data['money']) && (!is_scalar($data['money']) ||
                    !$this->amountMatches((string)$data['money'], (int)$order['amount_minor'])))) {
                throw new \RuntimeException('api_response');
            }
            $qr = $data['qrcode'] ?? '';
            if (!is_string($qr) || !preg_match('~^(https|weixin|wxp|alipay|alipays|alipayqr)://[\\x21-\\x7e]{1,1000}$~iD', $qr)) {
                throw new \RuntimeException('api_no_qr');
            }
            if (str_starts_with(strtolower($qr), 'https://')) { Url::parts($qr); }
            $payload = $this->box->seal($qr, 'cashier-payment-qr-v1:' . $order['id']);
            $stmt = $this->db->pdo->prepare(
                "UPDATE payment_qr SET state = 'ready', payload = ?, reason = '' WHERE order_id = ? AND state = 'creating'"
            );
            $stmt->execute([$payload, $order['id']]);
        } catch (\Throwable $e) {
            $message = $e->getMessage();
            $reason = preg_match('/^api_(response|no_qr|network|http_[1-5][0-9]{2}|curl_[0-9]{1,3})$/D', $message)
                ? $message : ($e instanceof \JsonException ? 'api_response' : 'api_network');
            $stmt = $this->db->pdo->prepare(
                "UPDATE payment_qr SET state = 'failed', reason = ?, payload = NULL WHERE order_id = ? AND state = 'creating'"
            );
            $stmt->execute([$reason, $order['id']]);
            error_log('cashier payment QR unavailable: reason=' . $reason . ' order=' . $order['id']);
        }
    }

    private function amountMatches(string $money, int $expected): bool
    {
        try { return Money::parse($money) === $expected; }
        catch (\Throwable $e) { return false; }
    }

    private function request(string $url, array $fields): array
    {
        $parts = Url::parts($url);
        if (isset($parts['query'])) { throw new \RuntimeException('api_network'); }
        if ($this->transport !== null) { return ($this->transport)($url, $fields); }
        if (!extension_loaded('curl')) { throw new \RuntimeException('api_network'); }
        $ip = NetworkPolicy::resolve($parts['host'], []);
        $ch = curl_init($url);
        $body = '';
        $options = [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($fields, '', '&', PHP_QUERY_RFC3986),
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 8, CURLOPT_PROXY => '',
            CURLOPT_USERAGENT => 'PayGateway/1.0',
            CURLOPT_RESOLVE => [$parts['host'] . ':' . ($parts['port'] ?? 443) . ':' . $ip],
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 65536) { return 0; }
                $body .= $chunk;
                return strlen($chunk);
            },
        ];
        if (defined('CURLOPT_PROTOCOLS_STR')) { $options[CURLOPT_PROTOCOLS_STR] = 'https'; }
        else { $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS; }
        curl_setopt_array($ch, $options);
        $ok = curl_exec($ch);
        $errno = curl_errno($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($ok === false) { throw new \RuntimeException('api_curl_' . $errno); }
        return compact('status', 'body');
    }

    public function read(string $orderId): ?array
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM payment_qr WHERE order_id = ?');
        $stmt->execute([$orderId]);
        $row = $stmt->fetch();
        if (!$row) { return null; }
        if ($row['state'] === 'creating' && (int)$row['created_at'] < time() - 30) {
            $stmt = $this->db->pdo->prepare(
                "UPDATE payment_qr SET state = 'failed', reason = 'api_interrupted'
                 WHERE order_id = ? AND state = 'creating'"
            );
            $stmt->execute([$orderId]);
            return $this->read($orderId);
        }
        if ($row['state'] === 'ready') {
            $row['qr'] = $this->box->open($row['payload'], 'cashier-payment-qr-v1:' . $orderId);
        }
        unset($row['payload']);
        return $row;
    }
}
