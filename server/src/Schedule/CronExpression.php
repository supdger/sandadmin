<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Schedule;

/**
 * 标准五段 cron（分 时 日 月 周），秒固定为 0。
 * 支持 *、列表、区间、步进、JAN-DEC 与 SUN-SAT；周 0/7 都是周日。
 * 日和周同时受限时按标准 cron 语义取 OR，否则取 AND；
 * 与 vixie cron 一致，星号开头的步进段也算未受限通配。
 */
final readonly class CronExpression
{
    /** @var array<int, true> */
    private array $minutes;

    /** @var array<int, true> */
    private array $hours;

    /** @var array<int, true> */
    private array $monthDays;

    /** @var array<int, true> */
    private array $months;

    /** @var array<int, true> */
    private array $weekDays;

    /**
     * @param array<int, true> $minutes
     * @param array<int, true> $hours
     * @param array<int, true> $monthDays
     * @param array<int, true> $months
     * @param array<int, true> $weekDays
     */
    private function __construct(
        array $minutes,
        array $hours,
        array $monthDays,
        array $months,
        array $weekDays,
        private bool $monthDayWildcard,
        private bool $weekDayWildcard,
    ) {
        $this->minutes = $minutes;
        $this->hours = $hours;
        $this->monthDays = $monthDays;
        $this->months = $months;
        $this->weekDays = $weekDays;
    }

    public static function parse(string $expression): self
    {
        $expression = trim($expression);
        if ($expression === '') {
            throw new InvalidScheduleException('cron 表达式不能为空');
        }
        $fields = preg_split('/\s+/', $expression);
        if (!is_array($fields) || count($fields) !== 5) {
            throw new InvalidScheduleException('cron 表达式必须是五段');
        }

        return new self(
            self::field($fields[0], 0, 59, '分钟'),
            self::field($fields[1], 0, 23, '小时'),
            self::field($fields[2], 1, 31, '日期'),
            self::field($fields[3], 1, 12, '月份', self::monthNames()),
            self::field($fields[4], 0, 7, '星期', self::weekNames(), true),
            str_starts_with($fields[2], '*'),
            str_starts_with($fields[4], '*'),
        );
    }

    /** 返回严格晚于 $from 的下一个整分钟触发时间；最多向前找十年。 */
    public function nextAfter(\DateTimeImmutable $from): \DateTimeImmutable
    {
        $utc = $from->setTimezone(new \DateTimeZone('UTC'));
        $cursor = $utc->setTime((int) $utc->format('H'), (int) $utc->format('i'), 0);
        $cursor = self::move($cursor, '+1 minute');

        for ($guard = 0; $guard < 5000; $guard++) {
            if (!isset($this->months[(int) $cursor->format('n')])) {
                $cursor = self::move($cursor->setDate((int) $cursor->format('Y'), (int) $cursor->format('n'), 1)->setTime(0, 0), '+1 month');
                continue;
            }
            if (!$this->dayMatches($cursor)) {
                $cursor = self::move($cursor->setTime(0, 0), '+1 day');
                continue;
            }
            $hour = (int) $cursor->format('G');
            if (!isset($this->hours[$hour])) {
                $nextHour = $this->nextValue($this->hours, $hour);
                if ($nextHour === null) {
                    $cursor = self::move($cursor->setTime(0, 0), '+1 day');
                } else {
                    $cursor = $cursor->setTime($nextHour, 0);
                }
                continue;
            }
            $minute = (int) $cursor->format('i');
            if (!isset($this->minutes[$minute])) {
                $nextMinute = $this->nextValue($this->minutes, $minute);
                if ($nextMinute === null) {
                    $cursor = self::move($cursor->setTime($hour, 0), '+1 hour');
                } else {
                    $cursor = $cursor->setTime($hour, $nextMinute);
                }
                continue;
            }

            return $cursor;
        }

        throw new InvalidScheduleException('cron 表达式十年内没有可触发时间');
    }

    public function matches(\DateTimeImmutable $time): bool
    {
        $time = $time->setTimezone(new \DateTimeZone('UTC'));

        return isset($this->minutes[(int) $time->format('i')])
            && isset($this->hours[(int) $time->format('G')])
            && isset($this->months[(int) $time->format('n')])
            && $this->dayMatches($time);
    }

    /** 按展开后的取值集合比较，而不是按 cron 文本比较：0/7、列表与等价步进写法算同一触发定义。 */
    public function matchesTimeDefinition(self $other): bool
    {
        return $this->minutes == $other->minutes
            && $this->hours == $other->hours
            && $this->monthDays == $other->monthDays
            && $this->months == $other->months
            && $this->weekDays == $other->weekDays
            && $this->monthDayWildcard === $other->monthDayWildcard
            && $this->weekDayWildcard === $other->weekDayWildcard;
    }

    private function dayMatches(\DateTimeImmutable $time): bool
    {
        $monthDay = isset($this->monthDays[(int) $time->format('j')]);
        $weekDayValue = (int) $time->format('w');
        $weekDay = isset($this->weekDays[$weekDayValue]);
        if (!$this->monthDayWildcard && !$this->weekDayWildcard) {
            return $monthDay || $weekDay;
        }

        return $monthDay && $weekDay;
    }

    /**
     * @param array<int, true> $values
     */
    private function nextValue(array $values, int $after): ?int
    {
        $keys = array_keys($values);
        sort($keys);
        foreach ($keys as $value) {
            if ($value > $after) {
                return $value;
            }
        }

        return null;
    }

    /**
     * @param array<string, int> $names
     * @return array<int, true>
     */
    private static function field(string $input, int $min, int $max, string $label, array $names = [], bool $foldSunday = false): array
    {
        if ($input === '') {
            throw new InvalidScheduleException($label . '段不能为空');
        }
        $out = [];
        foreach (explode(',', $input) as $piece) {
            if ($piece === '') {
                throw new InvalidScheduleException($label . '段含空列表项');
            }
            foreach (self::piece($piece, $min, $max, $label, $names, $foldSunday) as $value) {
                if ($foldSunday && $value === 7) {
                    $value = 0;
                }
                $out[$value] = true;
            }
        }
        if ($out === []) {
            throw new InvalidScheduleException($label . '段没有有效取值');
        }

        return $out;
    }

    /**
     * @param array<string, int> $names
     * @return list<int>
     */
    private static function piece(string $piece, int $min, int $max, string $label, array $names, bool $foldSunday): array
    {
        $parts = explode('/', $piece);
        if (count($parts) > 2) {
            throw new InvalidScheduleException($label . '段步进格式不正确');
        }
        $range = $parts[0];
        $step = 1;
        if (isset($parts[1])) {
            if (preg_match('/^[1-9][0-9]*$/', $parts[1]) !== 1) {
                throw new InvalidScheduleException($label . '段步进必须是正整数');
            }
            $step = (int) $parts[1];
        }

        if ($range === '*') {
            $start = $min;
            $end = $max;
        } elseif (str_contains($range, '-')) {
            $bounds = explode('-', $range);
            if (count($bounds) !== 2) {
                throw new InvalidScheduleException($label . '段区间格式不正确');
            }
            $start = self::value($bounds[0], $label, $names);
            $end = self::value($bounds[1], $label, $names);
            if ($foldSunday && $end === 7) {
                $end = 7;
            }
            if ($start < $min || $start > $max || $end < $min || $end > $max || $start > $end) {
                throw new InvalidScheduleException($label . '段区间超出范围');
            }
        } else {
            $start = self::value($range, $label, $names);
            if ($start < $min || $start > $max) {
                throw new InvalidScheduleException($label . '段取值超出范围');
            }
            $end = isset($parts[1]) ? $max : $start;
        }

        $values = [];
        for ($value = $start; $value <= $end; $value += $step) {
            $values[] = $value;
        }

        return $values;
    }

    private static function move(\DateTimeImmutable $time, string $specifier): \DateTimeImmutable
    {
        return $time->modify($specifier);
    }

    /** @param array<string, int> $names */
    private static function value(string $input, string $label, array $names): int
    {
        $upper = strtoupper($input);
        if (isset($names[$upper])) {
            return $names[$upper];
        }
        if (preg_match('/^[0-9]+$/', $input) !== 1) {
            throw new InvalidScheduleException($label . '段取值不正确');
        }

        return (int) $input;
    }

    /** @return array<string, int> */
    private static function monthNames(): array
    {
        return ['JAN' => 1, 'FEB' => 2, 'MAR' => 3, 'APR' => 4, 'MAY' => 5, 'JUN' => 6, 'JUL' => 7, 'AUG' => 8, 'SEP' => 9, 'OCT' => 10, 'NOV' => 11, 'DEC' => 12];
    }

    /** @return array<string, int> */
    private static function weekNames(): array
    {
        return ['SUN' => 0, 'MON' => 1, 'TUE' => 2, 'WED' => 3, 'THU' => 4, 'FRI' => 5, 'SAT' => 6];
    }

}
