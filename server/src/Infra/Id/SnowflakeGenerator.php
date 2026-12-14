<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

/**
 * 雪花纯编码器：63 位 = 41 位毫秒 + 13 位节点 + 9 位序列。
 * 本类不读时钟、不等待、不做网络或数据库调用；许可窗口与等待策略由
 * LeasedSnowflake 判定。序列状态只前进不回退，同毫秒耗尽返回 null。
 */
final class SnowflakeGenerator
{
    /** 自定义纪元 2026-01-01T00:00:00Z 的 Unix 毫秒数。 */
    public const EPOCH_MS = 1_767_225_600_000;
    public const NODE_BITS = 13;
    public const SEQUENCE_BITS = 9;
    public const NODE_MAX = (1 << self::NODE_BITS) - 1;
    public const SEQUENCE_MAX = (1 << self::SEQUENCE_BITS) - 1;
    public const LIMIT_MS = self::EPOCH_MS + (1 << 41);

    private int $lastMs = -1;

    private int $sequence = 0;

    /** @throws SnowflakeConfigException 节点号超出 0..8191 */
    public function __construct(private readonly int $nodeId)
    {
        if ($nodeId < 0 || $nodeId > self::NODE_MAX) {
            throw new SnowflakeConfigException(sprintf('节点号 %d 超出 0-%d 范围', $nodeId, self::NODE_MAX));
        }
    }

    /**
     * 在指定 Unix 毫秒试发一个号；同毫秒序列耗尽返回 null。
     *
     * @throws ClockBackwardsException 时间早于纪元、达到编码极限或相对本实例回拨
     */
    public function tryIssue(int $unixMs): ?int
    {
        if ($unixMs < self::EPOCH_MS) {
            throw new ClockBackwardsException('发号时间早于纪元 2026-01-01，拒绝编码');
        }
        if ($unixMs >= self::LIMIT_MS) {
            throw new ClockBackwardsException('发号时间达到 41 位毫秒编码极限，拒绝编码');
        }
        if ($unixMs < $this->lastMs) {
            throw new ClockBackwardsException(sprintf('发号时间回拨 %d ms，拒绝编码', $this->lastMs - $unixMs));
        }

        if ($unixMs === $this->lastMs) {
            if ($this->sequence >= self::SEQUENCE_MAX) {
                return null;
            }
            $this->sequence++;
        } else {
            $this->sequence = 0;
        }
        $this->lastMs = $unixMs;

        $id = (($unixMs - self::EPOCH_MS) << (self::NODE_BITS + self::SEQUENCE_BITS))
            | ($this->nodeId << self::SEQUENCE_BITS)
            | $this->sequence;
        if ($id === 0) {
            // 纪元零点、节点零、序列零的组合不是正整数，按契约跳过这一个值。
            $this->sequence = 1;
            $id = 1;
        }

        return $id;
    }

    /** 最近一次成功占用的毫秒；未发号为 -1。供许可层识别小幅回拨。 */
    public function lastMs(): int
    {
        return $this->lastMs;
    }

    public function nodeId(): int
    {
        return $this->nodeId;
    }

    /**
     * 反解号里的三个字段，供排障与测试断言。
     *
     * @return array{ms:int,node_id:int,sequence:int} ms 为 Unix 毫秒（非纪元吨）
     */
    public static function decode(int $id): array
    {
        return [
            'ms' => ($id >> (self::NODE_BITS + self::SEQUENCE_BITS)) + self::EPOCH_MS,
            'node_id' => ($id >> self::SEQUENCE_BITS) & self::NODE_MAX,
            'sequence' => $id & self::SEQUENCE_MAX,
        ];
    }
}
