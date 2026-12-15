<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Schedule;

use Sandadmin\Domain\Plugin\InvalidExtensionException;
use Sandadmin\Domain\Plugin\ScheduleDefinition;
use Sandadmin\Domain\Plugin\ScheduleNextRun;

/**
 * 调度时间契约。兼容清单已有的 freq/interval/time/weekday/monthday，
 * 同时支持扩展形状 {freq:'cron', cron:'...'} 与单次 {freq:'once', once_at:'...'}。
 * misfire 是调度器行为，不参与清单旧形状校验。
 */
final readonly class ScheduleSpec
{
    private function __construct(
        private ?CronExpression $cron,
        private ?\DateTimeImmutable $onceAt,
        private ?ScheduleDefinition $legacy,
        public MisfirePolicy $misfire,
    ) {
    }

    /** @param array<array-key, mixed> $data */
    public static function fromArray(array $data): self
    {
        $rawMisfire = $data['misfire'] ?? MisfirePolicy::FireOnce->value;
        $misfire = MisfirePolicy::parse($rawMisfire);
        $freq = $data['freq'] ?? null;
        if ($freq === 'cron') {
            $cron = $data['cron'] ?? null;
            if (!is_string($cron)) {
                throw new InvalidScheduleException('cron 调度缺少表达式');
            }
            self::assertOnly($data, ['freq', 'cron', 'misfire']);

            return new self(CronExpression::parse($cron), null, null, $misfire);
        }
        if ($freq === 'once') {
            $onceAt = $data['once_at'] ?? null;
            if (!is_string($onceAt)) {
                throw new InvalidScheduleException('单次延时调度缺少 once_at');
            }
            self::assertOnly($data, ['freq', 'once_at', 'misfire']);
            try {
                $time = new \DateTimeImmutable($onceAt);
            } catch (\Exception $exception) {
                throw new InvalidScheduleException('单次延时调度时间不正确', 0, $exception);
            }

            return new self(null, self::wholeSecond($time), null, $misfire);
        }

        $legacyInput = $data;
        unset($legacyInput['misfire']);
        try {
            $legacy = ScheduleDefinition::fromArray($legacyInput);
        } catch (InvalidExtensionException $exception) {
            throw new InvalidScheduleException('调度时间结构不正确: ' . $exception->getMessage(), 0, $exception);
        }

        return new self(null, null, $legacy, $misfire);
    }

    public static function cron(string $expression, MisfirePolicy $misfire = MisfirePolicy::FireOnce): self
    {
        return new self(CronExpression::parse($expression), null, null, $misfire);
    }

    public static function once(\DateTimeImmutable $time, MisfirePolicy $misfire = MisfirePolicy::FireOnce): self
    {
        return new self(null, self::wholeSecond($time), null, $misfire);
    }

    /**
     * 全链路存储精度都是秒（datetime/timestamptz(0) 与 formatTime），
     * 入口统一截掉小数秒：否则触发时间写库截回整秒后，原始小数时间戳
     * 仍算“更晚的一次”，单次任务会在同一分钟被反复执行。
     */
    private static function wholeSecond(\DateTimeImmutable $time): \DateTimeImmutable
    {
        $utc = $time->setTimezone(new \DateTimeZone('UTC'));

        return $utc->setTime(
            (int) $utc->format('H'),
            (int) $utc->format('i'),
            (int) $utc->format('s'),
        );
    }

    /** 严格晚于 $from 的下一次触发；单次任务过期后返回 null。 */
    public function nextAfter(\DateTimeImmutable $from): ?\DateTimeImmutable
    {
        if ($this->cron instanceof CronExpression) {
            return $this->cron->nextAfter($from);
        }
        if ($this->onceAt instanceof \DateTimeImmutable) {
            return $this->onceAt > $from ? $this->onceAt : null;
        }
        if ($this->legacy instanceof ScheduleDefinition) {
            return ScheduleNextRun::next($this->legacy, $from);
        }

        throw new InvalidScheduleException('调度时间结构不完整');
    }

    /**
     * 只比较触发时间定义，不比较 misfire：漏触发策略不改变下一次例行触发点，
     * 重复保存同一时间定义时不能因此把 pending occurrence 顺延。
     */
    public function matchesTimeDefinition(self $other): bool
    {
        if ($this->cron instanceof CronExpression || $other->cron instanceof CronExpression) {
            return $this->cron instanceof CronExpression
                && $other->cron instanceof CronExpression
                && $this->cron->matchesTimeDefinition($other->cron);
        }
        if ($this->onceAt instanceof \DateTimeImmutable || $other->onceAt instanceof \DateTimeImmutable) {
            return $this->onceAt instanceof \DateTimeImmutable
                && $other->onceAt instanceof \DateTimeImmutable
                && $this->onceAt->getTimestamp() === $other->onceAt->getTimestamp();
        }
        if ($this->legacy instanceof ScheduleDefinition && $other->legacy instanceof ScheduleDefinition) {
            return $this->legacy->freq === $other->legacy->freq
                && $this->legacy->interval === $other->legacy->interval
                && $this->legacy->time === $other->legacy->time
                && $this->legacy->weekday === $other->legacy->weekday
                && $this->legacy->monthday === $other->legacy->monthday;
        }

        return false;
    }

    public function isOnce(): bool
    {
        return $this->onceAt instanceof \DateTimeImmutable;
    }

    /** 单次任务的唯一触发时间；非单次调度返回 null。 */
    public function onceTime(): ?\DateTimeImmutable
    {
        return $this->onceAt;
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<string> $allowed
     */
    private static function assertOnly(array $data, array $allowed): void
    {
        foreach ($data as $key => $_) {
            if (!is_string($key) || !in_array($key, $allowed, true)) {
                throw new InvalidScheduleException('调度时间结构含未知字段');
            }
        }
    }
}
