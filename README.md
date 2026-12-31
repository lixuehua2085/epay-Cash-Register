# 易收银台 · 内部支付网关

面向多个自有业务的支付接入网关。业务使用各自的服务端密钥建单、查单和接收通知，上游商户密钥只由网关保存。

后续功能按独立版本逐项交付，进度与范围见 [迭代路线图](docs/ROADMAP.md)。

当前版本为 v0.2.0，提供管理员后台、下游易支付兼容和可选的支付页面代理。已提供本地模拟上游和独立测试业务。易支付实现各异，上游签名、回调、查单、实际扣款及结算仍须在目标环境逐项验收。接入生产业务前请阅读[部署与验收](docs/OPERATIONS.md)。

## 工作流程

```mermaid
flowchart LR
  B[业务后端] -->|独立密钥签名| G[支付网关]
  G -->|短时收银链接| B
  U[付款用户] -->|打开收银台| G
  G -->|签名支付请求| P[易支付上游]
  P -->|异步通知| G
  G -->|验签、核对金额、记录订单| D[(MySQL)]
  G -->|签名通知与重试| B
```

网关通过已验证的上游通知或主动查单确认支付。浏览器跳转仅用于展示结果。业务收到通知后应核对订单和金额，并在事务中按事件 ID 去重。

## 功能

- 各业务独立 HMAC-SHA256 密钥、密钥编号、时间窗口与随机数防重放
- 业务隔离、幂等建单、整数分金额、订单查询
- 托管收银页、短时签名链接和支付方式选择
- 易支付兼容请求签名、上游回调验签与金额核对
- 事务内通知队列、失败重试、死信重投和审计记录
- 主动查单、MySQL 建表脚本及 SQLite 本地测试
- 定时查单补单，支持按订单退避和记录自动确认操作，调度说明见 [自动查单](docs/AUTO-RECONCILIATION.md)
- 异常告警后台、定时扫描及可选签名 Webhook 通知，见 [告警说明](docs/ALERTS.md)
- 每日账单导入、差异核查和按业务统计，见 [每日对账与统计](docs/DAILY-STATEMENTS.md)
- 独立 Python 测试业务，演示服务端建单、查单与通知去重
- 可选管理员后台，支持订单查询、上游查单补单、通知重投、业务密钥轮换与上游设置
- 实验性支付页面代理，支持静态页面字面替换和上游 API 二维码展示
- 可选下游易支付 V1 页面下单、API 下单、查单及签名通知，业务使用独立 PID 和密钥

## 本地体验

需要 64 位 PHP 8.2 及以上版本，启用 PDO SQLite 和 cURL。初始化会在 `var/` 生成本地随机密钥和 SQLite 数据库。

```sh
php bin/demo.php
php -S 127.0.0.1:8080 -t public public/router.php
```

在另一个终端创建订单。

```sh
php bin/demo-order.php
```

打开输出中的 `checkout_url`，选择支付方式并点击「模拟支付成功」。此流程仅在本机模拟，不会扣款。初始化脚本不会覆盖已有演示文件。使用其他端口时，在首次初始化运行 `php bin/demo.php 8081`，并同步修改服务端口。

## 部署网关

生产部署需要 PHP 8.2 及以上版本、PDO MySQL、cURL、MySQL 或 MariaDB，以及 HTTPS。启用管理员后台或 API 二维码模式还需要 PHP OpenSSL 扩展。静态页面代理需要 PHP DOM 扩展。Web 根目录指向 `public/`，私有配置、源码和命令目录不得直接对外提供。

1. 将 `config/example.json` 复制到 `var/config.json`，填写上游信息、数据库和各业务配置。每个业务的 API 密钥与通知密钥均应独立随机生成。
2. 将配置文件权限限制为运行账户可读。使用独立配置路径时可设置 `GATEWAY_CONFIG`。
3. 执行数据库迁移并配置 Web 服务。

```sh
php bin/migrate.php
php bin/worker.php --watch
```

通知进程应由 systemd 或其他进程管理器托管。定期执行查单并监控通知积压，具体步骤见[部署与验收](docs/OPERATIONS.md)。

本项目的线上部署与回退流程见[部署流程](docs/DEPLOYMENT.md)。

## 管理员后台

后台默认关闭。完成数据库迁移、创建管理员和独立加密主密钥后，可在私有配置中启用，入口为 `/admin/`。初始化、权限、密钥备份与补单规则见[管理员使用与部署](docs/ADMIN.md)。

在“业务与密钥”中可开启下游易支付 V1 兼容，为各业务配置独立 PID、密钥和回调地址。协议范围见[下游易支付兼容](docs/ADMIN.md#下游易支付兼容)。

## 实验性支付页面代理

在后台“上游设置”启用代理后，可选择以下展示方式。

- **静态页面代理**支持字面替换静态内容。脚本、表单和跨域资源不会被代理，遇到交互页面时会提示使用上游原支付页。
- **上游 API 二维码**通过 HTTPS 支付 API 获取 `qrcode`，在本站展示二维码。通常可填写 `mapi.php` 地址。上游仅返回 `payurl` 或 `code_url` 时暂不支持此模式。

配置只影响保存后创建的新订单。API 请求结果不明时网关不会自动重复下单，请先确认原订单状态。上线前使用测试订单验证扫码、到账通知和回跳。详细说明见[实验性支付页面代理](docs/ADMIN.md#实验性支付页面代理)。

## 接入业务

业务后端对 `POST /v1/orders` 和 `GET /v1/orders/{order_id}` 签名调用。创建订单传入业务订单号、商品名、以分为单位的金额和 `CNY`，并提供幂等键。网关返回短时 `checkout_url`，可交给浏览器打开。

启用兼容后，已有易支付业务也可调用 `/submit.php`、`/mapi.php` 和 `/api.php`。页面下单、API 下单及查单的字段与签名示例见协议文档。

签名规则、请求示例、通知格式及 PHP 辅助类见 [API 协议](docs/API.md)。业务端可使用 `ClientSigner` 和 `WebhookVerifier`，密钥应保存在服务端。

## 独立测试业务

[`examples/test-merchant/`](examples/test-merchant/README.md) 提供无第三方依赖的 Python 测试商户，包含登录、建单、查单、通知验签与持久化去重。它只需要业务自己的密钥。部署到真实上游时，页面发起的付款可能产生真实扣款。

## 测试

```sh
php tests/run.php
python3 -m unittest discover -s examples/test-merchant -p 'test_*.py'
```

PHP 测试需要 PDO SQLite、cURL 和 DOM 扩展，使用模拟签名与页面响应。Python 测试使用临时数据库及模拟网关。测试不会访问真实支付上游。

## 项目结构

```text
public/                     Web 入口和静态资源
src/                        鉴权、订单、上游适配与通知
bin/                        迁移、演示、通知和查单命令
database/                   MySQL 与 SQLite 建表脚本
config/                     无真实密钥的配置示例
examples/test-merchant/     独立测试业务和部署单元示例
tests/                      PHP 自动化测试
docs/                       API 与部署文档
```

## 从旧版迁移

新版本重新设计了接口和数据库，已移除旧版 `Cash_Register.php`、`pay.php` 及旧签名方式。旧代码保留在 Git 历史中。已有订单须单独核对和迁移，本版本不会自动修改旧数据库。

订单首次选择支付方式后会锁定该方式。上游需要保证商户订单号幂等。退款、分账、结算和多上游路由尚未实现。

## 许可证

[Apache License 2.0](LICENSE)

自托管的 [Inter 字体](https://github.com/rsms/inter) 使用 [SIL Open Font License](public/inter-OFL.txt)。
二维码生成组件 [qrcode-generator](https://github.com/kazuhikoarase/qrcode-generator) 使用 [MIT 许可证](public/qrcode-LICENSE.txt)。
