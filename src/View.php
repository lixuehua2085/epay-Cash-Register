<?php
declare(strict_types=1);
namespace Cashier;

final class View
{
    public static function escape(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function page(string $title, string $content): string
    {
        return '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">' .
            '<meta name="viewport" content="width=device-width, initial-scale=1">' .
            '<meta name="referrer" content="no-referrer"><title>' . self::escape($title) .
            '</title><link rel="stylesheet" href="/checkout.css"><script src="/submit.js" defer></script>' .
            '</head><body><main class="shell">' . $content . '</main></body></html>';
    }

    public static function checkout(array $order, array $methods, string $csrf): string
    {
        $labels = ['alipay' => '支付宝', 'wxpay' => '微信支付', 'qqpay' => 'QQ 支付', 'bank' => '云闪付'];
        $buttons = '';
        foreach ($methods as $method) {
            if ($order['payment_method'] !== null && $order['payment_method'] !== $method) {
                continue;
            }
            $label = $labels[$method] ?? $method;
            $buttons .= '<button class="method" type="submit" name="method" value="' . self::escape($method) .
                '"><span>' . self::escape($label) . '</span><span aria-hidden="true">→</span></button>';
        }
        return self::page('订单支付', '<section class="card"><p class="eyebrow">PAYMENT / 收银台</p>' .
            '<h1>确认订单</h1><p class="amount"><span>¥</span> ' .
            self::escape(Money::decimal((int)$order['amount_minor'])) . '</p>' .
            '<dl class="details"><div><dt>商品</dt><dd>' . self::escape($order['name']) . '</dd></div>' .
            '<div><dt>业务订单号</dt><dd>' . self::escape($order['merchant_order_no']) . '</dd></div></dl>' .
            '<form method="post"><fieldset><legend>选择支付方式</legend><input type="hidden" name="csrf" value="' .
            self::escape($csrf) . '">' . $buttons . '</fieldset></form>' .
            '<p class="hint">支付方式一旦选定，本订单将使用该方式。支付结果以服务端确认为准。</p></section>');
    }

    public static function providerForm(array $form): string
    {
        $fields = '';
        foreach ($form['fields'] as $key => $value) {
            $fields .= '<input type="hidden" name="' . self::escape($key) . '" value="' .
                self::escape($value) . '">';
        }
        return self::page('前往支付', '<section class="card"><p class="eyebrow">PAYMENT / 收银台</p>' .
            '<h1>前往支付</h1><p class="hint">正在打开上游支付页面。若页面没有跳转，请点击继续。</p>' .
            '<form id="provider-form" method="post" action="' . self::escape($form['action']) . '">' .
            $fields . '<button class="primary" type="submit">继续支付</button></form></section>');
    }

    public static function proxyUnavailable(string $method, string $csrf, string $reason, ?string $action = null): string
    {
        $details = match ($reason) {
            'cross_origin' => '上游使用了跨域页面或资源。',
            'interactive_page' => '上游页面需要脚本或表单，当前实验代理无法展示。',
            'timeout', 'curl_28' => '网关请求上游超时。',
            'destination' => '网关无法连接到允许的上游地址。',
            'unsupported_response', 'redirect', 'resource' => '上游返回的页面或资源暂不受支持。',
            'api_no_qr' => '上游 API 未返回可展示的二维码内容。',
            'api_response' => '上游 API 返回的订单信息无法验证。',
            'api_network', 'api_interrupted', 'api_curl_28' => '网关未能确认上游 API 请求结果。',
            default => str_starts_with($reason, 'api_') ? '上游 API 暂时无法提供支付码。' : '上游页面暂时无法通过代理显示。',
        };
        return self::page('支付页面暂不可用', '<section class="card"><p class="eyebrow">PAYMENT / 收银台</p>' .
            '<h1>支付页面暂不可用</h1><p class="hint">' . self::escape($details) .
            '请先确认订单尚未支付，再选择使用上游原支付页。</p><p class="hint">诊断编号 ' . self::escape($reason) . '</p>' .
            '<form method="post"' . ($action === null ? '' : ' action="' . self::escape($action) . '"') . '>' .
            '<input type="hidden" name="csrf" value="' . self::escape($csrf) . '">' .
            '<input type="hidden" name="method" value="' . self::escape($method) . '">' .
            '<input type="hidden" name="direct" value="1">' .
            '<button class="primary" type="submit">使用上游原支付页</button></form></section>');
    }

    public static function qrPayment(array $order, string $qr): string
    {
        $method = ['alipay' => '支付宝', 'wxpay' => '微信支付', 'qqpay' => 'QQ 支付'][$order['payment_method']]
            ?? $order['payment_method'];
        return self::page('扫码支付', '<section class="card"><p class="eyebrow">PAYMENT / 收银台</p>' .
            '<h1>扫码支付</h1><p class="amount"><span>¥</span> ' .
            self::escape(Money::decimal((int)$order['amount_minor'])) . '</p>' .
            '<p class="hint">请使用' . self::escape($method) . '扫描下方二维码。</p>' .
            '<div class="qr-code" data-payment-qr="' . self::escape($qr) . '">' .
            '<canvas hidden aria-label="支付二维码" role="img"></canvas>' .
            '<p data-qr-error class="hint">二维码需要浏览器启用 JavaScript。</p></div>' .
            '<p class="hint">商品 ' . self::escape($order['name']) . '</p>' .
            '<p class="hint">支付结果以服务端确认通知为准。<a href="">刷新订单状态</a></p></section>' .
            '<script src="/qrcode.js" defer></script><script src="/payment-qr.js" defer></script>');
    }

    public static function demo(array $order, string $csrf, string $action): string
    {
        return self::page('模拟支付', '<section class="card"><p class="eyebrow">DEVELOPMENT / 本地演示</p>' .
            '<h1>模拟上游支付</h1><p class="amount"><span>¥</span> ' .
            self::escape(Money::decimal((int)$order['amount_minor'])) .
            '</p><p class="hint">此页面仅用于开发环境，不会发生真实付款。</p>' .
            '<form method="post" action="' . self::escape($action) . '"><input type="hidden" name="csrf" value="' .
            self::escape($csrf) . '"><button class="primary" type="submit">模拟支付成功</button></form></section>');
    }

    public static function message(string $title, string $message): string
    {
        return self::page($title, '<section class="card"><p class="eyebrow">PAYMENT / 收银台</p><h1>' .
            self::escape($title) . '</h1><p class="hint">' . self::escape($message) . '</p></section>');
    }
}
