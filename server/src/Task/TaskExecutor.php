<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Task;

use Psr\Log\LoggerInterface;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Http\RequestIds;
use Sandadmin\Infra\Db\Connection\ConnectionAccessException;
use Sandadmin\Infra\Db\Connection\ConnectionLifecycleInterface;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Log\RequestScope;
use Sandadmin\Infra\Runtime\ResidentMemoryGuard;
use Sandadmin\Module\Package\PluginRegistry;

/**
 * 单轮执行：认领一个任务、交给对应处理器、按结果回写成功/重试/死信。
 * 租约、并发上限、重试次数由 TaskClaimPolicy 在认领阶段保证；失败后的
 * 延迟可见时间由 RetryPolicy 计算。每个任务收尾强制 sweep 常驻内存并
 * 断言命名连接无事务残留；上下文、日志作用域、事务或缓存清理失败都会
 * 让本次执行失败并重试/入死信。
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
        private readonly ?ResidentMemoryGuard $memoryGuard = null,
        private readonly ?ConnectionLifecycleInterface $lifecycle = null,
        private readonly ?ConnectionRegistry $registry = null,
        private readonly ?PluginRegistry $plugins = null,
    ) {
    }

    public function workerId(): string
    {
        return $this->workerId;
    }

    /** 只认领不执行；worker 用它支持「停机时已认领但未开始则归还租约」。 */
    public function claim(): ?TaskRun
    {
        $this->lifecycle?->beginUse();

        return $this->store->claimNext($this->workerId, $this->clock->now(), $this->config->claimPolicy());
    }

    /** 执行一个任务并返回其最新状态；没有可认领任务时返回 null。 */
    public function tick(): ?TaskRun
    {
        $claimed = $this->claim();
        if ($claimed === null) {
            return null;
        }

        return $this->runClaimed($claimed);
    }

    /** 执行已认领任务；调用方必须保证该任务租约属于当前 worker。 */
    public function runClaimed(TaskRun $claimed): ?TaskRun
    {
        $publicId = $claimed->publicId;
        $leaseToken = $claimed->leaseToken;
        if ($leaseToken === null) {
            throw new TaskStorageException(ErrorText::detail('task_claim_lease_token_missing'));
        }
        $now = $this->clock->now();
        $scope = $this->scope ?? new RequestScope();
        $guard = $this->memoryGuard ?? new ResidentMemoryGuard(scope: $scope);
        $scope->bind(
            $this->contextRequestId($claimed->payload),
            $publicId,
            $claimed->attempt,
            $this->contextTraceId($claimed->payload),
        );

        try {
            $handler = $this->handlers->forType($claimed->type);
            $timeout = $this->config->timeoutFor($claimed->type);
            $modified = $timeout > 0 ? $now->modify(sprintf('+%d seconds', $timeout)) : null;
            $deadline = $modified instanceof \DateTimeImmutable ? $modified : null;
            $progress = new TaskProgress(
                $this->store,
                $this->clock,
                $publicId,
                $leaseToken,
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
                $result = $pluginScope->dispatchTask($claimed->type, $claimed, $progress);
            } else {
                $result = $handler->handle($claimed, $progress);
            }
            $this->assertResult($result);
            $residues = $guard->sweep();
            // 成功回写前先断言 handler 没留事务；残留会在 catch 中按失败回写。
            $this->lifecycle?->assertNoTransactions();
            if ($residues !== []) {
                throw new TaskResidueException($residues);
            }
            if ($deadline !== null && $this->clock->now() >= $deadline) {
                $this->finishFailure($claimed, 'timeout', '任务执行超时');
            } else {
                $this->store->markSucceeded($publicId, $leaseToken, $result, $this->clock->now());
            }
        } catch (TaskTimeoutException) {
            $this->finishFailure($claimed, 'timeout', '任务执行超时');
        } catch (UnknownTaskTypeException) {
            $this->finishFailure($claimed, 'unknown_type', '任务类型未注册');
        } catch (TaskResidueException $exception) {
            $this->report($exception, $publicId);
            $this->finishFailure($claimed, 'resident_residue', ErrorText::detail('task_environment_cleanup_failed'));
        } catch (InvalidTaskException) {
            $this->finishFailure($claimed, 'invalid_result', '任务结果不正确');
        } catch (\Throwable $exception) {
            $this->report($exception, $publicId);
            $this->finishFailure($claimed, 'handler_failed', '任务执行失败');
        } finally {
            $scope->clear();
            $left = $guard->sweep();
            if ($left !== []) {
                $this->report(new TaskResidueException($left), $publicId);
            }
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

    /** 失败收口：次数未耗尽按指数退避回队，耗尽后进入死信。 */
    private function finishFailure(TaskRun $claimed, string $errorCode, string $errorMessage): void
    {
        $now = $this->clock->now();
        try {
            // handler 失败后也必须先回滚残留事务，终态回写不得混进业务事务。
            $this->lifecycle?->assertNoTransactions();
        } catch (\Throwable $error) {
            $this->report($error, $claimed->publicId);
        }
        try {
            $leaseToken = $claimed->leaseToken;
            if ($leaseToken === null) {
                throw new TaskStorageException(ErrorText::detail('task_claim_lease_token_missing'));
            }
            if ($claimed->attempt < $this->config->maxAttempts) {
                $seconds = $this->config->retryPolicy()->delaySeconds($claimed->attempt);
                $retryTime = $now->modify(sprintf('+%d seconds', $seconds));
                $this->store->markRetry($claimed->publicId, $leaseToken, $errorCode, $errorMessage, $now, $retryTime);

                return;
            }
            $this->store->markDead($claimed->publicId, $leaseToken, $errorCode, $errorMessage, $now);
        } catch (TaskStorageException $exception) {
            // 租约已易主：记录已由新认领者接管，不再覆盖
            $this->report($exception, $claimed->publicId);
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
