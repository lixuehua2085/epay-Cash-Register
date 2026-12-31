<?php
declare(strict_types=1);
namespace Cashier;

final class ReportDate
{
    public static function day(string $date): \DateTimeImmutable
    {
        if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $date)) {
            throw new \InvalidArgumentException('Invalid report date');
        }
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone('Asia/Shanghai'));
        if (!$day || $day->format('Y-m-d') !== $date) {
            throw new \InvalidArgumentException('Invalid report date');
        }
        return $day;
    }

    public static function completed(string $date): \DateTimeImmutable
    {
        $day = self::day($date);
        if ($day >= self::today()) { throw new \InvalidArgumentException('A completed day is required'); }
        return $day;
    }

    public static function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('today', new \DateTimeZone('Asia/Shanghai'));
    }

    public static function bounds(string $date): array
    {
        $day = self::day($date);
        return [$day->getTimestamp(), $day->modify('+1 day')->getTimestamp()];
    }
}
