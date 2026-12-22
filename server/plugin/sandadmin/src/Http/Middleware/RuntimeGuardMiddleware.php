<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http\Middleware;

use Sandadmin\Http\RequestContextStore;
use Sandadmin\Infra\Db\Connection\ConnectionLifecycleInterface;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\IlluminateTransactionGuard;
use Sandadmin\Infra\Db\ThinkOrmGuard;
use Sandadmin\Infra\Observability\WorkerMonitor;
use Sandadmin\Infra\Runtime\ProcessRecycle;
use Sandadmin\Infra\Runtime\WorkerDrain;
use support\Container;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\MiddlewareInterface;

/**
 * 请求生命周期守卫（3i P2 / S10）：全局最外层中间件。
 * 收尾时先清掉生命周期自有的 request_context 键，再断言上下文存储
 * 无任何残留——有代码往里写了东西却不清理会抛 ContextResidueException，
 * 请求按 500 失败而不是把脏状态带给下一个请求。同时给进程回收计数
 * 喂数，达到 stream.profiles.web.max_requests 触发 worker 平滑重启。
 */
final class RuntimeGuardMiddleware implements MiddlewareInterface
{
    private readonly RequestContextStore $contexts;

    private readonly ProcessRecycle $recycle;

    private readonly WorkerDrain $drain;

    private readonly ?ConnectionLifecycleInterface $database;

    private readonly ?WorkerMonitor $monitor;

    public function __construct(
        ?RequestContextStore $contexts = null,
        ?ProcessRecycle $recycle = null,
        ?WorkerDrain $drain = null,
        ?ConnectionLifecycleInterface $database = null,
        ?WorkerMonitor $monitor = null,
    ) {
        $this->contexts = $contexts ?? new RequestContextStore();
        $this->recycle = $recycle ?? ProcessRecycle::fromConfig();
        $this->drain = $drain ?? self::sharedDrain();
        $this->database = $database ?? ConnectionRegistry::fromWebman();
        $this->monitor = $monitor ?? self::sharedMonitor();
    }

    public function process(Request $request, callable $handler): Response
    {
        $connection = $request->connection;
        $this->drain->beginRequest($connection);
        $this->database?->beginUse();
        try {
            $response = ($handler)($request);
        } finally {
            try {
                try {
                    try {
                        $this->database?->assertNoTransactions();
                    } finally {
                        try {
                            ThinkOrmGuard::assertNoTransaction();
                        } finally {
                            IlluminateTransactionGuard::assertNoTransaction();
                        }
                    }
                } finally {
                    $this->contexts->clear();
                    $this->contexts->assertResidueFree();
                }
            } finally {
                try {
                    $this->monitor?->noteRequest();
                    $this->recycle->noteRequest();
                    $this->recycle->checkMemory();
                } finally {
                    $this->drain->endRequest($connection);
                }
            }
        }
        if (!$response instanceof Response) {
            throw new \RuntimeException('运行时守卫中间件下游必须返回 Response');
        }

        return $response;
    }

    private static function sharedMonitor(): ?WorkerMonitor
    {
        if (!class_exists(Container::class)) {
            return null;
        }
        try {
            $container = Container::instance();
            $monitor = $container instanceof \Psr\Container\ContainerInterface ? $container->get(WorkerMonitor::class) : null;

            return $monitor instanceof WorkerMonitor ? $monitor : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function sharedDrain(): WorkerDrain
    {
        $container = Container::instance();
        $drain = $container instanceof \Psr\Container\ContainerInterface ? $container->get(WorkerDrain::class) : null;
        if (!$drain instanceof WorkerDrain) {
            throw new \RuntimeException('WorkerDrain 容器实例类型非法');
        }

        return $drain;
    }
}
