<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

/**
 * 一次已三方确认的排他发号许可。令牌只留在进程内存写条件里：
 * 禁止序列化带出进程，调试输出固定遮蔽，日志也不得打印本对象原文。
 */
final readonly class LeaseWindow
{
    private string $token;

    public function __construct(
        public int $nodeId,
        public string $ownerId,
        string $token,
        public int $generation,
        public int $startMs,
        public int $endMs,
        public int $dbExpireMs,
        public int $localDeadlineMonoMs,
        public string $sessionId,
        public IdNodeTarget $target,
        public int $wallAnchorMs,
        public int $monoAnchorMs,
    ) {
        if ($nodeId < 0 || $nodeId > SnowflakeGenerator::NODE_MAX) {
            throw new SnowflakeConfigException('许可节点号越界');
        }
        if (strlen($ownerId) !== 32 || preg_match('/^[0-9a-f]{32}$/', $ownerId) !== 1) {
            throw new SnowflakeConfigException('许可 owner_id 必须是 16 字节小写十六进制');
        }
        if (strlen($token) !== 32) {
            throw new SnowflakeConfigException('许可 token 必须是 32 字节随机值');
        }
        if ($startMs >= $endMs) {
            throw new SnowflakeConfigException('许可窗口必须是非空半开区间');
        }
        $this->token = $token;
    }

    /** @return array<never> */
    public function __serialize(): array
    {
        throw new \LogicException('发号许可令牌禁止序列化');
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'nodeId' => $this->nodeId,
            'ownerId' => $this->ownerId,
            'token' => '[redacted]',
            'generation' => $this->generation,
            'startMs' => $this->startMs,
            'endMs' => $this->endMs,
            'dbExpireMs' => $this->dbExpireMs,
            'localDeadlineMonoMs' => $this->localDeadlineMonoMs,
            'sessionId' => '[redacted]',
            'target' => $this->target->safeArray(),
        ];
    }

    public function token(): string
    {
        return $this->token;
    }

    public function contains(int $unixMs): bool
    {
        return $unixMs >= $this->startMs && $unixMs < $this->endMs;
    }

    /** 续租沿用原 token 与起点，只替换已确认上界、到期和采样锚点。 */
    public function extend(
        int $endMs,
        int $dbExpireMs,
        int $localDeadlineMonoMs,
        string $sessionId,
        int $wallAnchorMs,
        int $monoAnchorMs,
    ): self {
        return new self(
            $this->nodeId,
            $this->ownerId,
            $this->token(),
            $this->generation,
            $this->startMs,
            $endMs,
            $dbExpireMs,
            $localDeadlineMonoMs,
            $sessionId,
            $this->target,
            $wallAnchorMs,
            $monoAnchorMs,
        );
    }


}
