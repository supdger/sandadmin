<?php

declare(strict_types=1);

namespace plugin\sandoa\app\support;

/** 41 位毫秒 + 13 位节点 + 9 位序列；纪元 2026-01-01 UTC。 */
final class SnowflakeIdGenerator
{
    private const EPOCH_MS = 1767225600000;
    private const NODE_BITS = 13;
    private const SEQUENCE_BITS = 9;
    private const MAX_SEQUENCE = 511;

    private int $lastMs = -1;
    private int $sequence = 0;

    public function __construct(private readonly int $nodeId = 1)
    {
        if ($nodeId < 0 || $nodeId >= (1 << self::NODE_BITS)) {
            throw new \InvalidArgumentException('节点号必须在 0 到 8191 之间');
        }
    }

    public function next(): int
    {
        $now = (int) floor(microtime(true) * 1000);
        if ($now < $this->lastMs) {
            throw new \RuntimeException('时钟回拨，暂时不能发号');
        }
        if ($now === $this->lastMs) {
            $this->sequence++;
            if ($this->sequence > self::MAX_SEQUENCE) {
                while ($now <= $this->lastMs) {
                    usleep(100);
                    $now = (int) floor(microtime(true) * 1000);
                }
                $this->sequence = 0;
            }
        } else {
            $this->sequence = 0;
        }
        $this->lastMs = $now;
        $elapsed = $now - self::EPOCH_MS;

        return ($elapsed << (self::NODE_BITS + self::SEQUENCE_BITS))
            | ($this->nodeId << self::SEQUENCE_BITS)
            | $this->sequence;
    }
}
