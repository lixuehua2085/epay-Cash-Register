<?php
declare(strict_types=1);
namespace Cashier;

final class NetworkPolicy
{
    private static function inRange(string $ip, string $network, int $bits): bool
    {
        $a = ip2long($ip);
        $b = ip2long($network);
        if ($a === false || $b === false) {
            return false;
        }
        $mask = (0xffffffff << (32 - $bits)) & 0xffffffff;
        return ($a & $mask) === ($b & $mask);
    }

    public static function isPrivate(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false &&
            (self::inRange($ip, '10.0.0.0', 8) ||
             self::inRange($ip, '172.16.0.0', 12) ||
             self::inRange($ip, '192.168.0.0', 16));
    }

    public static function allowed(string $ip, array $privateIps): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }
        if (self::isPrivate($ip)) {
            return in_array($ip, $privateIps, true);
        }
        foreach ([['0.0.0.0',8], ['100.64.0.0',10], ['127.0.0.0',8],
            ['169.254.0.0',16], ['192.0.0.0',24], ['192.0.2.0',24],
            ['192.88.99.0',24], ['198.18.0.0',15], ['198.51.100.0',24],
            ['203.0.113.0',24], ['224.0.0.0',4], ['240.0.0.0',4]] as [$net, $bits]) {
            if (self::inRange($ip, $net, $bits)) {
                return false;
            }
        }
        return filter_var($ip, FILTER_VALIDATE_IP,
            FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    public static function resolve(string $host, array $privateIps): string
    {
        $ips = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            ? [$host] : @gethostbynamel($host);
        if ($ips === false || $ips === []) {
            throw new \RuntimeException('Webhook DNS resolution failed');
        }
        foreach ($ips as $ip) {
            if (!self::allowed($ip, $privateIps)) {
                throw new \RuntimeException('Webhook destination is not permitted');
            }
        }
        return $ips[0];
    }
}
