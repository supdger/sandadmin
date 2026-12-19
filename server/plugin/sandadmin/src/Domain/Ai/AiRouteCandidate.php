<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

final readonly class AiRouteCandidate
{
    /** @var list<string> */
    public array $fallbackOn;

    /**
     * @param list<string> $fallbackOn 允许继续下一候选的 AiProviderException failureKind
     */
    public function __construct(
        public string $provider,
        public int $timeoutMs = 30000,
        array $fallbackOn = [AiProviderException::TIMEOUT, AiProviderException::TRANSPORT, AiProviderException::RATE_LIMITED, AiProviderException::PROVIDER],
    ) {
        if (!preg_match('/^[a-z][a-z0-9_-]{0,63}$/', $provider)) {
            throw new \InvalidArgumentException('路由候选供应商名格式非法');
        }
        if ($timeoutMs < 1 || $timeoutMs > 120000) {
            throw new \InvalidArgumentException('路由超时必须在 1 毫秒到 120 秒之间');
        }
        foreach ($fallbackOn as $kind) {
            if (!in_array($kind, AiProviderException::kinds(), true)) {
                throw new \InvalidArgumentException('路由回退失败类型未知');
            }
        }
        $this->fallbackOn = array_values(array_unique($fallbackOn));
    }
}
