<?php
declare(strict_types=1);
namespace Cashier;

final class AdminView
{
    private static function e(mixed $value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function time(mixed $timestamp): string
    {
        if (!$timestamp) { return '—'; }
        return (new \DateTimeImmutable('@' . (int)$timestamp))->setTimezone(new \DateTimeZone('Asia/Shanghai'))
            ->format('Y-m-d H:i:s');
    }

    private static function hidden(string $name, mixed $value): string
    {
        return '<input type="hidden" name="' . self::e($name) . '" value="' . self::e($value) . '">';
    }

    private static function field(string $label, string $name, string $value = '', string $type = 'text',
        bool $required = true, string $hint = ''): string
    {
        return '<label class="field"><span>' . self::e($label) . '</span><input type="' . self::e($type) .
            '" name="' . self::e($name) . '" value="' . self::e($value) . '"' . ($required ? ' required' : '') .
            ($type === 'password' ? ' autocomplete="new-password"' : '') . '>' .
            ($hint !== '' ? '<small>' . self::e($hint) . '</small>' : '') . '</label>';
    }

    private static function password(): string
    {
        return '<label class="field"><span>管理员当前密码</span><input type="password" name="password" ' .
            'autocomplete="current-password" required maxlength="72"></label>';
    }

    private static function form(array $session, string $action, array $hidden, string $content, string $button,
        bool $danger = false, bool $confirm = true): string
    {
        $html = '<form method="post" action="/admin/action" class="action-form">' .
            self::hidden('csrf', $session['csrf']) . self::hidden('action', $action);
        foreach ($hidden as $key => $value) { $html .= self::hidden($key, $value); }
        return $html . $content . ($confirm ? self::password() : '') . '<button class="' .
            ($danger ? 'danger' : 'primary') . '" type="submit">' . self::e($button) . '</button></form>';
    }

    private static function layout(string $title, string $content, ?array $session = null, string $active = ''): string
    {
        $nav = '';
        if ($session) {
            foreach (['orders' => '订单管理', 'apps' => '业务与密钥', 'provider' => '上游设置',
                'audit' => '操作记录', 'account' => '账号安全'] as $path => $label) {
                $nav .= '<a href="/admin/' . $path . '"' . ($active === $path ? ' aria-current="page"' : '') .
                    '>' . self::e($label) . '</a>';
            }
            $nav = '<nav aria-label="管理导航">' . $nav . '</nav><div class="nav-user"><span>' . self::e($session['username']) . '</span>' .
                self::form($session, 'logout', [], '', '退出登录', false, false) . '</div>';
        }
        return '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" ' .
            'content="width=device-width,initial-scale=1"><title>' . self::e($title) . ' · 支付管理</title>' .
            '<link rel="stylesheet" href="/admin.css"></head><body><a class="skip" href="#main">跳到主要内容</a>' .
            '<div class="shell"><aside><div class="brand"><span class="brand-mark" aria-hidden="true">¥</span>' .
            '<div><strong>支付管理</strong><small>网关控制台</small></div></div>' .
            $nav . '</aside>' .
            '<main id="main"><header><p class="eyebrow">PAYMENT CONSOLE</p><h1>' . self::e($title) .
            '</h1></header>' . $content . '</main></div></body></html>';
    }

    private static function notice(string $notice): string
    {
        $messages = ['saved' => '配置已保存。', 'reconciled' => '上游已确认，订单已补单并写入通知队列。',
            'already_paid' => '订单已确认支付。', 'still_pending' => '上游尚未确认支付，订单状态未改变。',
            'requeued' => '通知已重新加入队列。'];
        return isset($messages[$notice]) ? '<p role="status" class="notice">' . self::e($messages[$notice]) . '</p>' : '';
    }

    private static function status(string $status): string
    {
        $labels = ['pending' => '待支付', 'paid' => '已支付', 'delivered' => '已送达', 'dead' => '失败待处理'];
        $class = in_array($status, ['pending', 'paid', 'delivered', 'dead'], true) ? $status : '';
        return '<span class="badge ' . $class . '">' . self::e($labels[$status] ?? $status) . '</span>';
    }

    public static function login(string $csrf, string $error): string
    {
        $body = '<section class="card narrow">' . ($error ? '<p role="alert" class="alert">' . self::e($error) . '</p>' : '') .
            '<form method="post" action="/admin/login" class="action-form">' . self::hidden('csrf', $csrf) .
            '<label class="field"><span>管理员账号</span><input name="username" autocomplete="username" required maxlength="64"></label>' .
            '<label class="field"><span>密码</span><input type="password" name="password" autocomplete="current-password" required maxlength="72"></label>' .
            '<button class="primary" type="submit">登录</button></form></section>';
        return self::layout('管理员登录', $body);
    }

    public static function orders(array $session, Config $config, array $data, string $notice): string
    {
        $stats = $data['stats'];
        $body = self::notice($notice) . '<div class="metrics"><section class="card"><small>今日创建</small><strong>' .
            (int)$stats['created_count'] . '</strong></section><section class="card"><small>今日确认金额</small><strong>¥ ' .
            self::e(Money::decimal((int)($stats['paid_amount'] ?? 0))) . '</strong></section><section class="card"><small>失败通知</small><strong>' .
            (int)$data['dead'] . '</strong></section></div>';
        $body .= '<section class="card"><h2>订单列表</h2><form method="get" action="/admin/orders" class="filters">' .
            '<label class="field"><span>订单状态</span><select name="status">';
        foreach (['' => '全部状态', 'pending' => '待支付', 'paid' => '已支付'] as $value => $label) {
            $body .= '<option value="' . self::e($value) . '"' . ($data['status'] === $value ? ' selected' : '') . '>' . self::e($label) . '</option>';
        }
        $body .= '</select></label><label class="field"><span>业务</span><select name="app"><option value="">全部业务</option>';
        foreach (array_keys($config->apps) as $id) {
            $body .= '<option value="' . self::e($id) . '"' . ($data['app'] === $id ? ' selected' : '') . '>' . self::e($id) . '</option>';
        }
        $body .= '</select></label><label class="field"><span>订单号</span><input name="q" value="' . self::e($data['q']) .
            '" maxlength="128" placeholder="完整网关或业务订单号"></label><button class="primary" type="submit">筛选</button></form>' .
            '<small class="scroll-hint">左右滑动查看完整表格</small><div class="table-wrap"><table><thead><tr><th>订单</th><th>业务</th><th>金额</th><th>状态</th><th>创建时间</th></tr></thead><tbody>';
        foreach ($data['rows'] as $row) {
            $body .= '<tr><td><a class="mono" href="/admin/orders/' . self::e($row['id']) . '">' . self::e($row['merchant_order_no']) .
                '</a><small>' . self::e($row['name']) . '</small></td><td>' . self::e($row['app_id']) . '</td><td>¥ ' .
                self::e(Money::decimal((int)$row['amount_minor'])) . '</td><td>' . self::status($row['status']) . '</td><td>' .
                self::e(self::time($row['created_at'])) . '</td></tr>';
        }
        if (!$data['rows']) { $body .= '<tr><td colspan="5">没有匹配的订单。</td></tr>'; }
        $body .= '</tbody></table></div><div class="pagination"><span>共 ' . (int)$data['total'] . ' 条 · 第 ' .
            (int)$data['page'] . ' 页</span>';
        foreach ([-1 => '上一页', 1 => '下一页'] as $delta => $label) {
            $page = $data['page'] + $delta;
            if ($page >= 1 && $page <= 10000 && ($delta < 0 || ($page - 1) * 25 < $data['total'])) {
                $url = '/admin/orders?' . http_build_query(['status' => $data['status'], 'app' => $data['app'], 'q' => $data['q'], 'page' => $page]);
                $body .= '<a href="' . self::e($url) . '">' . $label . '</a>';
            }
        }
        return self::layout('订单管理', $body . '</div></section>', $session, 'orders');
    }

    public static function order(array $session, array $order, array $audit, array $events, string $notice): string
    {
        $body = self::notice($notice) . '<p><a href="/admin/orders">返回订单列表</a></p><section class="card"><h2>订单详情</h2><dl class="details">';
        foreach (['网关订单号' => $order['id'], '业务订单号' => $order['merchant_order_no'], '业务' => $order['app_id'],
            '商品' => $order['name'], '金额' => '¥ ' . Money::decimal((int)$order['amount_minor']),
            '支付方式' => $order['payment_method'] ?? '尚未选择', '上游单号' => $order['provider_trade_no'] ?? '—',
            '创建时间' => self::time($order['created_at']), '支付时间' => self::time($order['paid_at'])] as $label => $value) {
            $body .= '<div><dt>' . self::e($label) . '</dt><dd>' . self::e($value) . '</dd></div>';
        }
        $body .= '<div><dt>状态</dt><dd>' . self::status($order['status']) . '</dd></div></dl>';
        if ($order['status'] === 'pending' && $order['payment_method'] !== null) {
            $body .= '<h3>查单补单</h3><p class="muted">向该订单对应的上游查单，确认已支付并核对金额后才会补单。</p>' .
                self::form($session, 'reconcile', ['order_id' => $order['id']], '', '查单并补单');
        }
        $body .= '</section><section class="card"><h2>业务通知</h2>';
        if (!$events) { $body .= '<p class="muted">尚无通知事件。</p>'; }
        foreach ($events as $event) {
            $body .= '<div class="event"><p>' . self::status($event['state']) . ' · 尝试 ' . (int)$event['attempts'] . ' 次</p>';
            if ($event['state'] === 'dead') {
                $body .= self::form($session, 'requeue', ['event_id' => $event['event_id']], '', '重新投递', true);
            }
            $body .= '</div>';
        }
        $body .= '</section><section class="card"><h2>订单记录</h2><ul class="timeline">';
        foreach ($audit as $entry) {
            $body .= '<li><time>' . self::e(self::time($entry['created_at'])) . '</time> <span>' . self::e($entry['action']) . '</span></li>';
        }
        return self::layout('订单详情', $body . '</ul></section>', $session, 'orders');
    }

    public static function apps(array $session, Config $config, string $notice): string
    {
        $rev = ['revision' => $config->settingsRevision];
        $body = self::notice($notice) . '<section class="card"><h2>新增业务</h2><p class="muted">保存后生成独立 API 密钥和通知密钥，仅显示一次。</p>' .
            '<details><summary>展开新增表单</summary>' . self::form($session, 'app_create', $rev,
                self::field('业务 ID', 'app_id') . self::field('HTTPS 通知地址', 'webhook_url', '', 'url') .
                self::field('浏览器返回地址', 'return_url', '', 'url', false), '创建业务') . '</details></section>';
        foreach ($config->apps as $id => $app) {
            $enabled = ($app['enabled'] ?? true) === true;
            $hidden = $rev + ['app_id' => $id];
            $body .= '<section class="card"><div class="card-head"><h2>' . self::e($id) . '</h2>' .
                ($enabled ? '<span class="badge paid">启用</span>' : '<span class="badge dead">停用</span>') . '</div>' .
                '<dl class="details"><div><dt>通知地址</dt><dd>' . self::e($app['webhook_url']) . '</dd></div>' .
                '<div><dt>返回地址</dt><dd>' . self::e(($app['return_url'] ?? '') ?: '—') . '</dd></div></dl>' .
                '<details><summary>编辑业务地址</summary>' . self::form($session, 'app_update', $hidden,
                    self::field('HTTPS 通知地址', 'webhook_url', $app['webhook_url'], 'url') .
                    self::field('浏览器返回地址', 'return_url', $app['return_url'] ?? '', 'url', false), '保存地址') . '</details>' .
                '<details><summary>管理密钥与状态</summary>';
            foreach (array_keys($app['keys']) as $keyId) {
                $body .= '<div class="event"><p>API 密钥编号 <code>' . self::e($keyId) . '</code></p>';
                if (count($app['keys']) > 1) {
                    $body .= self::form($session, 'key_remove', $hidden + ['key_id' => $keyId], '', '停用此密钥', true);
                }
                $body .= '</div>';
            }
            $body .= self::form($session, 'key_add', $hidden, self::field('新密钥编号', 'key_id'), '生成新 API 密钥') .
                '<p class="muted">通知密钥轮换后需立即更新业务端的验签配置。</p>' .
                self::form($session, 'webhook_rotate', $hidden, '', '轮换通知密钥', true) .
                self::form($session, 'app_toggle', $hidden, '', $enabled ? '停用业务建单' : '启用业务建单', $enabled) .
                '</details></section>';
        }
        return self::layout('业务与密钥', $body, $session, 'apps');
    }

    public static function provider(array $session, Config $config, string $notice): string
    {
        $p = $config->provider;
        $body = self::notice($notice) . '<section class="card"><h2>当前上游</h2><p class="muted">配置版本 ' .
            $config->settingsRevision . '。已创建的订单继续使用其原上游版本。</p>';
        if ($p['driver'] !== 'epay') {
            return self::layout('上游设置', $body . '<p>本地模拟上游需通过配置文件调整。</p></section>', $session, 'provider');
        }
        $body .= self::form($session, 'provider_save', ['revision' => $config->settingsRevision],
            self::field('商户号', 'pid', (string)$p['pid']) . self::field('支付提交地址', 'submit_url', $p['submit_url'], 'url') .
            self::field('查单地址', 'query_url', $p['query_url'] ?? '', 'url', false) .
            self::field('支付方式', 'methods', implode(',', $p['methods']), 'text', true, '多个方式使用英文逗号分隔。') .
            self::field('新上游密钥', 'provider_key', '', 'password', false, '留空保留当前密钥。'), '保存上游设置', true) . '</section>';
        return self::layout('上游设置', $body, $session, 'provider');
    }

    public static function audit(array $session, array $rows): string
    {
        $body = '<section class="card"><h2>最近操作</h2><div class="table-wrap"><table><thead><tr><th>时间</th>' .
            '<th>管理员</th><th>操作</th><th>对象</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $body .= '<tr><td>' . self::e(self::time($row['created_at'])) . '</td><td>' . self::e($row['username'] ?? $row['actor_id']) .
                '</td><td>' . self::e($row['action']) . '</td><td class="mono">' . self::e($row['subject']) . '</td></tr>';
        }
        if (!$rows) { $body .= '<tr><td colspan="4">暂无记录。</td></tr>'; }
        return self::layout('操作记录', $body . '</tbody></table></div></section>', $session, 'audit');
    }

    public static function account(array $session): string
    {
        $fields = '<label class="field"><span>新密码</span><input type="password" name="new_password" ' .
            'autocomplete="new-password" required minlength="12" maxlength="72"></label>' .
            '<label class="field"><span>确认新密码</span><input type="password" name="confirm_password" ' .
            'autocomplete="new-password" required minlength="12" maxlength="72"></label>';
        return self::layout('账号安全', '<section class="card narrow"><h2>修改密码</h2><p class="muted">修改后所有登录会话将失效。</p>' .
            self::form($session, 'password_change', [], $fields, '修改密码') . '</section>', $session, 'account');
    }

    public static function oneTime(array $session, array $secrets): string
    {
        $body = '<section class="card narrow"><p role="status" class="notice">配置已保存。请立即将以下凭据安全交付给业务端，离开后无法再次查看。</p>';
        foreach ($secrets as $label => $value) {
            $body .= '<label class="field"><span>' . self::e($label) . '</span><textarea readonly rows="2" spellcheck="false">' .
                self::e($value) . '</textarea></label>';
        }
        return self::layout('新生成的密钥', $body . '<p><a href="/admin/apps">返回业务管理</a></p></section>', $session, 'apps');
    }

    public static function error(?array $session, string $code, string $path): string
    {
        $messages = ['invalid_csrf' => '请求校验失败，请刷新页面后重试。', 'admin_rate_limited' => '尝试次数过多，请稍后再试。',
            'admin_password_incorrect' => '管理员密码错误。', 'settings_changed' => '配置已被其他会话更新，请刷新后重试。',
            'invalid_settings' => '配置无效，请检查字段、地址及密钥。', 'app_exists' => '业务 ID 已存在。',
            'key_exists' => '密钥编号已存在。', 'app_not_found' => '业务不存在。', 'order_not_queryable' => '订单尚未发起上游支付，无法查单。',
            'query_not_configured' => '该订单的上游未配置查单地址。', 'upstream_query_failed' => '上游查单或金额核对失败，订单未被强制修改。',
            'event_not_dead' => '通知不处于可重投的失败状态。', 'password_mismatch' => '两次新密码不一致。',
            'invalid_password' => '密码须为 12 至 72 字节。', 'route_not_found' => '页面不存在。'];
        $body = '<section class="card narrow"><p role="alert" class="alert">' . self::e($messages[$code] ?? '请求未完成，请检查输入或稍后重试。') .
            '</p><p><a href="' . ($session ? '/admin/orders' : '/admin/login') . '">返回管理入口</a></p></section>';
        return self::layout('操作未完成', $body, $session);
    }
}
