<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin;

/**
 * 内核签发的一次插件执行身份快照。
 * 同一个对象统一绑定插件主体、操作者、组织、授权版本、插件状态版本、
 * 活动装配代次、请求编号与可信会话；各执行入口不得拆散后由调用方重新拼装。
 */
final readonly class PluginKernelIdentity
{
    public function __construct(
        public string $pluginCode,
        public string $actorId,
        public int $orgId,
        public int $authzVersion,
        public int $pluginStateVersion,
        public string $assemblyReleaseId,
        public string $requestId,
        public string $sessionId,
    ) {
        if (preg_match('/^[a-z][a-z0-9\-]{0,63}$/', $pluginCode) !== 1) {
            throw new \InvalidArgumentException('invalid plugin code in kernel identity');
        }
        if ($actorId === '') {
            throw new \InvalidArgumentException('actor id must not be empty');
        }
        if ($orgId < 1) {
            throw new \InvalidArgumentException('org id must be positive');
        }
        if ($authzVersion < 0 || $pluginStateVersion < 0) {
            throw new \InvalidArgumentException('identity versions must be non-negative');
        }
        if ($assemblyReleaseId === '') {
            throw new \InvalidArgumentException('assembly release id must not be empty');
        }
        if ($sessionId === '') {
            throw new \InvalidArgumentException('session id must not be empty');
        }
    }

    public function matchesSession(string $actorId, int $authzVersion, string $sessionId): bool
    {
        return $this->actorId === $actorId
            && $this->authzVersion === $authzVersion
            && $this->sessionId === $sessionId;
    }
}
