<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Bootstrap\KernelLocationGuard;
use Sandadmin\Bootstrap\PluginActivation;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Plugin\InvalidExtensionException;
use Sandadmin\Infra\RuntimeAssembly;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Package\PackageOps;
use Sandadmin\Module\Package\UpdateProbe;
use support\Request;
use support\Response;
use Throwable;

/** 插件概览、系统更新状态和定时任务。安装入口在 PackageController。 */
final class HostReadController
{
    private readonly RequestContextStore $contexts;

    public function __construct(?RequestContextStore $contexts = null)
    {
        $this->contexts = $contexts ?? new RequestContextStore();
    }

    public function pluginsOverview(Request $request): Response
    {
        return $this->run($request, fn (string $requestId): array => $this->packages()->overview($requestId));
    }

    public function pluginsMarket(Request $request): Response
    {
        return $this->run($request, fn (string $requestId): array => $this->packages()->market($requestId));
    }

    public function pluginsInstalled(Request $request): Response
    {
        return $this->run($request, fn (string $requestId): array => $this->packages()->installed($requestId));
    }

    public function pluginsRuntime(Request $request): Response
    {
        return $this->run($request, fn (string $requestId): array => $this->packages()->runtimeManifest(
            RuntimeAssembly::current(KernelLocationGuard::assert(base_path())),
            new PluginActivation(),
            $this->contexts->ensure($request)->authzVersion(),
            $requestId,
        ));
    }

    public function updateStatus(Request $request): Response
    {
        return $this->run($request, fn (string $requestId): array => $this->packages()->updateStatus($requestId));
    }

    public function updateCheck(Request $request): Response
    {
        return $this->run($request, fn (string $requestId): array => $this->packages()->updateCheck($requestId, UpdateProbe::fromRuntime()));
    }

    public function scheduledTaskUpdate(Request $request, string $code): Response
    {
        $requestId = $this->contexts->ensure($request)->requestId;
        try {
            $kernel = BizKernel::fromWebman();
            if ($kernel === null) {
                return $this->send(ApiOutcome::dependency($requestId));
            }
            if ($kernel->principal->resolve($request) === null) {
                throw OrgException::unauthenticated();
            }
            $body = $request->post();
            $payload = is_array($body) ? $this->stringKeys($body) : [];

            return $this->send((new ScheduleHttp($kernel->connection))->update($code, $payload, $requestId));
        } catch (OrgException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId));
        } catch (InvalidExtensionException) {
            return $this->send(ApiOutcome::fail(422, ErrorCodeRegistry::TASK_SCHEDULE_INVALID, '执行时间填写不正确', ['schedule' => ['执行时间填写不正确']], $requestId));
        } catch (Throwable $error) {
            error_log('HostReadController 异常 ' . $error::class . ': ' . $error->getMessage());

            return $this->send(ApiOutcome::unexpected($error, $requestId));
        }
    }

    private function packages(): PackageOps
    {
        $kernel = BizKernel::fromWebman();
        if ($kernel === null) {
            throw OrgException::invalid([], '系统出了点问题，请稍后再试');
        }

        return new PackageOps($kernel->connection);
    }

    /**
     * @param callable(string): array{status: int, body: array<string, mixed>} $work
     */
    private function run(Request $request, callable $work): Response
    {
        $requestId = $this->contexts->ensure($request)->requestId;
        try {
            $kernel = BizKernel::fromWebman();
            if ($kernel === null) {
                return $this->send(ApiOutcome::dependency($requestId));
            }
            if ($kernel->principal->resolve($request) === null) {
                throw OrgException::unauthenticated();
            }

            return $this->send($work($requestId));
        } catch (OrgException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId));
        } catch (Throwable $error) {
            error_log('HostReadController 异常 ' . $error::class . ': ' . $error->getMessage());

            return $this->send(ApiOutcome::unexpected($error, $requestId));
        }
    }

    /**
     * @param array<mixed> $raw
     *
     * @return array<string, mixed>
     */
    private function stringKeys(array $raw): array
    {
        $result = [];
        foreach ($raw as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /** @param array{status: int, body: array<string, mixed>} $outcome */
    private function send(array $outcome): Response
    {
        $requestId = $outcome['body']['request_id'] ?? '';

        return new Response(
            $outcome['status'],
            ['Content-Type' => 'application/json; charset=utf-8', 'X-Request-Id' => is_string($requestId) ? $requestId : ''],
            (string) json_encode($outcome['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
    }
}
