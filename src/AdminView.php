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

    private static function icon(string $name): string
    {
        $paths = [
            'brand' => '<rect x="3" y="5" width="18" height="14" rx="3"/><path d="M3 10h18M7 15h4"/>',
            'orders' => '<rect x="5" y="3" width="14" height="18" rx="2"/><path d="M8 8h8M8 12h8M8 16h5"/>',
            'amount' => '<rect x="3" y="6" width="18" height="13" rx="3"/><path d="M3 10h18M7 15h4"/>',
            'notice' => '<path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"/>',
            'menu' => '<path d="M4 7h16M4 12h16M4 17h16"/>',
        ];
        return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" ' .
            'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' .
            ($paths[$name] ?? '') . '</svg>';
    }

    private static function metric(string $label, string $value, string $icon): string
    {
        return '<section class="card metric-card"><div class="metric-heading"><span>' . self::e($label) .
            '</span><span class="icon-box">' . self::icon($icon) . '</span></div><strong>' .
            self::e($value) . '</strong></section>';
    }

    private static function assetVersion(string $name): string
    {
        $root = dirname(__DIR__);
        $file = is_file($root . '/web/' . $name) ? $root . '/web/' . $name : $root . '/public/' . $name;
        return is_file($file) ? (string)filemtime($file) : '0';
    }

    private static function layout(string $title, string $content, ?array $session = null, string $active = ''): string
    {
        $nav = '';
        $user = '';
        if ($session) {
            foreach (['orders' => '订单管理', 'apps' => '业务与密钥', 'provider' => '上游设置',
                'statistics' => '业务统计', 'statements' => '每日对账', 'alerts' => '异常告警',
                'audit' => '操作记录', 'account' => '账号安全'] as $path => $label) {
                $nav .= '<a href="/admin/' . $path . '"' . ($active === $path ? ' aria-current="page"' : '') .
                    '>' . self::e($label) . '</a>';
            }
            $links = $nav;
            $nav = '<nav class="desktop-nav" aria-label="管理导航">' . $links . '</nav>' .
                '<details class="mobile-menu"><summary>' . self::icon('menu') . '菜单</summary>' .
                '<nav aria-label="移动端管理导航">' . $links . '</nav></details>';
            $user = '<div class="nav-user"><span>' . self::e($session['username']) . '</span>' .
                self::form($session, 'logout', [], '', '退出登录', false, false) . '</div>';
        }
        $descriptions = [
            '订单管理' => '查询订单状态，核对支付并处理业务通知。',
            '订单详情' => '查看订单信息、支付状态与通知记录。',
            '业务与密钥' => '管理各业务的接入地址、API 密钥和通知密钥。',
            '上游设置' => '管理支付上游的商户信息与接口配置。',
            '异常告警' => '查看网关异常、恢复记录与告警投递状态。',
            '业务统计' => '按日期和业务查看订单、确认金额与通知情况。',
            '每日对账' => '导入上游账单，查看差异和处理记录。',
            '对账详情' => '核对上游与网关记录，保存差异处理说明。',
            '操作记录' => '查看管理员登录和配置变更记录。',
            '账号安全' => '管理管理员账号的登录密码。',
            '管理员登录' => '使用管理员账号进入支付网关控制台。',
            '新生成的密钥' => '请妥善保存本次生成的凭据。',
            '操作未完成' => '请查看提示并返回管理入口。',
        ];
        $description = $descriptions[$title] ?? '';
        return '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" ' .
            'content="width=device-width,initial-scale=1"><title>' . self::e($title) . ' · 支付管理</title>' .
            '<link rel="stylesheet" href="/admin.css?v=' . self::assetVersion('admin.css') . '">' .
            '<script src="/admin.js?v=' . self::assetVersion('admin.js') . '" defer></script></head>' .
            '<body><a class="skip" href="#main">跳到主要内容</a><header class="topbar"><div class="topbar-inner">' .
            '<a class="brand" href="/admin/"><span class="brand-mark">' . self::icon('brand') . '</span>' .
            '<span><strong>支付管理</strong><small>网关控制台</small></span></a>' . $nav . $user . '</div></header>' .
            '<main id="main" class="' . ($session ? 'console-page page-' . self::e($active) : 'auth-page') . '"><div class="page-heading">' .
            '<p class="eyebrow">PAYMENT CONSOLE</p><h1>' . self::e($title) . '</h1>' .
            ($description !== '' ? '<p class="page-description">' . self::e($description) . '</p>' : '') .
            '</div><div class="page-content">' . $content . '</div></main></body></html>';
    }

    private static function notice(string $notice): string
    {
        $messages = ['saved' => '配置已保存。', 'reconciled' => '上游已确认，订单已补单并写入通知队列。',
            'already_paid' => '订单已确认支付。', 'still_pending' => '上游尚未确认支付，订单状态未改变。',
            'requeued' => '通知已重新加入队列。', 'statement_imported' => '账单已导入并生成对账报告。',
            'statement_updated' => '对账报告已更新。', 'statement_reviewed' => '核查记录已保存。'];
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
        $body = self::notice($notice) . '<div class="metrics" aria-label="订单概览">' .
            self::metric('今日创建', (string)(int)$stats['created_count'], 'orders') .
            self::metric('今日确认金额', '¥ ' . Money::decimal((int)($stats['paid_amount'] ?? 0)), 'amount') .
            self::metric('失败通知', (string)(int)$data['dead'], 'notice') . '</div>';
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
            '<small class="scroll-hint">表格可左右滑动</small><div class="table-wrap" role="region" aria-label="订单列表" tabindex="0"><table><thead><tr><th scope="col">订单</th><th scope="col">业务</th><th scope="col">金额</th><th scope="col">状态</th><th scope="col">创建时间</th></tr></thead><tbody>';
        foreach ($data['rows'] as $row) {
            $body .= '<tr><td><a class="mono" href="/admin/orders/' . self::e($row['id']) . '">' . self::e($row['merchant_order_no']) .
                '</a><small>' . self::e($row['name']) . '</small></td><td>' . self::e($row['app_id']) . '</td><td>¥ ' .
                self::e(Money::decimal((int)$row['amount_minor'])) . '</td><td>' . self::status($row['status']) . '</td><td>' .
                self::e(self::time($row['created_at'])) . '</td></tr>';
        }
        if (!$data['rows']) { $body .= '<tr><td class="empty-cell" colspan="5">没有匹配的订单。</td></tr>'; }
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
        $actions = ['created' => '订单创建', 'method_selected' => '选择支付方式', 'paid' => '支付确认',
            'auto_reconciled' => '自动查单补单'];
        foreach ($audit as $entry) {
            $body .= '<li><time>' . self::e(self::time($entry['created_at'])) . '</time> <span>' .
                self::e($actions[$entry['action']] ?? $entry['action']) . '</span></li>';
        }
        return self::layout('订单详情', $body . '</ul></section>', $session, 'orders');
    }

    public static function apps(array $session, Config $config, string $notice): string
    {
        $rev = ['revision' => $config->settingsRevision];
        $body = self::notice($notice) . '<section class="card"><h2>易支付 V1 兼容接入</h2>' .
            '<p class="muted">控制下游易支付请求入口。每个业务使用独立商户号和密钥。</p>' .
            self::form($session, 'epay_compat_save', $rev,
                '<label class="proxy-toggle"><input type="checkbox" name="epay_compat_enabled" value="1"' .
                ($config->epayCompatEnabled ? ' checked' : '') . '>启用易支付兼容接口</label>', '保存兼容设置') . '</section>';
        $epayFields = static fn(array $p): string =>
            self::field('易支付商户号 PID', 'epay_pid', $p['pid'] ?? '') .
            self::field('易支付异步通知地址', 'epay_notify_url', $p['notify_url'] ?? '', 'url') .
            self::field('易支付浏览器返回地址', 'epay_return_url', $p['return_url'] ?? '', 'url', false);
        $body .= '<section class="card"><h2>新增易支付业务</h2><p class="muted">生成独立易支付密钥，仅显示一次。</p>' .
            '<details><summary>展开易支付业务表单</summary>' . self::form($session, 'app_epay_create', $rev,
                self::field('业务 ID', 'app_id') . $epayFields([]), '创建易支付业务') . '</details></section>';
        $body .= '<section class="card"><h2>新增业务</h2><p class="muted">保存后生成独立 API 密钥和通知密钥，仅显示一次。</p>' .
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
                '<p class="muted">JSON 接入 ' . (($app['native_enabled'] ?? true) ? '已启用' : '未启用') . '</p>' .
                '<details><summary>编辑业务地址</summary>' . self::form($session, 'app_update', $hidden,
                    self::field('HTTPS 通知地址', 'webhook_url', $app['webhook_url'], 'url') .
                    self::field('浏览器返回地址', 'return_url', $app['return_url'] ?? '', 'url', false), '保存地址') . '</details>' .
                '<details><summary>易支付接入设置</summary>' .
                self::form($session, 'app_epay_save', $hidden, $epayFields($app['epay'] ?? []), '保存易支付设置') .
                (isset($app['epay']) ? self::form($session, 'app_epay_rotate', $hidden, '', '轮换易支付密钥', true) : '') .
                (isset($app['epay']) && ($app['native_enabled'] ?? true)
                    ? self::form($session, 'app_epay_remove', $hidden, '', '移除易支付接入', true) : '') . '</details>' .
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
            self::field('新上游密钥', 'provider_key', '', 'password', false, '留空保留当前密钥。'), '保存上游设置') . '</section>';
        $rules = json_encode($p['page_proxy_replacements'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES |
            JSON_THROW_ON_ERROR);
        $body .= '<section class="card"><h2>实验性支付页面代理</h2>' .
            '<p class="muted">静态代理展示上游静态页面。API 二维码模式通过上游接口获取支付码，并在网关本地展示。</p>' .
            self::form($session, 'provider_proxy_save', ['revision' => $config->settingsRevision],
                '<label class="proxy-toggle"><input type="checkbox" name="page_proxy_enabled" value="1"' .
                (($p['page_proxy_enabled'] ?? false) ? ' checked' : '') . '>启用支付页面代理</label>' .
                '<label class="field"><span>展示方式</span><select name="page_proxy_mode">' .
                '<option value="static"' . (($p['page_proxy_mode'] ?? 'static') === 'static' ? ' selected' : '') .
                '>静态页面代理</option><option value="api_qr"' .
                (($p['page_proxy_mode'] ?? 'static') === 'api_qr' ? ' selected' : '') .
                '>上游 API 二维码</option></select></label>' .
                self::field('上游 API 支付地址', 'page_proxy_api_url',
                    $p['page_proxy_api_url'] ?? QrPayment::suggestUrl($p['submit_url']), 'url', false,
                    'API 二维码模式使用此 HTTPS 地址，通常为 mapi.php。') .
                '<label class="field"><span>文字或 HTML 片段替换</span><textarea name="page_proxy_replacements" rows="5" ' .
                'maxlength="2048">' . self::e($rules) . '</textarea><small>填写 JSON 数组，按顺序进行字面替换。' .
                '例如 [{"find":"原文字","replace":"新文字"}]。留空或填 [] 表示不替换。</small></label>',
                '保存代理设置') . '</section>';
        return self::layout('上游设置', $body, $session, 'provider');
    }

    private static function rate(int $paid, int $created): string
    {
        return $created > 0 ? number_format($paid * 100 / $created, 1) . '%' : '—';
    }

    public static function statistics(array $session, Config $config, array $data): string
    {
        $options = '<option value="">全部业务</option>';
        $appIds = array_unique(array_merge(array_keys($config->apps), array_keys($data['apps']),
            $data['app'] !== '' ? [$data['app']] : []));
        sort($appIds);
        foreach ($appIds as $id) {
            $options .= '<option value="' . self::e($id) . '"' . ($data['app'] === $id ? ' selected' : '') .
                '>' . self::e($id) . '</option>';
        }
        $body = '<section class="card"><form method="get" action="/admin/statistics" class="filters">' .
            self::field('开始日期', 'from', $data['from'], 'date') . self::field('结束日期', 'to', $data['to'], 'date') .
            '<label class="field"><span>业务</span><select name="app">' . $options . '</select></label>' .
            '<button class="primary" type="submit">查询统计</button></form></section>';
        $total = $data['total'];
        $body .= '<div class="metrics">' . self::metric('创建订单', (string)$total['created'], 'orders') .
            self::metric('确认支付', (string)$total['payments'], 'orders') .
            self::metric('确认金额', '¥ ' . Money::decimal($total['amount']), 'amount') .
            self::metric('创建订单成功率', self::rate($total['cohort_paid'], $total['created']), 'amount') .
            self::metric('失败通知', (string)$total['dead'], 'notice') . '</div>';
        $body .= '<section class="card"><h2>业务明细</h2><div class="table-wrap"><table><thead><tr>' .
            '<th>业务</th><th>创建</th><th>成功率</th><th>确认笔数</th><th>确认金额</th><th>通知已送达</th><th>通知待投递</th><th>通知失败</th>' .
            '</tr></thead><tbody>';
        foreach ($data['apps'] as $id => $row) {
            $body .= '<tr><td>' . self::e($id) . '</td><td>' . $row['created'] . '</td><td>' .
                self::e(self::rate($row['cohort_paid'], $row['created'])) . '</td><td>' . $row['payments'] .
                '</td><td>¥ ' . Money::decimal($row['amount']) . '</td><td>' . $row['delivered'] .
                '</td><td>' . $row['pending'] . '</td><td>' . $row['dead'] . '</td></tr>';
        }
        if (!$data['apps']) { $body .= '<tr><td colspan="8">所选范围内暂无订单。</td></tr>'; }
        $body .= '</tbody></table></div></section><section class="card"><h2>每日趋势</h2>' .
            '<p class="muted">成功率按创建日期统计截至当前已支付的订单。确认笔数和金额按支付确认日期统计，通知状态取当前值。日期使用北京时间。</p>' .
            '<div class="table-wrap"><table><thead><tr><th>日期</th><th>创建</th><th>成功率</th><th>确认金额</th><th>金额趋势</th></tr></thead><tbody>';
        $max = max(1, ...array_column($data['days'], 'amount'));
        foreach ($data['days'] as $date => $row) {
            $body .= '<tr><td>' . self::e($date) . '</td><td>' . $row['created'] . '</td><td>' .
                self::e(self::rate($row['cohort_paid'], $row['created'])) . '</td><td>¥ ' . Money::decimal($row['amount']) .
                '</td><td><meter min="0" max="' . $max . '" value="' . $row['amount'] . '" aria-label="当日确认金额"></meter></td></tr>';
        }
        return self::layout('业务统计', $body . '</tbody></table></div></section>', $session, 'statistics');
    }

    private static function statementStatus(?string $status): string
    {
        return ['awaiting_bill' => '等待上游账单', 'matched' => '一致', 'differences' => '存在差异'][$status ?? ''] ?? '等待生成';
    }

    public static function statements(array $session, Config $config, array $rows, string $notice): string
    {
        $date = ReportDate::today()->modify('-1 day')->format('Y-m-d');
        $pid = ($config->provider['driver'] ?? '') === 'epay' ? (string)$config->provider['pid'] : '';
        $body = self::notice($notice) . '<section class="card"><h2>导入上游账单</h2>' .
            '<p class="muted">上传指定日期和商户的已支付交易 CSV。表头为 out_trade_no,trade_no,money，金额单位为元。每次导入会生成新的账单版本。</p>' .
            '<form method="post" enctype="multipart/form-data" action="/admin/statements/import" class="action-form">' .
            self::hidden('csrf', $session['csrf']) . self::field('账单日期', 'date', $date, 'date') .
            self::field('上游商户号', 'pid', $pid) .
            '<label class="field"><span>CSV 文件</span><input type="file" name="statement" accept=".csv,text/csv" required></label>' .
            self::password() . '<button class="primary" type="submit">导入并对账</button></form></section>';
        $body .= '<section class="card"><h2>重新对账</h2>' .
            self::form($session, 'statement_reconcile', [],
                self::field('账单日期', 'date', $date, 'date') . self::field('上游商户号', 'pid', $pid),
                '重新生成报告') . '</section>';
        $body .= '<section class="card"><h2>每日报告</h2><div class="table-wrap"><table><thead><tr>' .
            '<th>日期</th><th>上游商户</th><th>状态</th><th>本地金额</th><th>上游金额</th><th>差异数</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $link = $row['report_id'] === null ? self::e($row['bill_date']) :
                '<a href="/admin/statements/' . (int)$row['report_id'] . '">' . self::e($row['bill_date']) . '</a>';
            $body .= '<tr><td>' . $link . '</td><td>' . self::e($row['provider_pid']) . '</td><td>' .
                self::e(self::statementStatus($row['status'])) . '</td><td>¥ ' . Money::decimal((int)$row['local_amount']) .
                '</td><td>' . ($row['active_batch_id'] === null ? '—' : '¥ ' . Money::decimal((int)$row['upstream_amount'])) .
                '</td><td>' . (int)$row['issue_count'] . '</td></tr>';
        }
        if (!$rows) { $body .= '<tr><td colspan="6">暂无报告。</td></tr>'; }
        return self::layout('每日对账', $body . '</tbody></table></div></section>', $session, 'statements');
    }

    public static function statement(array $session, array $data, string $notice): string
    {
        $r = $data['report'];
        $body = self::notice($notice) . '<p><a href="/admin/statements">返回每日对账</a></p>' .
            '<section class="card"><h2>' . self::e($r['bill_date']) . ' · 商户 ' . self::e($r['provider_pid']) .
            '</h2><p>' . self::e(self::statementStatus($r['status'])) . ' · 生成于 ' . self::e(self::time($r['created_at'])) .
            ($data['latest'] ? '' : ' · 历史报告') . '</p></section><div class="metrics">' .
            self::metric('本地确认金额', '¥ ' . Money::decimal((int)$r['local_amount']), 'amount') .
            self::metric('上游账单金额', $r['batch_id'] === null ? '—' : '¥ ' . Money::decimal((int)$r['upstream_amount']), 'amount') .
            self::metric('一致笔数', (string)(int)$r['matched_count'], 'orders') .
            self::metric('差异数', (string)(int)$r['issue_count'], 'notice') . '</div>';
        $body .= '<section class="card"><h2>差异记录</h2>';
        foreach ($data['issues'] as $issue) {
            $body .= '<article class="event"><h3>' . self::e(DailyStatements::KINDS[$issue['kind']] ?? $issue['kind']) .
                '</h3><p>网关订单 ' . self::e($issue['order_id'] ?? '—') . '</p><p>上游交易 ' .
                self::e($issue['trade_no'] ?? '—') . '</p><p>本地 ' .
                ($issue['local_amount'] === null ? '—' : '¥ ' . Money::decimal((int)$issue['local_amount'])) . ' · 上游 ' .
                ($issue['upstream_amount'] === null ? '—' : '¥ ' . Money::decimal((int)$issue['upstream_amount'])) .
                '</p><p>' . ($issue['review_status'] === 'acknowledged' ? '已核查' : '待核查') . ' ' .
                self::e($issue['review_note'] ?? '') . '</p>';
            if ($data['latest']) {
                $next = $issue['review_status'] === 'acknowledged' ? 'open' : 'acknowledged';
                $body .= self::form($session, 'statement_review',
                    ['issue_id' => $issue['id'], 'report_id' => $r['id'], 'status' => $next],
                    self::field('核查说明', 'note', '', 'text', $next === 'acknowledged'),
                    $next === 'acknowledged' ? '标记已核查' : '重新打开');
            }
            $body .= '</article>';
        }
        if (!$data['issues']) { $body .= '<p class="muted">本页没有差异记录。</p>'; }
        $body .= '<div class="pagination">';
        if ($data['page'] > 1) { $body .= '<a href="?page=' . ($data['page'] - 1) . '">上一页</a>'; }
        if ($data['page'] * 50 < (int)$r['issue_count']) { $body .= '<a href="?page=' . ($data['page'] + 1) . '">下一页</a>'; }
        $body .= '</div></section><section class="card"><h2>报告历史</h2><ul>';
        foreach ($data['history'] as $entry) {
            $body .= '<li><a href="/admin/statements/' . (int)$entry['id'] . '">' .
                self::e(self::time($entry['created_at'])) . ' · ' . self::e(self::statementStatus($entry['status'])) . '</a></li>';
        }
        return self::layout('对账详情', $body . '</ul></section>', $session, 'statements');
    }

    public static function alerts(array $session, array $data, string $notice): string
    {
        $settings = $data['settings'];
        $body = self::notice($notice) . '<section class="card"><h2>告警状态</h2><p class="muted">最近扫描 ' .
            self::e(self::time($data['last_scan_at'])) . '</p><div class="table-wrap"><table><thead><tr>' .
            '<th>项目</th><th>当前数量</th><th>阈值</th><th>状态</th></tr></thead><tbody>';
        foreach ($data['states'] as $row) {
            $label = AlertSettings::LABELS[$row['alert_key']] ?? $row['alert_key'];
            $status = (int)$row['threshold_value'] === 0 ? '已关闭' : ((int)$row['active'] === 1 ? '告警中' : '正常');
            $body .= '<tr><td>' . self::e($label) . '</td><td>' . (int)$row['metric_value'] . '</td><td>' .
                (int)$row['threshold_value'] . '</td><td>' . self::e($status) . '</td></tr>';
        }
        if (!$data['states']) { $body .= '<tr><td colspan="4">等待首次扫描。</td></tr>'; }
        $body .= '</tbody></table></div></section><section class="card"><h2>告警设置</h2>' .
            '<p class="muted">数量达到阈值时触发告警。阈值为 0 时关闭该项。连续两次扫描恢复正常后记录恢复事件。</p>';
        $fields = '';
        foreach (AlertSettings::LABELS as $key => $label) {
            $fields .= self::field($label . '阈值', $key, (string)$settings[$key], 'number');
        }
        $fields .= self::field('通知积压时长（分钟）', 'notification_minutes', (string)$settings['notification_minutes'], 'number') .
            self::field('待支付积压时长（分钟）', 'pending_minutes', (string)$settings['pending_minutes'], 'number') .
            self::field('告警 Webhook 地址', 'webhook_url', '', 'password', false,
                $settings['webhook_configured'] ? '已配置，留空保留当前地址。' : '选填 HTTPS 地址，留空仅记录在后台。') .
            self::field('告警签名密钥', 'webhook_secret', '', 'password', false, '首次配置需填写至少 32 字节，留空保留。') .
            '<label class="proxy-toggle"><input type="checkbox" name="clear_webhook" value="1">清除告警接收地址和密钥</label>';
        $body .= self::form($session, 'alert_settings_save', ['revision' => $data['revision']], $fields, '保存告警设置') .
            '</section><section class="card"><h2>最近告警记录</h2><div class="table-wrap"><table><thead><tr>' .
            '<th>项目</th><th>类型</th><th>时间</th><th>投递状态</th><th>尝试次数</th></tr></thead><tbody>';
        $states = ['local' => '仅后台记录', 'pending' => '等待投递', 'delivered' => '已投递', 'cancelled' => '已取消'];
        foreach ($data['events'] as $event) {
            $body .= '<tr><td>' . self::e(AlertSettings::LABELS[$event['alert_key']] ?? $event['alert_key']) .
                '</td><td>' . ($event['type'] === 'alert.firing' ? '触发' : '恢复') .
                '</td><td>' . self::e(self::time($event['created_at'])) . '</td><td>' .
                self::e($states[$event['state']] ?? $event['state']) . '</td><td>' . (int)$event['attempts'] . '</td></tr>';
        }
        if (!$data['events']) { $body .= '<tr><td colspan="5">暂无告警记录。</td></tr>'; }
        return self::layout('异常告警', $body . '</tbody></table></div></section>', $session, 'alerts');
    }

    public static function audit(array $session, array $rows): string
    {
        $body = '<section class="card"><h2>最近操作</h2><div class="table-wrap" role="region" aria-label="操作记录" tabindex="0"><table><thead><tr><th scope="col">时间</th>' .
            '<th scope="col">管理员</th><th scope="col">操作</th><th scope="col">对象</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $body .= '<tr><td>' . self::e(self::time($row['created_at'])) . '</td><td>' . self::e($row['username'] ?? $row['actor_id']) .
                '</td><td>' . self::e($row['action']) . '</td><td class="mono">' . self::e($row['subject']) . '</td></tr>';
        }
        if (!$rows) { $body .= '<tr><td class="empty-cell" colspan="4">暂无记录。</td></tr>'; }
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
            'proxy_dependencies_missing' => '启用代理需要 PHP DOM 和 cURL 扩展。',
            'invalid_settings' => '配置无效，请检查字段、地址及密钥。', 'app_exists' => '业务 ID 已存在。',
            'key_exists' => '密钥编号已存在。', 'app_not_found' => '业务不存在。', 'order_not_queryable' => '订单尚未发起上游支付，无法查单。',
            'query_not_configured' => '该订单的上游未配置查单地址。', 'upstream_query_failed' => '上游查单或金额核对失败，订单未被强制修改。',
            'event_not_dead' => '通知不处于可重投的失败状态。', 'password_mismatch' => '两次新密码不一致。',
            'invalid_password' => '密码须为 12 至 72 字节。', 'route_not_found' => '页面不存在。',
            'invalid_statement' => '账单或日期无效。请检查商户号、CSV 格式和文件大小。',
            'invalid_filter' => '查询范围无效。统计最多查询 90 天，结束日期不能晚于今天。',
            'report_not_found' => '对账报告或差异记录不存在。'];
        $body = '<section class="card narrow"><p role="alert" class="alert">' . self::e($messages[$code] ?? '请求未完成，请检查输入或稍后重试。') .
            '</p><p><a href="' . ($session ? '/admin/orders' : '/admin/login') . '">返回管理入口</a></p></section>';
        return self::layout('操作未完成', $body, $session);
    }
}
