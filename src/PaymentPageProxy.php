<?php
declare(strict_types=1);
namespace Cashier;

// An opt-in, read-only presentation of a configured EPay payment page.
final class PaymentPageProxy
{
    private const PAGE_LIMIT = 1048576;
    private const IMAGE_LIMIT = 262144;
    private const TAGS = [
        'div', 'span', 'p', 'br', 'hr', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'section', 'article', 'header', 'footer', 'main', 'small', 'strong', 'b', 'i', 'em',
        'u', 's', 'pre', 'code', 'blockquote', 'ul', 'ol', 'li', 'table', 'thead', 'tbody',
        'tfoot', 'tr', 'td', 'th', 'caption', 'figure', 'figcaption', 'img', 'style',
    ];
    private const DROP = [
        'script', 'iframe', 'frame', 'frameset', 'object', 'embed', 'svg', 'math', 'form',
        'input', 'textarea', 'select', 'button', 'link', 'meta', 'base', 'video', 'audio',
        'source', 'canvas', 'noscript', 'template', 'applet',
    ];
    private const ATTRS = ['class', 'id', 'style', 'title', 'lang', 'dir', 'alt',
        'width', 'height', 'colspan', 'rowspan'];
    private ?\Closure $transport;
    private int $nodes = 0;
    private int $images = 0;
    private int $styles = 0;
    private float $deadline = 0;

    public function __construct(?callable $transport = null)
    {
        $this->transport = $transport === null ? null : \Closure::fromCallable($transport);
    }

    // Only fixed categories and numeric codes may leave the proxy's exception boundary.
    public static function failureCode(\Throwable $error): string
    {
        $message = $error->getMessage();
        if (preg_match('/^Payment page HTTP status ([1-5][0-9]{2})$/D', $message, $m)) {
            return 'http_' . $m[1];
        }
        if (preg_match('/^Payment page request failed \\(curl=([0-9]{1,3})\\)$/D', $message, $m)) {
            return 'curl_' . $m[1];
        }
        return match ($message) {
            'Cross-origin payment page resource' => 'cross_origin',
            'Interactive payment pages require the provider page',
            'Payment page has no static content' => 'interactive_page',
            'Payment page request timed out' => 'timeout',
            'Webhook DNS resolution failed', 'Webhook destination is not permitted' => 'destination',
            'Unsupported payment page response' => 'unsupported_response',
            'Unsupported payment page redirect' => 'redirect',
            'Payment page image failed', 'Invalid payment page image',
            'Unsupported payment page image', 'Invalid payment page stylesheet' => 'resource',
            default => 'unexpected',
        };
    }

    public static function validateSettings(array $provider): void
    {
        QrPayment::validateSettings($provider);
        if (array_key_exists('page_proxy_enabled', $provider) && !is_bool($provider['page_proxy_enabled'])) {
            throw new \InvalidArgumentException('Invalid payment page proxy setting');
        }
        $rules = array_key_exists('page_proxy_replacements', $provider) ? $provider['page_proxy_replacements'] : [];
        if (!is_array($rules) || !array_is_list($rules) || count($rules) > 8) {
            throw new \InvalidArgumentException('Invalid payment page replacements');
        }
        foreach ($rules as $rule) {
            if (!is_array($rule) || count($rule) !== 2 ||
                !isset($rule['find'], $rule['replace']) ||
                !is_string($rule['find']) || !is_string($rule['replace']) ||
                $rule['find'] === '' || strlen($rule['find']) > 512 || strlen($rule['replace']) > 512 ||
                preg_match('//u', $rule['find']) !== 1 || preg_match('//u', $rule['replace']) !== 1) {
                throw new \InvalidArgumentException('Invalid payment page replacement');
            }
        }
    }

    public function render(array $form, array $provider): Response
    {
        self::validateSettings($provider);
        if (($provider['page_proxy_enabled'] ?? false) !== true || !class_exists(\DOMDocument::class)) {
            throw new \RuntimeException('Payment page proxy is unavailable');
        }
        $origin = Url::parts($form['action']);
        $url = $form['action'];
        $method = 'POST';
        $fields = $form['fields'];
        $this->deadline = microtime(true) + 12;
        $this->nodes = 0;
        $this->images = 0;
        $this->styles = 0;
        for ($redirects = 0; ; $redirects++) {
            $result = $this->request($method, $url, $fields, self::PAGE_LIMIT, 8000);
            if (!in_array($result['status'], [301, 302, 303], true)) {
                break;
            }
            if ($redirects >= 2 || !is_string($result['location'] ?? null)) {
                throw new \RuntimeException('Unsupported payment page redirect');
            }
            $url = self::sameOriginUrl($url, $result['location'], $origin);
            $method = 'GET';
            $fields = null;
        }
        $type = strtolower(trim(explode(';', $result['type'] ?? '')[0]));
        if ($result['status'] !== 200) {
            throw new \RuntimeException('Payment page HTTP status ' . (int)$result['status']);
        }
        if (!in_array($type, ['text/html', 'application/xhtml+xml'], true)) {
            throw new \RuntimeException('Unsupported payment page response');
        }
        $html = $result['body'];
        if (strlen($html) > self::PAGE_LIMIT) {
            throw new \RuntimeException('Payment page is too large');
        }
        if (preg_match('/charset\s*=\s*["\x27]?\s*(gbk|gb2312|gb18030|big5)\b/i', $result['type'] ?? '', $m)) {
            if (!function_exists('iconv') || ($html = @iconv($m[1], 'UTF-8', $html)) === false) {
                throw new \RuntimeException('Unsupported payment page encoding');
            }
        }
        if (preg_match('//u', $html) !== 1) {
            throw new \RuntimeException('Invalid payment page encoding');
        }
        foreach (($provider['page_proxy_replacements'] ?? []) as $rule) {
            $count = substr_count($html, $rule['find']);
            if (strlen($html) + $count * (strlen($rule['replace']) - strlen($rule['find'])) > self::PAGE_LIMIT) {
                throw new \RuntimeException('Payment page replacement is too large');
            }
            $html = str_replace($rule['find'], $rule['replace'], $html);
        }
        $body = $this->document($html, $url, $origin);
        return new Response(200, $body, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Content-Security-Policy' => "sandbox; default-src 'none'; img-src data:; style-src 'unsafe-inline'; " .
                "script-src 'none'; connect-src 'none'; form-action 'none'; base-uri 'none'; frame-ancestors 'none'",
        ]);
    }

    private static function sameOriginUrl(string $base, string $reference, array $origin): string
    {
        $reference = explode('#', trim($reference), 2)[0];
        if ($reference === '' || strlen($reference) > 2048 || str_contains($reference, '\\') ||
            preg_match('/[\x00-\x20\x7f]/', $reference)) {
            throw new \RuntimeException('Invalid payment page resource');
        }
        $baseParts = Url::parts($base);
        $authority = 'https://' . $baseParts['host'] . (isset($baseParts['port']) ? ':' . $baseParts['port'] : '');
        if (str_starts_with($reference, '//')) {
            $url = 'https:' . $reference;
        } elseif (preg_match('~^[a-z][a-z0-9+.-]*:~i', $reference)) {
            $url = $reference;
        } elseif (str_starts_with($reference, '/')) {
            $url = $authority . $reference;
        } elseif (str_starts_with($reference, '?')) {
            $url = $authority . ($baseParts['path'] ?? '/') . $reference;
        } else {
            $path = $baseParts['path'] ?? '/';
            $url = $authority . rtrim(dirname($path), '/') . '/' . $reference;
        }
        $parts = Url::parts($url);
        if ($parts['host'] !== $origin['host'] || ($parts['port'] ?? 443) !== ($origin['port'] ?? 443)) {
            throw new \RuntimeException('Cross-origin payment page resource');
        }
        return $url;
    }

    private function request(string $method, string $url, ?array $fields, int $limit, int $timeout): array
    {
        $remaining = (int)(($this->deadline - microtime(true)) * 1000);
        if ($remaining <= 0) {
            throw new \RuntimeException('Payment page request timed out');
        }
        $timeout = min($timeout, $remaining);
        if ($this->transport !== null) {
            return ($this->transport)($method, $url, $fields, $limit, $timeout);
        }
        if (!extension_loaded('curl')) {
            throw new \RuntimeException('cURL is required');
        }
        $parts = Url::parts($url);
        $ip = NetworkPolicy::resolve($parts['host'], []);
        $ch = curl_init($url);
        $body = '';
        $location = null;
        $options = [
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT_MS => min(4000, $timeout), CURLOPT_TIMEOUT_MS => $timeout,
            CURLOPT_PROXY => '', CURLOPT_USERAGENT => 'PayGateway/1.0',
            CURLOPT_RESOLVE => [$parts['host'] . ':' . ($parts['port'] ?? 443) . ':' . $ip],
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$location): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $location = null;
                } elseif (stripos($line, 'Location:') === 0) {
                    $location = trim(substr($line, 9));
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, $limit): int {
                if (strlen($body) + strlen($chunk) > $limit) { return 0; }
                $body .= $chunk;
                return strlen($chunk);
            },
        ];
        if ($method === 'POST') {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
            $options[CURLOPT_HTTPHEADER] = ['Content-Type: application/x-www-form-urlencoded'];
        }
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $options[CURLOPT_PROTOCOLS_STR] = 'https';
        } else {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
        }
        curl_setopt_array($ch, $options);
        $ok = curl_exec($ch);
        $errno = curl_errno($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $type = curl_getinfo($ch, CURLINFO_CONTENT_TYPE) ?: '';
        curl_close($ch);
        if ($ok === false) {
            throw new \RuntimeException('Payment page request failed (curl=' . $errno . ')');
        }
        return compact('status', 'type', 'body', 'location');
    }

    private function document(string $html, string $url, array $origin): string
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $source = new \DOMDocument();
            if (!$source->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new \RuntimeException('Invalid payment page');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        // Forms and credential inputs require the provider's normal browser flow.
        if ($source->getElementsByTagName('form')->length ||
            $source->getElementsByTagName('input')->length || $source->getElementsByTagName('textarea')->length ||
            $source->getElementsByTagName('select')->length || $source->getElementsByTagName('canvas')->length) {
            throw new \RuntimeException('Interactive payment pages require the provider page');
        }
        $out = new \DOMDocument('1.0', 'UTF-8');
        $out->appendChild($out->createElement('html'));
        $head = $out->documentElement->appendChild($out->createElement('head'));
        $meta = $head->appendChild($out->createElement('meta'));
        $meta->setAttribute('charset', 'utf-8');
        $meta = $head->appendChild($out->createElement('meta'));
        $meta->setAttribute('name', 'viewport');
        $meta->setAttribute('content', 'width=device-width, initial-scale=1');
        $head->appendChild($out->createElement('title', '支付页面'));
        $sourceHead = $source->getElementsByTagName('head')->item(0);
        if ($sourceHead !== null) {
            foreach ($sourceHead->childNodes as $node) {
                if (!$node instanceof \DOMElement) { continue; }
                if (strtolower($node->tagName) === 'style') {
                    $this->copyNode($node, $head, $out, $url, $origin, 0);
                } elseif (strtolower($node->tagName) === 'link' &&
                    strtolower(trim($node->getAttribute('rel'))) === 'stylesheet') {
                    $this->stylesheet($node, $head, $out, $url, $origin);
                }
            }
        }
        $body = $out->documentElement->appendChild($out->createElement('body'));
        $sourceBody = $source->getElementsByTagName('body')->item(0);
        if ($sourceBody === null) {
            throw new \RuntimeException('Missing payment page body');
        }
        $this->copyAttributes($sourceBody, $body);
        foreach ($sourceBody->childNodes as $node) {
            $this->copyNode($node, $body, $out, $url, $origin, 0);
        }
        if ($this->images === 0 && (trim($body->textContent) === '' ||
            $source->getElementsByTagName('script')->length || $source->getElementsByTagName('svg')->length ||
            $source->getElementsByTagName('a')->length)) {
            throw new \RuntimeException('Payment page has no static content');
        }
        return '<!doctype html>' . $out->saveHTML();
    }

    private function copyAttributes(\DOMElement $source, \DOMElement $dest): void
    {
        foreach ($source->attributes as $attr) {
            $name = strtolower($attr->name);
            if (in_array($name, self::ATTRS, true) && strlen($attr->value) <= 4096) {
                $dest->setAttribute($name, $attr->value);
            }
        }
    }

    private function copyNode(\DOMNode $node, \DOMNode $parent, \DOMDocument $out, string $url,
        array $origin, int $depth): void
    {
        if (++$this->nodes > 10000 || $depth > 100) {
            throw new \RuntimeException('Payment page is too complex');
        }
        if ($node instanceof \DOMText) {
            $parent->appendChild($out->createTextNode($node->nodeValue));
            return;
        }
        if (!$node instanceof \DOMElement) { return; }
        $tag = strtolower($node->tagName);
        if (in_array($tag, self::DROP, true)) { return; }
        if ($tag === 'style' && stripos($node->textContent, '</style') !== false) {
            throw new \RuntimeException('Invalid payment page stylesheet');
        }
        $target = $parent;
        if ($tag === 'a') { $tag = 'span'; }
        if (in_array($tag, self::TAGS, true)) {
            $target = $out->createElement($tag);
            $this->copyAttributes($node, $target);
            if ($tag === 'img') {
                if (++$this->images > 4) { throw new \RuntimeException('Too many payment page images'); }
                $target->setAttribute('src', $this->image($node->getAttribute('src'), $url, $origin));
            }
            $parent->appendChild($target);
        }
        foreach ($node->childNodes as $child) {
            $this->copyNode($child, $target, $out, $url, $origin, $depth + 1);
        }
    }

    private function stylesheet(\DOMElement $link, \DOMNode $head, \DOMDocument $out, string $url, array $origin): void
    {
        if (++$this->styles > 3) { throw new \RuntimeException('Too many payment page stylesheets'); }
        $cssUrl = self::sameOriginUrl($url, $link->getAttribute('href'), $origin);
        $result = $this->request('GET', $cssUrl, null, 131072, 3000);
        $type = strtolower(trim(explode(';', $result['type'] ?? '')[0]));
        $css = $result['body'] ?? '';
        if ($result['status'] !== 200 || $type !== 'text/css' || strlen($css) > 131072 ||
            preg_match('//u', $css) !== 1 || str_contains($css, '<') || str_contains($css, "\0")) {
            throw new \RuntimeException('Invalid payment page stylesheet');
        }
        $style = $out->createElement('style');
        $media = strtolower(trim($link->getAttribute('media')));
        if (in_array($media, ['screen', 'print', 'all'], true)) { $style->setAttribute('media', $media); }
        $style->appendChild($out->createTextNode($css));
        $head->appendChild($style);
    }

    private function image(string $src, string $url, array $origin): string
    {
        if (preg_match('~^data:image/(png|jpeg|gif|webp);base64,([a-z0-9+/=]+)$~iD', $src, $m)) {
            if (strlen($m[2]) > (int)(self::IMAGE_LIMIT * 4 / 3) + 4) {
                throw new \RuntimeException('Payment page image is too large');
            }
            $data = base64_decode($m[2], true);
        } else {
            $imageUrl = self::sameOriginUrl($url, $src, $origin);
            $result = $this->request('GET', $imageUrl, null, self::IMAGE_LIMIT, 3000);
            if ($result['status'] !== 200) { throw new \RuntimeException('Payment page image failed'); }
            $data = $result['body'];
        }
        if (!is_string($data) || strlen($data) > self::IMAGE_LIMIT ||
            ($size = @getimagesizefromstring($data)) === false || $size[0] < 1 || $size[1] < 1 ||
            $size[0] > 4096 || $size[1] > 4096 || $size[0] * $size[1] > 12000000) {
            throw new \RuntimeException('Invalid payment page image');
        }
        $mime = [IMAGETYPE_PNG => 'image/png', IMAGETYPE_JPEG => 'image/jpeg',
            IMAGETYPE_GIF => 'image/gif', IMAGETYPE_WEBP => 'image/webp'][$size[2]] ?? null;
        if ($mime === null) { throw new \RuntimeException('Unsupported payment page image'); }
        return 'data:' . $mime . ';base64,' . base64_encode($data);
    }
}
