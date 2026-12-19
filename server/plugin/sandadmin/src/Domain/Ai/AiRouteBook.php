<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/** 场景到候选供应商链的显式路由表；只读配置资源，不存请求态。 */
final readonly class AiRouteBook
{
    /** @var array<string, list<AiRouteCandidate>> */
    private array $routes;

    /** @param array<array-key, mixed> $routes */
    public function __construct(array $routes)
    {
        if ($routes === []) {
            throw new \InvalidArgumentException('AI 路由表不能为空');
        }
        $clean = [];
        foreach ($routes as $scene => $candidates) {
            if (!is_string($scene) || !preg_match('/^[a-z][a-z0-9_-]{0,63}$/', $scene)) {
                throw new \InvalidArgumentException('AI 场景名格式非法');
            }
            if (!is_array($candidates) || $candidates === []) {
                throw new \InvalidArgumentException('AI 场景至少要有一个候选供应商');
            }
            $chain = [];
            foreach ($candidates as $candidate) {
                if (!$candidate instanceof AiRouteCandidate) {
                    throw new \InvalidArgumentException('AI 路由候选类型非法');
                }
                $chain[] = $candidate;
            }
            $clean[$scene] = $chain;
        }
        $this->routes = $clean;
    }

    /** @return list<AiRouteCandidate> */
    public function candidates(string $scene): array
    {
        return $this->routes[$scene] ?? [];
    }

    public function has(string $scene): bool
    {
        return isset($this->routes[$scene]);
    }
}
