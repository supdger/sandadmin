<?php

declare(strict_types=1);

namespace plugin\sandoa\app\support;

final class BusinessClock
{
    private const TIMEZONE = 'Asia/Shanghai';

    public static function today(): string
    {
        return self::dateOffset(0);
    }

    public static function dateOffset(int $days): string
    {
        $date = new \DateTimeImmutable('now', new \DateTimeZone(self::TIMEZONE));

        return $date->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
    }
}
