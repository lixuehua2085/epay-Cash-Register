<?php
declare(strict_types=1);
namespace Cashier;

final class Url
{
    public static function parts(string $url, bool $localHttp = false): array
    {
        if (strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f]/', $url)) {
            throw new \InvalidArgumentException('Invalid URL');
        }
        $p = parse_url($url);
        if ($p === false || !isset($p['scheme'], $p['host']) ||
            isset($p['user']) || isset($p['pass']) || isset($p['fragment'])) {
            throw new \InvalidArgumentException('Invalid URL');
        }
        $host = strtolower($p['host']);
        $isLocal = in_array($host, ['localhost', '127.0.0.1'], true);
        if (strtolower($p['scheme']) !== 'https' &&
            !($localHttp && $isLocal && strtolower($p['scheme']) === 'http')) {
            throw new \InvalidArgumentException('HTTPS required');
        }
        if (!preg_match('/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/D', $host) ||
            str_contains($host, '..') || (isset($p['port']) && $p['port'] < 1)) {
            throw new \InvalidArgumentException('Invalid host');
        }
        $p['host'] = $host;
        return $p;
    }

    public static function addQuery(string $url, array $params): string
    {
        return $url . (str_contains($url, '?') ? '&' : '?') .
            http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }
}
