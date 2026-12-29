<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\Stream;

use Sandadmin\Domain\Plugin\PluginDisabledException;
use Sandadmin\Domain\Plugin\PluginKernelIdentity;
use Sandadmin\Domain\Tenancy\SingleOrgContext;
use Sandadmin\Domain\Stream\ProcessProfileInterface;
use Sandadmin\Domain\Stream\StreamCloseReason;
use Sandadmin\Domain\Stream\StreamExecutionContext;
use Sandadmin\Domain\Stream\StreamLimitException;
use Sandadmin\Domain\Stream\StreamMetrics;
use Sandadmin\Domain\Stream\StreamPermissionProbe;
use Sandadmin\Domain\Stream\StreamPluginProbe;
use Sandadmin\Domain\Stream\StreamTicker;
use Sandadmin\Domain\Stream\StreamWriterInterface;
use Sandadmin\Infra\Db\Connection\ConnectionAccessException;
use Sandadmin\Infra\Db\Connection\PluginExecutionScope;
use Sandadmin\Infra\Stream\RuntimeStreamProbe;
use Sandadmin\Http\RequestContextStore;

/**
 * 每进程一路的流式账本：按 ProcessProfileInterface 限路（超限抛
 * StreamLimitException = 429 STREAM_LIMIT_REACHED）、开流前 0 延迟核验插件执行资格、
 * 撤权即断开该用户全部流式连接（revokeSubject）、停用即断开该插件全部流式连接（revokePlugin）。
 * 会话表是进程级共享状态，不装任何请求态数据。
 */
final class StreamSupervisor
{
    /** @var array<int, StreamSession> */
    private array $sessions = [];

    private int $nextId = 1;

    public function __construct(
        private readonly ProcessProfileInterface $profile,
        private readonly StreamTicker $ticker,
        private readonly StreamMetrics $metrics,
    ) {
    }

    public function profile(): ProcessProfileInterface
    {
        return $this->profile;
    }

    /**
     * 开一路流。调用方随后 start() 会话并自行把生产方（定时器、通道订阅）
     * 挂到会话上；关流时经 addCloseListener 反挂生产方资源。
     * 插件流在占配额前即校验执行资格，停用插件直接抛 PluginDisabledException（0 延迟）。
     *
     * @throws StreamLimitException 本进程挂路数已达上限
     * @throws PluginDisabledException 插件已停用或状态版本失效
     */
    public function open(
        string $subject,
        int $authzVersion,
        StreamWriterInterface $writer,
        StreamPermissionProbe $probe,
        ?StreamExecutionContext $context = null,
        ?StreamPluginProbe $pluginProbe = null,
        ?PluginExecutionScope $executionScope = null,
        ?string $sessionId = null,
    ): StreamSession {
        $identity = $context?->identity;
        if ($identity instanceof PluginKernelIdentity) {
            if (!$pluginProbe instanceof StreamPluginProbe) {
                throw new PluginDisabledException($identity->pluginCode);
            }
            if (!$executionScope instanceof PluginExecutionScope) {
                throw new ConnectionAccessException('plugin stream lacks trusted host execution scope');
            }
            if ($sessionId === null || !$identity->matchesSession($subject, $authzVersion, $sessionId)) {
                throw new ConnectionAccessException('plugin stream identity does not match trusted session, subject or authz version');
            }
            $activeReleaseId = $executionScope->assemblyReleaseId();
            if ($activeReleaseId === '' || $identity->assemblyReleaseId !== $activeReleaseId) {
                throw new PluginDisabledException($identity->pluginCode);
            }
            if (!$pluginProbe->isExecutable($identity->pluginCode)) {
                throw new PluginDisabledException($identity->pluginCode);
            }
            if ($identity->pluginStateVersion <= 0) {
                throw new PluginDisabledException($identity->pluginCode);
            }
            $currentVersion = $pluginProbe->stateVersion($identity->pluginCode);
            if ($currentVersion === null || $currentVersion !== $identity->pluginStateVersion) {
                throw new PluginDisabledException($identity->pluginCode);
            }
        }
        if ($this->activeCount() >= $this->profile->streamLimit()) {
            throw new StreamLimitException();
        }
        $session = new StreamSession(
            $this->nextId++,
            $subject,
            $writer,
            $this->profile,
            $this->ticker,
            $probe,
            $authzVersion,
            $context,
            $pluginProbe,
            $executionScope,
        );
        $session->addCloseListener(function (StreamCloseReason $reason) use ($session): void {
            unset($this->sessions[$session->id()]);
            $this->metrics->streamClosed($reason->value);
        });
        $this->sessions[$session->id()] = $session;
        $this->metrics->streamOpened();

        return $session;
    }


    /**
     * 宿主统一签发插件流上下文并开流：身份只取当前请求经内核认证后的
     * RequestContext（含 sessionId），权限/停用探针与执行域全部由宿主执行域
     * 现场注入；调用方不能自报操作者、授权版本、请求编号、会话或探针。
     */
    public function openPlugin(
        string $pluginCode,
        StreamWriterInterface $writer,
        PluginExecutionScope $executionScope,
        ?float $deadline = null,
    ): StreamSession {
        $runtimeStatus = $executionScope->runtimeStatus();
        if (!$runtimeStatus instanceof \Sandadmin\Domain\Plugin\PluginRuntimeStatusInterface) {
            throw new PluginDisabledException($pluginCode);
        }
        $pluginProbe = new RuntimeStreamProbe($runtimeStatus);
        if (!$pluginProbe->isExecutable($pluginCode)) {
            throw new PluginDisabledException($pluginCode);
        }
        $stateVersion = $pluginProbe->stateVersion($pluginCode);
        if ($stateVersion === null || $stateVersion <= 0) {
            throw new PluginDisabledException($pluginCode);
        }
        $releaseId = $executionScope->assemblyReleaseId();
        $snapshot = $runtimeStatus->runtimeSnapshot($pluginCode);
        if ($releaseId === ''
            || !$snapshot instanceof \Sandadmin\Domain\Plugin\PluginRuntimeSnapshot
            || !$snapshot->isExecutable()
            || $snapshot->stateVersion !== $stateVersion
            || $snapshot->releaseId === ''
            || $snapshot->releaseId !== $releaseId
        ) {
            throw new PluginDisabledException($pluginCode);
        }
        $requestContext = (new RequestContextStore())->get();
        $user = $requestContext?->user;
        if (
            !$user instanceof \Sandadmin\Domain\Auth\AuthenticatedUser
            || $user->sessionId === null
        ) {
            throw new ConnectionAccessException('plugin stream requires a trusted authenticated host session');
        }
        $sessionId = (string) $user->sessionId;
        $identity = new PluginKernelIdentity(
            $pluginCode,
            $user->id,
            SingleOrgContext::DEFAULT_ORG_ID,
            $user->authzVersion,
            $stateVersion,
            $releaseId,
            $requestContext->requestId,
            $sessionId,
        );

        return $this->open(
            $user->id,
            $user->authzVersion,
            $writer,
            $executionScope->streamPermissionProbe($sessionId),
            StreamExecutionContext::forPlugin($identity, $deadline),
            $pluginProbe,
            $executionScope,
            $sessionId,
        );
    }

    /** 撤权即断开该主体全部流式连接；返回断开的路数。 */
    public function revokeSubject(string $subject): int
    {
        $count = 0;
        foreach ($this->sessions as $session) {
            if ($session->subject() === $subject) {
                $session->close(StreamCloseReason::Revoked);
                $count++;
            }
        }

        return $count;
    }

    /** 插件停用即断开本进程内该插件全部流式连接；返回断开的路数。 */
    public function revokePlugin(string $pluginCode): int
    {
        $count = 0;
        foreach ($this->sessions as $session) {
            if ($session->pluginCode() === $pluginCode) {
                $session->close(StreamCloseReason::PluginDisabled);
                $count++;
            }
        }

        return $count;
    }

    public function activeCount(): int
    {
        return count($this->sessions);
    }

    /** @return list<StreamSession> */
    public function sessions(): array
    {
        return array_values($this->sessions);
    }
}
