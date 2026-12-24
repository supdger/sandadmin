<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Application\Plugin\HostPermissionProbeService;
use Sandadmin\Application\Stream\PluginStreamPump;
use Sandadmin\Application\Stream\StreamRuntime;
use Sandadmin\Application\Stream\StreamSupervisor;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Plugin\PluginDisabledException;
use Sandadmin\Domain\Stream\StreamLimitException;
use Sandadmin\Domain\Stream\StreamTicker;
use Sandadmin\Domain\Tenancy\SingleOrgContext;
use Sandadmin\Infra\Stream\SseStreamWriter;
use Sandadmin\Infra\Stream\WorkermanTicker;
use Sandadmin\Module\Org\OrgException;
use support\Request;
use support\Response;
use Workerman\Connection\TcpConnection;

/** 插件 SSE 的宿主正式入口：只开放宿主登记了开流权限的流式操作。 */
final class PluginStreamController
{
    /** @param (\Closure(): ?BizKernel)|null $kernels */
    public function __construct(
        private readonly ?\Closure $kernels = null,
        private readonly ?StreamSupervisor $supervisor = null,
        private readonly ?StreamTicker $ticker = null,
    ) {
    }

    public function open(Request $request, string $plugin_code, string $stream_key): Response
    {
        $requestId = (new RequestContextStore())->ensure($request)->requestId;
        try {
            $kernel = $this->kernels === null ? BizKernel::fromWebman() : ($this->kernels)();
            $connection = $request->connection;
            if (!$kernel instanceof BizKernel || !$connection instanceof TcpConnection) {
                return $this->send(ApiOutcome::dependency($requestId));
            }
            $actor = $kernel->principal->resolve($request);
            if ($actor === null) {
                return $this->fail(401, ErrorCodeRegistry::UNAUTHENTICATED, $requestId);
            }
            $catalog = $kernel->frozenCatalog();
            $permission = $catalog->streamPermission($stream_key);
            if ($permission === null || $catalog->pluginForStreamOperation($stream_key) !== $plugin_code) {
                return $this->fail(404, ErrorCodeRegistry::NOT_FOUND, $requestId);
            }
            $probe = new HostPermissionProbeService($kernel->connection);
            $orgId = SingleOrgContext::DEFAULT_ORG_ID;
            if (!($permission === 'authenticated'
                ? $probe->inOrg($orgId, $actor->userId)
                : $probe->hasPermission($orgId, $actor->userId, $permission))) {
                return $this->fail(403, ErrorCodeRegistry::PERMISSION_DENIED, $requestId);
            }
            $supervisor = $this->supervisor ?? StreamRuntime::supervisor('web');
            $session = $kernel->openPluginStream(
                $supervisor,
                $plugin_code,
                new SseStreamWriter($connection, $supervisor->profile()->backpressure()),
            );
            $ticker = $this->ticker ?? new WorkermanTicker();
            $session->start();
            $cursor = $request->header('last-event-id');
            PluginStreamPump::attach($session, $ticker, $stream_key, is_string($cursor) ? $cursor : '');

            return new Response(200, [
                'Content-Type' => 'text/event-stream',
                'Cache-Control' => 'no-cache',
                'X-Accel-Buffering' => 'no',
            ]);
        } catch (PluginDisabledException) {
            return $this->fail(403, ErrorCodeRegistry::PLUGIN_DISABLED, $requestId);
        } catch (StreamLimitException $error) {
            return $this->send(ApiOutcome::fail($error->httpStatus(), $error->errorCode(), $error->getMessage(), [], $requestId));
        } catch (\Throwable $error) {
            return $this->unexpected($error, $requestId);
        }
    }

    private function unexpected(\Throwable $error, string $requestId): Response
    {
        if ($error instanceof OrgException) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId));
        }
        error_log('PluginStreamController 异常 ' . $error::class . ': ' . $error->getMessage());

        return $this->send(ApiOutcome::unexpected($error, $requestId));
    }

    private function fail(int $status, string $code, string $requestId): Response
    {
        return $this->send(ApiOutcome::fail($status, $code, ErrorText::forCode($code), [], $requestId));
    }

    /** @param array{status: int, body: array<string, mixed>} $outcome */
    private function send(array $outcome): Response
    {
        return new Response(
            $outcome['status'],
            ['Content-Type' => 'application/json; charset=utf-8'],
            (string) json_encode($outcome['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
    }
}
