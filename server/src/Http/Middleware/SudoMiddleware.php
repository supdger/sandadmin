<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http\Middleware;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Application\Error\ErrorBody;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Security\SecurityClock;
use Sandadmin\Domain\Security\SudoRequiredException;
use Sandadmin\Domain\Security\SudoStore;
use Sandadmin\Http\JsonErrorResponse;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Security\DbalSudoStore;
use Sandadmin\Infra\Security\SystemSecurityClock;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\MiddlewareInterface;

/**
 * 高危操作前的 sudo 窗口门禁。窗口只从 sand_system_session 行按当前会话读取；
 * 本对象不保存任何请求态，Workerman 常驻进程不会因复用本对象串用户。
 */
final class SudoMiddleware implements MiddlewareInterface
{
    private readonly ?SudoStore $store;

    private readonly SecurityClock $clock;

    private readonly RequestContextStore $contexts;

    private readonly JsonErrorResponse $json;

    public function __construct(
        ?SudoStore $store = null,
        ?SecurityClock $clock = null,
        ?RequestContextStore $contexts = null,
        private readonly bool $enforcementEnabled = true,
    ) {
        if ($store === null) {
            $database = ProcessDatabase::fromWebman();
            if ($database instanceof ProcessDatabase) {
                $store = new DbalSudoStore($database);
            } elseif ($enforcementEnabled) {
                throw new \RuntimeException(ErrorText::detail('sudo_database_missing'));
            }
        }
        $this->store = $store;
        $this->clock = $clock ?? new SystemSecurityClock();
        $this->contexts = $contexts ?? new RequestContextStore();
        $this->json = new JsonErrorResponse();
    }

    public function process(Request $request, callable $handler): Response
    {
        $requestId = $this->contexts->ensure($request)->requestId;
        $user = $this->contexts->get()?->user;
        // 分步启用期只放行没有 Cookie 会话身份的旧前端；一旦请求已带有效
        // 会话，高危路由仍必须按当前会话查 sudo 窗口。
        if (!$this->enforcementEnabled && $user === null) {
            return $this->downstream($request, $handler);
        }
        if ($user === null || !ctype_digit($user->id) || $user->sessionId === null) {
            return $this->reject($requestId, 401, ErrorCodeRegistry::UNAUTHENTICATED, ErrorText::forCode(ErrorCodeRegistry::UNAUTHENTICATED));
        }
        $store = $this->store;
        if ($store === null) {
            throw new \RuntimeException(ErrorText::detail('sudo_database_missing'));
        }
        if (!$store->isSudoActive((int) $user->id, $user->sessionId, $this->clock->now())) {
            $required = new SudoRequiredException();

            return $this->reject($requestId, $required->httpStatus(), $required->errorCode(), $required->getMessage());
        }

        return $this->downstream($request, $handler);
    }

    private function downstream(Request $request, callable $handler): Response
    {
        if (!$handler instanceof \Closure) {
            throw new \RuntimeException(ErrorText::detail('sudo_handler_invalid'));
        }
        $response = $handler->__invoke($request);
        if (!$response instanceof Response) {
            throw new \RuntimeException(ErrorText::detail('sudo_response_invalid'));
        }

        return $response;
    }

    /** 路由级中间件异常未必经过统一错误链，本门禁自行返回契约错误壳。 */
    private function reject(string $requestId, int $status, string $code, string $message): Response
    {
        return $this->json->fromBody(new ErrorBody($status, $code, $message, [], $requestId));
    }
}
