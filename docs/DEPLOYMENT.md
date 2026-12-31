# 网关部署流程

主业务服务器上的站点目录为 `/www/wwwroot/pay.anmc.cn/public`，Web 根目录为其 `web/`。私有配置位于 `var/config.json`。通知进程由 `pay-gateway-worker.service` 托管。

每次代码变更通过测试后，先在本地提交形成可追溯版本，用 `git archive` 生成源码包。通过已授权的服务器上传工具传输源码包，在站点目录之外的私有临时目录解压。部署脚本从解压后的源码目录执行。

~~~sh
/www/server/php/82/bin/php ops/deploy.php --target=/www/wwwroot/pay.anmc.cn/public
systemctl restart pay-gateway-worker.service
systemctl is-active pay-gateway-worker.service
curl -fsS https://pay.anmc.cn/healthz
~~~

脚本校验 PHP 语法，备份数据库和将被替换的文件，执行增量建表，再逐文件原子替换。备份保存在 `var/deploy-backups/`，仅管理员可读。脚本失败会尝试恢复已替换的文件。数据库迁移仅新增表，回滚代码时不自动恢复数据库，以免覆盖部署后产生的订单。

自动查单的 systemd 模板随源码部署。首次启用调度和停止调度的方法见 [自动查单说明](AUTO-RECONCILIATION.md)。回退到不包含该任务的版本前，先停止并禁用查单定时器。

告警调度模板也随源码部署，安装方法见 [异常告警](ALERTS.md)。回退到不包含告警任务的版本前，先停止并禁用告警定时器。

每日对账调度模板随源码部署，安装和回退方法见 [每日对账与统计](DAILY-STATEMENTS.md)。

首次启用管理员后台使用 `--initialize-admin`。脚本仅在尚未配置后台时创建管理员 `operator` 和主密钥，并将一次性初始密码写入私有的 `var/admin-initial-password`。请通过服务器终端安全读取，登录后修改密码并删除该初始密码文件。后续部署无需此参数。

需要回退代码时，使用对应版本的部署脚本和备份目录执行 `--target=... --rollback=备份目录绝对路径`，随后重启通知进程并验证。回退前确认目标版本能兼容当前数据库及配置。

从支持下游易支付的版本回退到旧版前，请先关闭兼容入口并处理完历史易支付订单和通知。旧版通知进程无法投递易支付格式的通知。

审核前不推送 GitHub。用户确认后再按要求推送或发布版本。
