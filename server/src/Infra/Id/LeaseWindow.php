<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

/**
 * 一次已三方确认的排他发号许可。token、物理会话与直连目标保存在进程内
 * 内存流保管处；调试导出只能看到不透明 resource，看不到敏感材料本身。
 * 不捕获任何值的闭包只用于让 PHP 原生序列化 fail-closed。
 */
final class LeaseWindow
{
    public readonly \Closure $serializationBlocker;

    private readonly LeaseSecretStore $secretStore;

    public function __construct(
        public readonly int $nodeId,
        public readonly string $ownerId,
        string $token,
        public readonly int $generation,
        public readonly int $startMs,
        public readonly int $endMs,
        public readonly int $dbExpireMs,
        public readonly int $deadlineMonoMs,
        string $sessionId,
        IdNodeTarget $target,
        public readonly int $wallAnchorMs,
        public readonly int $monoAnchorMs,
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
        $this->serializationBlocker = static fn (): null => null;
        $this->secretStore = new LeaseSecretStore($token, $sessionId, $target);
    }

    public function token(): string
    {
        return $this->secretStore->token();
    }

    public function sessionId(): string
    {
        return $this->secretStore->sessionId();
    }

    public function target(): IdNodeTarget
    {
        return $this->secretStore->target();
    }

    public function contains(int $unixMs): bool
    {
        return $unixMs >= $this->startMs && $unixMs < $this->endMs;
    }

    /** 续租沿用原 token 与起点，只替换已确认上界、到期和采样锚点。 */
    public function extend(
        int $endMs,
        int $dbExpireMs,
        int $deadlineMonoMs,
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
            $deadlineMonoMs,
            $sessionId,
            $this->target(),
            $wallAnchorMs,
            $monoAnchorMs,
        );
    }
}
