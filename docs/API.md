# 接口协议

所有接口均由业务后端调用。浏览器只获得短时收银页链接，不持有业务签名密钥或上游密钥。

下游业务使用本项目的 HMAC 签名 JSON 协议。网关向易支付上游提交表单时使用上游的商户号、MD5 签名和 `pid`、`type`、`out_trade_no`、`money` 等字段。业务无需持有上游密钥。

## 创建订单

~~~http
POST /v1/orders
Content-Type: application/json
X-App-Id: business_a
X-Key-Id: key1
X-Timestamp: 1760000000
X-Nonce: 32位以上随机十六进制字符串
X-Signature: 64位小写十六进制签名
Idempotency-Key: order-20260001

{"merchant_order_no":"20260001","name":"测试商品","amount_minor":1234,"currency":"CNY"}
~~~

`amount_minor` 使用整数分，1234 表示人民币 12.34 元。当前只支持 CNY，金额范围为 1 至 1,000,000,000 分。业务订单号使用英文字母、数字或 `._:-`，长度 1 至 128。幂等键使用相同字符集，长度 8 至 128。

首次创建返回 HTTP 201。相同业务、幂等键和订单内容再次提交返回 HTTP 200 和原订单。相同幂等键内容不同，或同一业务订单号使用不同幂等键时返回 HTTP 409。重试时必须生成新的随机数和签名。

~~~json
{
  "order_id": "0123456789abcdef0123456789abcdef",
  "merchant_order_no": "20260001",
  "name": "测试商品",
  "amount_minor": 1234,
  "currency": "CNY",
  "status": "pending",
  "checkout_url": "https://cashier.example.com/checkout/...",
  "created_at": 1760000000,
  "expires_at": 1760001800,
  "paid_at": null
}
~~~

`checkout_url` 默认 30 分钟有效。链接包含短时访问凭据，避免写入日志或分享给无关人员。过期后需由业务确认原订单支付状态，再决定是否创建新订单。过期前发起的支付可能稍后到账，网关仍接受匹配的有效上游通知。

## 查询订单

~~~http
GET /v1/orders/{order_id}
~~~

使用同一套签名头，GET 请求体为空，不发送 `Idempotency-Key`。只能查询当前业务的订单。支付完成后 `status` 为 `paid`，`checkout_url` 为 null。接口错误返回 JSON，形如 `{"error":{"code":"order_conflict"}}`。

## 请求签名

按下列顺序以单个换行符 LF 连接，不添加末尾换行。所有字符串使用 UTF-8。

~~~text
v1
HTTP_METHOD
REQUEST_PATH
APP_ID
KEY_ID
UNIX_TIMESTAMP
NONCE
IDEMPOTENCY_KEY
SHA256_HEX_OF_RAW_BODY
~~~

`REQUEST_PATH` 是实际请求路径，例如 `/v1/orders`。API 不接受查询参数。GET 的幂等键为空字符串。请求体摘要使用小写十六进制，空请求体也计算 SHA-256。对完整字符串使用业务密钥原始文本计算 HMAC-SHA256，结果使用小写十六进制。时间戳为 Unix 秒，允许前后 300 秒。随机数每次请求都必须重新生成，网关会拒绝重复随机数。

PHP 调用示例

~~~php
require '/path/to/gateway/src/bootstrap.php';

$body = json_encode([
    'merchant_order_no' => '20260001',
    'name' => '测试商品',
    'amount_minor' => 1234,
    'currency' => 'CNY',
], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

$headers = Cashier\ClientSigner::headers(
    'POST', '/v1/orders', $body, 'business_a', 'key1',
    getenv('CASHIER_APP_SECRET'), 'order-20260001'
);
// 将这些头与 Content-Type: application/json 一同发送，
// HTTP 请求体必须使用上面计算签名时的原始 $body。
~~~

生产环境通过 HTTPS 发送请求。上游密钥与业务密钥应分别保存。轮换业务密钥时，可在配置中同时保留新旧 key ID，业务切换后再移除旧密钥。

## 支付通知

网关向业务配置中固定的 `webhook_url` 发送 JSON POST。通知包含 `X-Gateway-Event-Id`、`X-Gateway-Timestamp` 和 `X-Gateway-Signature`。签名内容为以下四项以 LF 连接，无末尾换行

~~~text
v1
UNIX_TIMESTAMP
EVENT_ID
SHA256_HEX_OF_RAW_BODY
~~~

使用独立的 `webhook_secret` 计算 HMAC-SHA256。重试保持事件 ID 与原始 JSON 不变，重新生成时间戳和签名。业务可使用验证工具

~~~php
$event = Cashier\WebhookVerifier::verify(
    $rawBody, $eventId, $timestamp, $signature, getenv('CASHIER_WEBHOOK_SECRET')
);
// 校验 app_id、业务订单号、金额和币种。
// 在业务数据库事务中按 event_id 去重，再执行幂等的履约逻辑。
// 成功持久化后返回 2xx，失败返回非 2xx。
~~~

通知是至少一次投递。签名验证本身无法替代业务侧持久化去重。收银页的浏览器返回地址仅用于展示或回跳，业务必须通过服务端通知或查询确认支付状态。
