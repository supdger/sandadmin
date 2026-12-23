<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Http\BizKernel;
use Sandadmin\Module\Lifecycle\LifecycleHttp;
use Sandadmin\Module\Lifecycle\LifecycleRuntime;
use Sandadmin\Module\Package\PackageOps;
use support\Request;
use support\Response;
use Throwable;

/**
 * GET /api/admin/v1/lifecycle-requests/{request_id}。
 * 可见性（申请人本人或 system:plugin:index/system:update:index）
 * 在 LifecycleHttp 内判定；契约不提供取消入口。
 */
final class LifecycleController
{
    private readonly RequestContextStore $contexts;

    public function __construct(?RequestContextStore $contexts = null)
    {
        $this->contexts = $contexts ?? new RequestContextStore();
    }

    public function show(Request $request, string $request_id): Response
    {
        $envelopeId = $this->contexts->ensure($request)->requestId;
        try {
            $runtime = LifecycleRuntime::fromWebman();
            if ($runtime === null) {
                return $this->failure(503, ErrorCodeRegistry::DEPENDENCY_UNAVAILABLE, ErrorText::forCode(ErrorCodeRegistry::DEPENDENCY_UNAVAILABLE), $envelopeId);
            }
            $actor = $runtime->actors->actor($request);
            $outcome = LifecycleHttp::show($runtime->requests, $actor, $request_id, $envelopeId);
            if ($outcome['status'] !== 200) {
                return $this->respond($outcome['status'], $outcome['body'], $envelopeId);
            }
            $kernel = BizKernel::fromWebman();
            if ($kernel !== null) {
                (new PackageOps($kernel->connection))->advance($request_id);
            }
            $outcome = LifecycleHttp::show($runtime->requests, $actor, $request_id, $envelopeId);

            return $this->respond($outcome['status'], $outcome['body'], $envelopeId);
        } catch (Throwable $error) {
            error_log('LifecycleController 异常 ' . $error::class . ': ' . $error->getMessage());
            $outcome = ApiOutcome::unexpected($error, $envelopeId);

            return $this->respond($outcome['status'], $outcome['body'], $envelopeId);
        }
    }

    /** @param array<string, mixed> $body */
    private function respond(int $status, array $body, string $envelopeId): Response
    {
        return new Response(
            $status,
            ['Content-Type' => 'application/json; charset=utf-8', 'X-Request-Id' => $envelopeId],
            (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
    }

    private function failure(int $status, string $code, string $message, string $envelopeId): Response
    {
        $outcome = LifecycleHttp::failure($status, $code, $message, $envelopeId);

        return $this->respond($outcome['status'], $outcome['body'], $envelopeId);
    }
}
