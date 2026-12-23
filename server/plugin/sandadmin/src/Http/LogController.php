<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Module\Audit\LogException;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgException;
use Throwable;
use Webman\Http\Request;
use Webman\Http\Response;

/** 登录日志与操作审计日志查询；这里只有只读 GET，没有任何写入口。 */
final class LogController
{
    public function __construct(private readonly RequestContextStore $contexts = new RequestContextStore())
    {
    }

    public function loginLogs(Request $request): Response
    {
        return $this->run($request, PermissionRegistry::LOGIN_LOG_INDEX, function (BizKernel $kernel, OrgActor $actor, Request $request, string $requestId): array {
            unset($actor);

            return ApiOutcome::ok($kernel->auditLogs->loginLogs($this->query($request)), $requestId);
        });
    }

    public function auditLogs(Request $request): Response
    {
        return $this->run($request, PermissionRegistry::AUDIT_LOG_INDEX, function (BizKernel $kernel, OrgActor $actor, Request $request, string $requestId): array {
            unset($actor);

            return ApiOutcome::ok($kernel->auditLogs->auditLogs($this->query($request)), $requestId);
        });
    }

    public function auditModuleOptions(Request $request): Response
    {
        return $this->run($request, PermissionRegistry::AUDIT_LOG_INDEX, function (BizKernel $kernel, OrgActor $actor, Request $request, string $requestId): array {
            unset($actor, $request);

            return ApiOutcome::ok($kernel->auditLogs->moduleOptions(), $requestId);
        });
    }

    /**
     * @param callable(BizKernel, OrgActor, Request, string): array{status: int, body: array<string, mixed>} $work
     */
    private function run(Request $request, string $permission, callable $work): Response
    {
        $requestId = $this->contexts->ensure($request)->requestId;
        try {
            $kernel = BizKernel::fromWebman();
            if ($kernel === null) {
                return $this->send(ApiOutcome::dependency($requestId));
            }
            $actor = $kernel->principal->resolve($request);
            if ($actor === null) {
                throw OrgException::unauthenticated();
            }
            if (!$actor->can($permission)) {
                throw OrgException::denied();
            }

            return $this->send($work($kernel, $actor, $request, $requestId));
        } catch (OrgException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId));
        } catch (LogException $error) {
            return $this->send(ApiOutcome::fail($error->httpStatus(), $error->errorCode(), $error->getMessage(), self::fieldLists($error->fields()), $requestId));
        } catch (Throwable $error) {
            error_log('LogController 异常 ' . $error::class . ': ' . $error->getMessage());

            return $this->send(ApiOutcome::unexpected($error, $requestId));
        }
    }

    /** @return array<string, mixed> */
    private function query(Request $request): array
    {
        $query = $request->get();

        return is_array($query) ? $this->stringKeys($query) : [];
    }

    /**
     * @param array<mixed> $input
     *
     * @return array<string, mixed>
     */
    private function stringKeys(array $input): array
    {
        $out = [];
        foreach ($input as $key => $value) {
            if (is_string($key)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /**
     * @param array<string, string> $fields
     *
     * @return array<string, list<string>>
     */
    private static function fieldLists(array $fields): array
    {
        $out = [];
        foreach ($fields as $field => $message) {
            $out[$field] = [$message];
        }

        return $out;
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
