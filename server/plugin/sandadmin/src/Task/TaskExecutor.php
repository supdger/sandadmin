<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Task;

use Psr\Log\LoggerInterface;
use Sandadmin\Domain\Plugin\PluginDisabledException;
use Sandadmin\Http\RequestIds;
use Sandadmin\Infra\Db\Connection\ConnectionAccessException;
use Sandadmin\Infra\Db\Connection\ConnectionLifecycleInterface;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\Connection\PluginHandlerDisabledException;
use Sandadmin\Infra\Log\RequestScope;
use Sandadmin\Module\Package\PluginRegistry;

/**
 * 单轮执行：认领一个任务、交给对应处理器、按结果回写终态。
 * 租约、并发上限、重试次数由 TaskClaimPolicy 在认领阶段保证；
 * 超时由 TaskProgress 心跳与执行器兜底双重判定。
 *
 * 可观测：认领后把 payload.__context.request_id/trace_id（TaskDispatcher
 * 写入的发起链路编号）连同 task_id、attempt 绑进 RequestScope，本任务期间的
 * Log 记录自动带这些字段；结束 finally 清空，不串到下一任务。
 * __context 是保留键，handler 约定不读。
 */
final class TaskExecutor
{
    /** result 摘要上限，防止超大 JSON 写库。 */
    private const RESULT_MAX_BYTES = 262144;

    /** payload 中由 dispatcher 写入的执行上下文保留键。 */
    private const CONTEXT_KEY = '__context';

    public function __construct(
        private readonly TaskStore $store,
        private readonly TaskHandlerFactory $handlers,
        private readonly Clock $clock,
        private readonly string $workerId,
        private readonly TaskConfig $config,
        private readonly ?RequestScope $scope = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?ConnectionLifecycleInterface $lifecycle = null,
        private readonly ?ConnectionRegistry $registry = null,
        private readonly ?PluginRegistry $plugins = null,
    ) {
    }

    /**
     * 执行一个任务并返回其最新状态；没有可认领任务时返回 null。
     *
     * @phpstan-impure
     */
    public function tick(): ?TaskRun
    {
        $this->lifecycle?->beginUse();
        $now = $this->clock->now();
        $claimed = $this->store->claimNext($this->workerId, $now, $this->config->claimPolicy());
        if ($claimed === null) {
            return null;
        }
        $publicId = $claimed->publicId;
        $scope = $this->scope ?? new RequestScope();
        $scope->bind($this->contextRequestId($claimed->payload), $publicId, $claimed->attempt, $this->contextTraceId($claimed->payload));

        $pluginDispatch = false;
        try {
            $handler = $this->handlers->forType($claimed->type);
            $timeout = $this->config->timeoutFor($claimed->type);
            $modified = $timeout > 0 ? $now->modify(sprintf('+%d seconds', $timeout)) : null;
            $deadline = $modified instanceof \DateTimeImmutable ? $modified : null;
            $progress = new TaskProgress(
                $this->store,
                $this->clock,
                $publicId,
                $this->workerId,
                $this->config->leaseSeconds,
                $deadline,
            );
            if ($handler instanceof PluginTaskHandler) {
                if (!$this->registry instanceof ConnectionRegistry) {
                    throw new ConnectionAccessException('plugin task dispatch lacks the host connection registry');
                }
                // 处理器与插件主体绑定以注册表冻结装配为准重新解析，
                // 执行器本地工厂只用于分支判断，不构成身份签发的依据。
                $pluginScope = $this->registry->resolvePluginScope($this->plugins);
                $pluginDispatch = true;
                $result = $pluginScope->dispatchTask($claimed->type, $claimed, $progress);
            } else {
                $result = $handler->handle($claimed, $progress);
            }
            $this->assertResult($result);
            // 成功回写前先断言 handler 没留事务；残留会在 catch 中按失败回写。
            $this->lifecycle?->assertNoTransactions();
            if ($deadline !== null && $this->clock->now() >= $deadline) {
                $this->store->markFailed($publicId, $this->workerId, 'timeout', '任务执行超时', $this->clock->now());
            } else {
                $this->store->markSucceeded($publicId, $this->workerId, $result, $this->clock->now());
            }
        } catch (TaskTimeoutException) {
            $this->finishFailed($publicId, 'timeout', '任务执行超时');
        } catch (PluginHandlerDisabledException $exception) {
            // 包装异常证明处理器已经开始执行：按 handler_failed 终态，
            // 绝不释放回队列、绝不回滚 attempt，已运行的任务不能重放。
            $this->finishHandlerFailed($publicId, $exception);
        } catch (PluginDisabledException $exception) {
            if ($pluginDispatch) {
                // 未包装的停用异常只会来自 dispatchTask 执行前资格核验（认领后停用或代次
                // 切换的竞态窗口）：处理器没有运行，放回队列留给具备资格的 Worker。
                $this->finishReleased($publicId, $exception);
            } else {
                // 普通宿主处理器抛同一异常类型不构成执行前资格证明，按执行失败终态。
                $this->finishHandlerFailed($publicId, $exception);
            }
        } catch (UnknownTaskTypeException) {
            $this->finishFailed($publicId, 'unknown_type', '任务类型未注册');
        } catch (InvalidTaskException) {
            $this->finishFailed($publicId, 'invalid_result', '任务结果不正确');
        } catch (\Throwable $exception) {
            $this->finishHandlerFailed($publicId, $exception);
        } finally {
            $scope->clear();
        }

        return $this->store->findByPublicId($publicId);
    }

    /**
     * 读 payload.__context.request_id；payload 是落库 JSON，可能被手工
     * 改过，格式不合法的一律按无 request_id 处理，不阻断任务执行。
     *
     * @param array<string, mixed> $payload
     */
    private function contextRequestId(array $payload): ?string
    {
        $context = $payload[self::CONTEXT_KEY] ?? null;
        if (!is_array($context)) {
            return null;
        }
        $requestId = $context['request_id'] ?? null;
        if (!is_string($requestId) || preg_match(RequestIds::PATTERN, $requestId) !== 1) {
            return null;
        }

        return $requestId;
    }

    /** @param array<string, mixed> $payload */
    private function contextTraceId(array $payload): ?string
    {
        $context = $payload[self::CONTEXT_KEY] ?? null;
        if (!is_array($context)) {
            return null;
        }
        $traceId = $context['trace_id'] ?? null;

        return is_string($traceId) && preg_match('/^[0-9a-f]{32}$/', $traceId) === 1 ? $traceId : null;
    }

    /**
     * @param array<string, mixed>|null $result
     */
    private function assertResult(?array $result): void
    {
        if ($result === null) {
            return;
        }
        try {
            $encoded = json_encode($result, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new InvalidTaskException('任务结果不是合法 JSON', 0, $exception);
        }
        if (strlen($encoded) > self::RESULT_MAX_BYTES) {
            throw new InvalidTaskException('任务结果超过大小上限');
        }
    }

    /**
     * 释放只服务于 dispatchTask 执行前资格核验失败的竞态窗口（认领后、进处理器前
     * 插件被停用或活动装配代次被切换）。稳定停用与旧代次任务的插件任务行由
     * PdoTaskStore 认领 SQL 闸直接挡住，根本不会被认领，因此释放不会演变成
     * 持续的认领/释放循环。
     */
    private function finishReleased(string $publicId, PluginDisabledException $exception): void
    {
        $this->report($exception, $publicId);
        try {
            // 与失败收尾同一口径：放回队列前不得残留业务事务。
            $this->lifecycle?->assertNoTransactions();
        } catch (\Throwable $error) {
            $this->report($error, $publicId);
        }
        try {
            $this->store->releaseClaim($publicId, $this->workerId, $this->clock->now());
        } catch (TaskStorageException $releaseError) {
            // 租约已易主：记录已由新认领者接管，不再干预
            $this->report($releaseError, $publicId);
        }
    }

    /** 处理器执行失败收尾的唯一入口：先落异常观测，再写 handler_failed 终态。 */
    private function finishHandlerFailed(string $publicId, \Throwable $exception): void
    {
        $this->report($exception, $publicId);
        $this->finishFailed($publicId, 'handler_failed', '任务执行失败');
    }

    private function finishFailed(string $publicId, string $errorCode, string $errorMessage): void
    {
        try {
            // handler 失败后也必须先回滚残留事务，终态回写不得混进业务事务。
            $this->lifecycle?->assertNoTransactions();
        } catch (\Throwable $error) {
            $this->report($error, $publicId);
        }
        try {
            $this->store->markFailed($publicId, $this->workerId, $errorCode, $errorMessage, $this->clock->now());
        } catch (TaskStorageException $exception) {
            // 租约已易主：记录已由新认领者接管，不再覆盖
            $this->report($exception, $publicId);
        }
    }

    private function report(\Throwable $exception, string $publicId): void
    {
        $message = sprintf(
            'task_run %s 执行异常 %s: %s',
            $publicId,
            $exception::class,
            $exception->getMessage()
        );
        $logger = $this->logger;
        if ($logger !== null) {
            // request_id/task_id/attempt 由 RequestScope processor 自动注入
            $logger->error($message, ['exception' => $exception::class]);

            return;
        }
        error_log($message);
    }
}
