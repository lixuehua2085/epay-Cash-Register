# 异常告警

后台「异常告警」显示最近扫描时间、各项状态、阈值和最近 50 条触发或恢复记录。管理员可输入当前密码修改阈值和接收地址。阈值为 0 时关闭该项。

## 监测范围

| 项目 | 默认阈值 | 统计口径 |
| --- | --- | --- |
| 失败通知 | 1 | 当前处于死信状态的业务通知 |
| 通知积压 | 1 | 支付确认后超过设定分钟数仍在等待投递的通知 |
| 查单错误 | 1 | 近 30 天待支付订单最近一次查单失败、确认失败或缺少查单配置 |
| 近期上游二维码异常 | 3 | 近 15 分钟创建且仍待支付的订单中，二维码生成失败的数量 |
| 待支付订单积压 | 20 | 近 30 天已选择支付方式且超过设定分钟数仍待支付的订单 |

待支付订单可能由用户主动放弃，按业务量调整阈值。扫描达到阈值时记录一次触发事件，连续两次扫描低于阈值时记录恢复事件。扫描失败会保留上一次状态。

## 投递

默认仅在后台记录告警。需要外部通知时，在后台填写 HTTPS 接收地址和独立的签名密钥。地址及密钥加密保存在数据库，页面不会回显。地址受现有通知网络策略约束，访问私网须在配置中逐个允许目标 IPv4 地址。

接收端收到 JSON POST，事件类型为 \`alert.firing\` 或 \`alert.resolved\`。正文包含 \`event_id\`、\`type\`、\`created_at\` 和 \`data\`。数据包含告警项目、数量、阈值和首次触发时间。请求头包括 \`X-Gateway-Event-Id\`、\`X-Gateway-Timestamp\` 和 \`X-Gateway-Signature\`。

签名使用告警密钥计算 HMAC-SHA256，输入为用换行连接的 \`v1\`、Unix 秒时间戳、事件 ID 和原始请求体的 SHA256 小写十六进制摘要。接收端应校验时间和签名，并按事件 ID 去重。返回 2xx 后标记为已投递。失败按递增间隔重试，同一项目的恢复事件会等待此前的触发事件投递。

更换或清除接收地址或密钥会取消尚未投递的事件。配置新地址后，当前仍在告警中的项目会生成新的触发事件。已发出的请求可能在配置变更时完成。

## 调度

部署包提供 \`ops/pay-gateway-alerts.service.in\` 和 \`ops/pay-gateway-alerts.timer.in\`。按照 [自动查单的调度说明](AUTO-RECONCILIATION.md#调度)替换运行账户、组、项目路径和 PHP 路径，安装为 \`pay-gateway-alerts.service\` 与 \`pay-gateway-alerts.timer\`。执行 \`systemctl daemon-reload\` 和 \`systemctl enable --now pay-gateway-alerts.timer\`。

任务在每次结束约一分钟后再次扫描并处理待投递事件。使用 \`systemctl status pay-gateway-alerts.timer\` 查看调度，使用 \`journalctl -u pay-gateway-alerts.service\` 查看任务结果。独立监控定时器和最近扫描时间可以发现任务本身停止的情况。

暂停调度使用 \`systemctl disable --now pay-gateway-alerts.timer\`。暂停期间后台保留已记录的状态。
