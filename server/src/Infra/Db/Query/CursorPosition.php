<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Query;

/** 游标排序位置；numeric_id 保持十进制字符串，避免接口层精度损失。 */
final readonly class CursorPosition
{
    public function __construct(
        public \DateTimeImmutable $eventTime,
        public int $kindRank,
        public string $numericId,
        public ?\DateTimeImmutable $cutoffTime = null,
    ) {
        if ($kindRank < 0) {
            throw new \InvalidArgumentException('kind_rank must not be negative');
        }
        if (preg_match('/^[1-9][0-9]{0,18}$/', $numericId) !== 1
            || (strlen($numericId) === 19 && strcmp($numericId, '9223372036854775807') > 0)
        ) {
            throw new \InvalidArgumentException('numeric_id must be a positive signed bigint decimal string');
        }
    }

    public function eventTimeText(): string
    {
        return $this->eventTime->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
