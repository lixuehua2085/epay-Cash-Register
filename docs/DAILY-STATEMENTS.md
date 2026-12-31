# 每日对账与业务统计

管理员可在后台打开“每日对账”和“业务统计”。所有日期使用北京时间。

## 每日对账

系统按账单日期和上游商户号生成报告。每天北京时间 00:20 自动重新计算最近 7 个完整自然日，覆盖当前上游、历史订单使用的上游和已导入账单的商户。迟到的支付确认会在下一次运行时纳入报告。管理员也可以手动选择历史日期和商户号重新生成报告。

网关尚未接入上游账单下载接口。请从上游获取对应商户和日期的已支付交易明细，整理为下述 CSV 后上传。没有上游账单时报告显示“等待上游账单”，系统不会将其标记为一致。

~~~csv
out_trade_no,trade_no,money
0123456789abcdef0123456789abcdef,trade-001,12.34
~~~

- 第一列为网关发给上游的订单号，使用 32 位小写十六进制字符。
- 第二列为上游交易号，允许英文字母、数字和点、下划线、冒号、连字符。
- 第三列为人民币元，最多两位小数，必须大于零。导出时仅保留已支付交易，不包含退款、手续费或结算金额。
- 支持 UTF-8 CSV 和可选 BOM。表头及顺序须与示例一致，单行最多 4096 字节，每份文件最多 5 MiB 和 20,000 行交易。单日网关已确认订单超过 20,000 笔时任务会报错，需要先扩展处理容量。
- 上传受 PHP 的 upload_max_filesize、post_max_size 及 Nginx 的 client_max_body_size 限制。部署环境需要允许包含表单开销的文件大小。

本地以支付确认时间归属日期，可能与上游实际支付时间跨日。报告会列出重复订单号、重复交易号、本地缺单或未支付、确认日期或商户不同、金额或交易号不一致，以及上游账单缺少的本地订单。请先核对原始账单和支付状态，必要时使用已有的订单查单流程。

导入不同内容会创建新版本，重复上传相同文件不会重复创建版本。报告内容保留历史。管理员可填写核查说明并标记已核查，也可重新打开差异。重新生成报告时，证据相同的差异保留核查状态，金额变化的差异需要重新核查。对账过程不会修改订单状态或发送支付通知。

## 业务统计

后台支持按业务和日期筛选，单次最多查询 90 天。创建订单成功率按所选期间创建的订单中截至查询时已支付的比例计算。确认笔数和金额按支付确认日期归属。通知的已送达、待投递和失败数量采用查询时的队列状态。金额为订单原始确认金额，未扣除退款和手续费。

## 运维

部署源码后安装 ops 目录中的 pay-gateway-statements.service.in 和 pay-gateway-statements.timer.in。将模板中的 USER、GROUP、ROOT 和 PHP 占位符替换为站点运行用户、用户组、站点绝对路径及 PHP 可执行文件路径，保存到 systemd 的系统服务目录。随后执行

~~~sh
systemctl daemon-reload
systemctl enable --now pay-gateway-statements.timer
systemctl start pay-gateway-statements.service
systemctl status pay-gateway-statements.timer
systemctl show pay-gateway-statements.service -p Result -p ExecMainStatus
~~~

也可从站点根目录运行下列命令。使用站点运行用户执行，配置和数据库权限应与通知进程一致。

~~~sh
php bin/daily-statements.php --days=7
php bin/daily-statements.php --date=2026-12-29 --pid=1234
php bin/daily-statements.php --date=2026-12-29 --pid=1234 --import=/private/statement.csv
~~~

查看调度日志使用 journalctl -u pay-gateway-statements.service。回退到不含此功能的版本前，先停止并禁用该定时器。数据库表保留，以免丢失对账和核查记录。
