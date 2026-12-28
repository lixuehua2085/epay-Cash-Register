<?php
declare(strict_types=1);
namespace Cashier;

final class Money
{
    public const MAX_MINOR = 1000000000;

    public static function decimal(int $minor): string
    {
        return intdiv($minor, 100) . '.' . str_pad((string)($minor % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function parse(string $value): int
    {
        if (!preg_match('/^(0|[1-9][0-9]{0,8})(?:\.([0-9]{1,2}))?$/D', $value, $m)) {
            throw new HttpError(400, 'invalid_amount');
        }
        $minor = (int)$m[1] * 100 + (int)str_pad($m[2] ?? '', 2, '0');
        if ($minor < 1 || $minor > self::MAX_MINOR) {
            throw new HttpError(400, 'invalid_amount');
        }
        return $minor;
    }
}
