# 独立支付测试业务

此示例通过网关的服务端签名接口创建和查询订单，验证支付通知，并在 SQLite 事务中记录通知。业务进程只需要自己的 API 密钥和通知密钥，无需上游商户密钥。

页面需要访问口令。创建订单的固定金额为 0.01 元，创建本身不会扣款。用户主动进入上游付款后仍可能产生真实扣款，具体取决于上游商户的配置。测试时应先确认上游确实允许该金额及测试交易。

## 运行

需要 Python 3.10 及以上版本，无第三方依赖。应用仅监听 `127.0.0.1:18741`。通过 HTTPS 反向代理转发 `/demo/`，保留原路径，并覆盖 `X-Real-IP`。网关中的业务通知地址设为 `https://cashier.example.com/demo/notify`，返回地址设为 `https://cashier.example.com/demo/return`。请将示例域名替换为实际域名。

在 `/etc/pay-gateway-demo/config.json` 保存独立配置，限制为运行账户可读。字段包括 `gateway_origin`、`app_id`、`key_id`、`api_secret`、`webhook_secret`、`login_token`。密钥应由安全随机数生成，业务密钥与网关对应业务的配置一致，访问口令单独生成。不要将配置提交到 Git。

运行时默认在 `/var/lib/pay-gateway-demo/demo.sqlite3` 保存数据。可用 `PAY_DEMO_CONFIG` 和 `PAY_DEMO_DB` 指定测试路径。`deploy/` 提供本机部署用的 systemd 单元示例，需按实际路径调整。网关通知进程需要能够通过 HTTPS 访问业务通知地址。

## 测试

~~~sh
python3 -m unittest discover -s examples/test-merchant -p 'test_*.py'
~~~

测试使用临时数据库和模拟网关，不会访问支付上游。业务只在验签、核对订单与金额并持久化通知后返回成功。重复通知按事件 ID 去重，浏览器返回页面不确认付款。
