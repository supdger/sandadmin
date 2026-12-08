<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Task;

/**
 * 任务 payload 的队列内部保留元数据。现有 Step 2 表结构没有
 * available/dead-letter 专用列；在候选迁移落地前，本类把两份时间戳
 * 藏在 `__queue` 保留键内，读写路径统一剥除，业务 handler 不可见。
 */
final class TaskPayloadMeta
{
    public const KEY = '__queue';

    private const TIME_FORMAT = 'Y-m-d\TH:i:s\Z';

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function strip(array $payload): array
    {
        unset($payload[self::KEY]);

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function write(
        array $payload,
        ?\DateTimeImmutable $availableTime,
        ?\DateTimeImmutable $deadLetterTime,
    ): array {
        $payload = self::strip($payload);
        $meta = [];
        if ($availableTime !== null) {
            $meta['available_time'] = self::format($availableTime);
        }
        if ($deadLetterTime !== null) {
            $meta['dead_letter_time'] = self::format($deadLetterTime);
        }
        if ($meta !== []) {
            $payload[self::KEY] = $meta;
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function availableTime(array $payload): ?\DateTimeImmutable
    {
        return self::time($payload, 'available_time');
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function deadLetterTime(array $payload): ?\DateTimeImmutable
    {
        return self::time($payload, 'dead_letter_time');
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function time(array $payload, string $key): ?\DateTimeImmutable
    {
        $meta = $payload[self::KEY] ?? null;
        if (!is_array($meta)) {
            return null;
        }
        $value = $meta[$key] ?? null;
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $value) !== 1) {
            return null;
        }
        $time = \DateTimeImmutable::createFromFormat(self::TIME_FORMAT, $value, new \DateTimeZone('UTC'));

        return $time instanceof \DateTimeImmutable ? $time : null;
    }

    private static function format(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME_FORMAT);
    }
}
