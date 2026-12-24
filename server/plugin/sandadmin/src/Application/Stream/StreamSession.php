<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\Stream;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Plugin\PluginDisabledException;
use Sandadmin\Domain\Plugin\PluginKernelIdentity;
use Sandadmin\Domain\Stream\ProcessProfileInterface;
use Sandadmin\Domain\Stream\StreamCancellationState;
use Sandadmin\Domain\Stream\StreamCloseReason;
use Sandadmin\Domain\Stream\StreamEvent;
use Sandadmin\Domain\Stream\StreamExecutionContext;
use Sandadmin\Domain\Stream\StreamPermissionProbe;
use Sandadmin\Domain\Stream\StreamPluginProbe;
use Sandadmin\Domain\Stream\StreamTicker;
use Sandadmin\Domain\Stream\StreamWriterInterface;
use Sandadmin\Infra\Db\Connection\ConnectionAccessException;
use Sandadmin\Infra\Db\Connection\PluginExecutionScope;

/**
 * 一路受控流式连接的生命周期（P0-13）：
 * - SSE 心跳、空闲超时、总时长/deadline 硬顶、权限版本复核、插件停用/状态版本复核（<=5 秒）；
 * - 携带完整执行上下文（plugin_code/actor_id/authz_version/plugin_state_version/release_id/request_id/deadline/cancellation_state）；
 * - 绝不在闭包中持久保存已撤销连接身份；需要库访问时经 runScopedOperation() 重新核验并签发短期身份。
 */
final class StreamSession
{
    private const PLUGIN_PROBE_CAP_SECONDS = 5;

    private const CLOSE_MESSAGES = [
        'idle' => '空闲超时，连接已断开',
        'duration_limit' => '已达流式时长上限',
        'revoked' => '权限已变更，连接已断开',
        'failed' => '流式输出失败',
    ];

    /** @var list<int> */
    private array $timerIds = [];

    /** @var list<\Closure(StreamCloseReason): void> */
    private array $closeListeners = [];

    private bool $closed = false;

    private StreamCancellationState $cancellationState = StreamCancellationState::Active;

    private ?StreamCloseReason $closeReason = null;

    private float $lastContentAt;

    private readonly float $openedAt;

    private readonly float $deadline;

    private readonly StreamExecutionContext $context;

    public function __construct(
        private readonly int $id,
        private readonly string $subject,
        private readonly StreamWriterInterface $writer,
        private readonly ProcessProfileInterface $profile,
        private readonly StreamTicker $ticker,
        private readonly StreamPermissionProbe $probe,
        private readonly int $authzVersion,
        ?StreamExecutionContext $context = null,
        private readonly ?StreamPluginProbe $pluginProbe = null,
        private readonly ?PluginExecutionScope $executionScope = null,
    ) {
        $this->openedAt = $ticker->now();
        $this->lastContentAt = $this->openedAt;
        $profileDeadline = $this->openedAt + (float) $profile->streamSeconds();
        $resolvedDeadline = $context?->deadline !== null
            ? min($context->deadline, $profileDeadline)
            : $profileDeadline;
        $this->deadline = $resolvedDeadline;
        $this->context = $context ?? new StreamExecutionContext(null, $resolvedDeadline);
    }

    /** 挂载定时器与断开感知；开流后必须调一次。 */
    public function start(): void
    {
        if ($this->closed) {
            return;
        }
        $writer = $this->writer;
        $writer->whenClientGone(function (): void {
            $this->close(StreamCloseReason::ClientGone);
        });
        if ($this->ticker->now() >= $this->deadline) {
            $this->close(StreamCloseReason::DurationLimit);

            return;
        }
        $initialPluginCode = $this->context->identity?->pluginCode;
        if ($initialPluginCode !== null) {
            if (!$this->pluginProbe instanceof StreamPluginProbe || !$this->isPluginStillValid($initialPluginCode)) {
                $this->close(StreamCloseReason::PluginDisabled);

                return;
            }
            $pluginInterval = max(1, min($this->profile->probeSeconds(), self::PLUGIN_PROBE_CAP_SECONDS));
            $this->timerIds[] = $this->ticker->every($pluginInterval, function (): void {
                $this->tickPluginProbe();
            });
        }
        $this->timerIds[] = $this->ticker->every($this->profile->heartbeatSeconds(), function (): void {
            $this->tickHeartbeat();
        });
        $this->timerIds[] = $this->ticker->every($this->profile->probeSeconds(), function (): void {
            $this->tickProbe();
        });
        $remaining = max(0.001, $this->deadline - $this->ticker->now());
        $this->timerIds[] = $this->ticker->after($remaining, function (): void {
            $this->close(StreamCloseReason::DurationLimit);
        });
    }

    /** 写一条事件；被背压/已关闭/超截止时返回 false。成功写出才算内容进度。 */
    public function send(StreamEvent $event): bool
    {
        if ($this->closed) {
            return false;
        }
        if ($this->ticker->now() >= $this->deadline) {
            $this->close(StreamCloseReason::DurationLimit);

            return false;
        }
        $sent = $this->writer->send($event);
        if ($sent) {
            $this->lastContentAt = $this->ticker->now();
        }

        return $sent;
    }

    /**
     * 在流式事件回调中执行短期受控数据库访问（P0-13）：
     * 只接受宿主冻结登记的流式操作键与纯数据负载，不接受外部回调；
     * 每次调用前实时复核会话状态、deadline、用户 authzVersion 与插件执行资格/状态版本，
     * 校验通过后由 PluginExecutionScope 签发短期连接身份，操作结束立即吊销并检查无长事务。
     *
     * @param array<string, mixed> $payload
     */
    public function runScopedOperation(string $operationKey, array $payload = []): mixed
    {
        if ($this->closed || $this->cancellationState !== StreamCancellationState::Active) {
            throw new ConnectionAccessException('stream session is closed');
        }
        if ($this->ticker->now() >= $this->deadline) {
            $this->close(StreamCloseReason::DurationLimit);
            throw new ConnectionAccessException('stream session exceeded deadline');
        }
        $currentAuthz = $this->probe->authzVersion($this->subject);
        if ($currentAuthz === null || $currentAuthz !== $this->authzVersion) {
            $this->close(StreamCloseReason::Revoked);
            throw new ConnectionAccessException('stream session authz version drifted');
        }
        $identity = $this->context->identity;
        $pluginCode = $identity?->pluginCode;
        if (!$identity instanceof PluginKernelIdentity || $pluginCode === null) {
            throw new ConnectionAccessException('stream session is not bound to a plugin');
        }
        if (!$this->isPluginStillValid($pluginCode)) {
            $this->close(StreamCloseReason::PluginDisabled);
            throw new PluginDisabledException($pluginCode);
        }
        if (!$this->executionScope instanceof PluginExecutionScope) {
            throw new ConnectionAccessException('stream session lacks trusted plugin execution scope');
        }

        try {
            return $this->executionScope->dispatchStreamOperation(
                $operationKey,
                $identity,
                $payload,
            );
        } catch (PluginDisabledException $error) {
            $this->close(StreamCloseReason::PluginDisabled);
            throw $error;
        }
    }

    /** 幂等关流：标记取消中 → 撤定时器 → 发错误帧或正常结束 → 标记已取消 → 通知监听方。 */
    public function close(StreamCloseReason $reason): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->closeReason = $reason;
        $this->cancellationState = StreamCancellationState::Cancelling;
        foreach ($this->timerIds as $timerId) {
            $this->ticker->cancel($timerId);
        }
        $this->timerIds = [];
        $code = $reason->errorCode();
        if ($code !== null) {
            if ($reason === StreamCloseReason::PluginDisabled) {
                $message = function_exists('config') ? ErrorText::forCode($code) : ErrorCodeRegistry::messageKey($code);
            } else {
                $message = self::CLOSE_MESSAGES[$reason->value] ?? '流式连接已结束';
            }
            $this->writer->fail($code, $message);
        } else {
            $this->writer->close();
        }
        $this->cancellationState = StreamCancellationState::Cancelled;
        foreach ($this->closeListeners as $listener) {
            ($listener)($reason);
        }
    }

    /** @param \Closure(StreamCloseReason): void $listener 关闭时按登记顺序回调一次 */
    public function addCloseListener(\Closure $listener): void
    {
        $this->closeListeners[] = $listener;
    }

    public function id(): int
    {
        return $this->id;
    }

    public function subject(): string
    {
        return $this->subject;
    }

    public function pluginCode(): ?string
    {
        return $this->context->identity?->pluginCode;
    }

    public function actorId(): string
    {
        $identity = $this->context->identity;

        return $identity instanceof PluginKernelIdentity ? $identity->actorId : $this->subject;
    }

    public function authzVersion(): int
    {
        return $this->authzVersion;
    }

    public function orgId(): int
    {
        $identity = $this->context->identity;

        return $identity instanceof PluginKernelIdentity ? $identity->orgId : 0;
    }

    public function pluginStateVersion(): int
    {
        $identity = $this->context->identity;

        return $identity instanceof PluginKernelIdentity ? $identity->pluginStateVersion : 0;
    }

    public function releaseId(): string
    {
        $identity = $this->context->identity;

        return $identity instanceof PluginKernelIdentity ? $identity->assemblyReleaseId : '';
    }

    public function requestId(): string
    {
        $identity = $this->context->identity;

        return $identity instanceof PluginKernelIdentity ? $identity->requestId : '';
    }

    public function sessionId(): string
    {
        $identity = $this->context->identity;

        return $identity instanceof PluginKernelIdentity ? $identity->sessionId : '';
    }

    public function deadline(): float
    {
        return $this->deadline;
    }

    public function cancellationState(): StreamCancellationState
    {
        return $this->cancellationState;
    }

    public function closeReason(): ?StreamCloseReason
    {
        return $this->closeReason;
    }

    public function executionContext(): StreamExecutionContext
    {
        return $this->context;
    }

    public function writer(): StreamWriterInterface
    {
        return $this->writer;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function isPaused(): bool
    {
        return $this->writer->isPaused();
    }

    public function openedAt(): float
    {
        return $this->openedAt;
    }

    public function lastContentAt(): float
    {
        return $this->lastContentAt;
    }

    private function tickHeartbeat(): void
    {
        if ($this->closed) {
            return;
        }
        if ($this->ticker->now() >= $this->deadline) {
            $this->close(StreamCloseReason::DurationLimit);

            return;
        }
        if ($this->ticker->now() - $this->lastContentAt >= $this->profile->idleSeconds()) {
            $this->close(StreamCloseReason::Idle);

            return;
        }
        $this->writer->heartbeat();
    }

    private function tickProbe(): void
    {
        if ($this->closed) {
            return;
        }
        $current = $this->probe->authzVersion($this->subject);
        if ($current === null || $current !== $this->authzVersion) {
            $this->close(StreamCloseReason::Revoked);
        }
    }

    private function tickPluginProbe(): void
    {
        $pluginCode = $this->context->identity?->pluginCode;
        if ($this->closed || $pluginCode === null) {
            return;
        }
        if (!$this->isPluginStillValid($pluginCode)) {
            $this->close(StreamCloseReason::PluginDisabled);
        }
    }

    private function isPluginStillValid(string $pluginCode): bool
    {
        if (!$this->pluginProbe instanceof StreamPluginProbe) {
            return false;
        }
        try {
            if (!$this->pluginProbe->isExecutable($pluginCode)) {
                return false;
            }
            $identity = $this->context->identity;
            if (!$identity instanceof PluginKernelIdentity) {
                return false;
            }
            $expectedVersion = $identity->pluginStateVersion;
            if ($expectedVersion > 0) {
                $currentVersion = $this->pluginProbe->stateVersion($pluginCode);
                if ($currentVersion === null || $currentVersion !== $expectedVersion) {
                    return false;
                }
            }
            if (!$this->executionScope instanceof PluginExecutionScope) {
                return false;
            }

            return $this->executionScope->isStreamIdentityCurrent($identity);
        } catch (\Throwable) {
            return false;
        }
    }
}
