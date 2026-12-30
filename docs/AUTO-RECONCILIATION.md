# 自动查单补单

自动任务查询已选择支付方式、创建满两分钟且处于最近 30 天内的待支付订单。每笔订单使用创建时的上游配置。上游返回已支付后，网关复用现有订单确认流程，核对金额、支付方式和上游单号，并在事务中写入业务通知。重复确认不会重复产生通知。

上游查单需要配置查单地址，并符合 [运维文档](OPERATIONS.md#上游查单)中的响应格式。缺少配置的订单会记录为未配置。请求或确认失败会逐步延迟重试。未支付订单按订单年龄间隔约 5 分钟至 6 小时重新查询。超过 30 天的订单可用手动查单命令处理。

每次任务默认最多处理 20 条，处理预算为 40 秒。记录保存在 `payment_reconcile`，任务使用订单锁和租约避免并发领取。任务退出后租约会过期，后续调度可以继续处理。自动确认会在订单记录中显示“自动查单补单”。任务输出本次计数，出现错误时以非零状态退出。

## 调度

`ops/pay-gateway-reconcile.service.in` 和 `ops/pay-gateway-reconcile.timer.in` 为 systemd 模板。部署后将服务模板中的 `@USER@`、`@GROUP@`、`@ROOT@`、`@PHP@` 分别替换为有权读取网关配置的运行账户、组、项目根目录和 PHP 可执行文件的绝对路径。默认读取项目的 `var/config.json`。使用其他配置路径时，在服务中设置 `GATEWAY_CONFIG`。

将渲染后的文件安装为 `pay-gateway-reconcile.service` 和 `pay-gateway-reconcile.timer`，执行 `systemctl daemon-reload` 和 `systemctl enable --now pay-gateway-reconcile.timer`。模板在启动后约两分钟开始，之后每次任务结束约五分钟再次调度。确认运行账户与通知进程具有相同的必要配置访问权限。

使用 `systemctl status pay-gateway-reconcile.timer` 查看调度状态，使用 `journalctl -u pay-gateway-reconcile.service` 查看任务计数和错误。出现查单错误时，核对上游协议与配置；任务不会据此强制将订单标为已支付。

暂停任务时执行 `systemctl disable --now pay-gateway-reconcile.timer`。停止调度不影响上游异步通知及人工查单。
