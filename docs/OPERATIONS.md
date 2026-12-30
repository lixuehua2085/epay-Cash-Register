# 部署与验收

## 运行环境

使用 64 位 PHP 8.2 以上，启用 PDO MySQL、cURL、JSON。管理员后台还需要 OpenSSL。推荐 MySQL 或 MariaDB 的 InnoDB 表。SQLite 仅用于本地演示和测试。

Web 根目录必须指向项目的 public/。src/、config/、var/、bin/ 和 database/ 不应由 Web 直接访问。PHP-FPM 与通知工作进程需要读取配置，其他账户不应有读取权限。数据库账户仅授予所需权限，迁移账户可单独配置。

## 配置

1. 将 config/example.json 复制到 Web 根目录之外的安全位置，例如 var/config.json。替换所有 CHANGE_ME 字段，并设置文件权限 0600。不要将真实配置提交到 Git。
2. 设置 public_base_url 为网关真实 HTTPS 域名。它用于生成支付回调和收银链接，不从请求 Host 推断。
3. 填写上游商户号、密钥、submit_url 和可选的 query_url。为每个业务生成独立随机密钥、通知密钥，网关会拒绝重复使用密钥的配置。登记固定 HTTPS 通知地址及可选浏览器返回地址。
4. 配置 MySQL DSN、账号和密码。跨主机数据库连接应由部署环境提供受验证的加密通道，或使用本机 Unix 套接字。
5. 执行迁移并检查结果。

~~~sh
export GATEWAY_CONFIG=/absolute/path/to/private/config.json
php bin/migrate.php
php tests/run.php
~~~

测试命令还需要 PDO SQLite。迁移当前仅创建 v1 所需表，可重复执行。迁移前备份数据库；旧版 trade 表不会被自动迁移。

## Web 服务

配置 PHP-FPM 和 HTTPS。所有动态请求转给 public/index.php，并保留原始 REQUEST_URI。静态文件包括 checkout.css、submit.js、admin.css、admin.js、inter-variable.woff2 和 inter-OFL.txt。拒绝访问其他 PHP 文件和目录索引。

例如 Nginx 的站点内可采用以下路由，PHP-FPM 套接字按实际环境调整。

~~~nginx
root /srv/cashier/public;
index index.php;

location = /index.php {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root/index.php;
    fastcgi_pass unix:/run/php/php-fpm.sock;
}
location ~ \.php$ { return 404; }

location ^~ /checkout/ {
    access_log off;
    try_files $uri /index.php?$query_string;
}
location = /pay/epay/notify {
    access_log off;
    try_files $uri /index.php?$query_string;
}
location = /pay/epay/return {
    access_log off;
    try_files $uri /index.php?$query_string;
}
location / {
    try_files $uri /index.php?$query_string;
}
~~~

在反向代理、PHP-FPM 和应用日志中保护收银链接及上游回调参数。上游查单协议可能要求将密钥放在查询字符串中，需确认上游与代理均不会记录该 URL。关闭或脱敏相关日志。为公开入口配置限流、请求体限制、TLS 和监控。

## 通知工作进程

~~~sh
php bin/worker.php --watch
php bin/outbox-status.php
php bin/requeue.php EVENT_ID
~~~

用 systemd、Supervisor 等进程管理器托管 worker。无 --watch 时仅处理当前最多 100 条到期事件。通知失败会退避重试，最多 12 次，之后进入 dead 状态。检查告警并修复业务端问题后，可手动重投。业务端必须按事件 ID 持久化去重。

通知只访问配置中的固定 HTTPS 地址，禁止重定向，校验 DNS 解析结果并固定连接 IP。默认禁止私网地址。如确需内部通知，可在 webhook_allowed_private_ips 中逐个登记可信 RFC1918 IPv4 地址。当前通知连接仅支持 IPv4，禁止回环、链路本地和保留地址。发送不经过环境变量中的 HTTP 代理。

## 上游查单

~~~sh
php bin/reconcile.php --order=0123456789abcdef0123456789abcdef
php bin/reconcile.php
php bin/reconcile.php --after=0123456789abcdef0123456789abcdef
~~~

批量查单每次最多 100 条已选择支付方式、创建超过两分钟的待支付订单。输出 next_cursor 时继续传给 --after，直至为空。需要定时自动查单时，使用 [自动查单任务](AUTO-RECONCILIATION.md)，并监控任务错误。手动命令仍可用于历史订单。

当前适配器假定 query_url 接受 GET 参数 act=order、pid、key、out_trade_no，且成功响应包含 code=1、pid、out_trade_no、status、trade_no、type、money。status=1 表示成功，status=0 表示未支付。各易支付实现可能不同，上线前必须与上游文档和测试环境核对；如有差异，请修改 EpayProvider::query。未配置 query_url 时查单命令不可用。为避免签名字段分隔符歧义，适配器拒绝包含 & 的上游回调字段，发给上游的商品名会将 & 替换为全角 ＆。请在联调时检查上游是否符合此约束。

## 上线前验收

- 确认上游协议允许相关业务共用该商户，明确收款主体和结算归属。
- 在上游测试环境验证请求签名、异步通知方式、字段、金额格式、商户号、重复通知和查单响应。确认上游对同一 out_trade_no 的幂等行为。
- 测试真实 HTTPS 回调与证书链、业务通知验签和去重、超时后重试、故障恢复及数据库备份恢复。
- 验证支付成功但浏览器关闭时仍能确认订单，支付金额不符时不会履约。
- 监控待确认订单、通知积压和 dead 事件，并定期与上游账单核对。
- 首先接入一个业务和少量订单。退款、分账和复杂支付尝试需要后续设计。管理员后台的启用方式见[管理员使用与部署](ADMIN.md)。

网关以服务端已验证的上游通知或查单结果确认支付。浏览器返回不会更新支付状态。收银链接过期后，已发起的支付仍可能成功，网关会接受匹配的晚到通知。业务方在创建替代订单前应先查明原订单状态。
