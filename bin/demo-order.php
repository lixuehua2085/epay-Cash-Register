<?php
declare(strict_types=1);
use Cashier\ClientSigner;
use Cashier\Url;
require dirname(__DIR__) . '/src/bootstrap.php';
try {
    if (!extension_loaded('curl')) {
        throw new RuntimeException('cURL required');
    }
    $client = json_decode(file_get_contents(dirname(__DIR__) . '/var/demo-client.json'), true, 16, JSON_THROW_ON_ERROR);
    $parts = Url::parts($client['base_url'], true);
    if (!in_array($parts['host'], ['127.0.0.1', 'localhost'], true)) {
        throw new RuntimeException('Demo requires loopback');
    }
    $no = $argv[1] ?? ('demo-' . bin2hex(random_bytes(6)));
    $amount = isset($argv[2]) ? filter_var($argv[2], FILTER_VALIDATE_INT) : 1234;
    if ($amount === false) {
        throw new InvalidArgumentException('Invalid amount');
    }
    $body = json_encode(['merchant_order_no' => $no, 'name' => '演示商品',
        'amount_minor' => $amount, 'currency' => 'CNY'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $headers = ClientSigner::headers('POST', '/v1/orders', $body, $client['app_id'],
        $client['key_id'], $client['secret'], 'order-' . $no);
    $lines = ['Content-Type: application/json'];
    foreach ($headers as $name => $value) {
        $lines[] = $name . ': ' . $value;
    }
    $ch = curl_init($client['base_url'] . '/v1/orders');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => $lines, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 5, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '']);
    $result = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if (!is_string($result) || $status < 200 || $status >= 300) {
        throw new RuntimeException('Request failed with HTTP ' . $status);
    }
    $order = json_decode($result, true, 16, JSON_THROW_ON_ERROR);
    echo json_encode($order, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Demo order failed (" . get_class($e) . "). Is the local server running?\n");
    exit(1);
}
