<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Application\Mcp\McpHttpBridge;
use Sandadmin\Application\Mcp\McpKernel;
use Sandadmin\Application\Mcp\McpServerFactory;
use Sandadmin\Application\Mcp\ToolCatalog;
use Sandadmin\Application\Security\ClientIpResolver;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Mcp\CredentialVerifier;
use Sandadmin\Domain\Stream\StreamWriterInterface;
use Sandadmin\Domain\Tenancy\SingleOrgContext;
use Sandadmin\Domain\Tenancy\SingleRequestContext;
use Sandadmin\Infra\Mcp\Biz\BusinessCatalog;
use Sandadmin\Infra\Mcp\Biz\KernelBizGateway;
use Sandadmin\Infra\Mcp\Biz\OrgActorSource;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Mcp\DbalTokenVerifier;
use Sandadmin\Infra\Mcp\LogAuditSink;
use Sandadmin\Infra\Mcp\WindowRateLimiter;
// SAND-DEV-BEGIN
use Sandadmin\Infra\Mcp\Dev\DevCatalog;
use Sandadmin\Infra\Mcp\DevTokenVerifier;
use Sandadmin\Infra\Mcp\McpGate;
// SAND-DEV-END
use Sandadmin\Infra\Stream\MemoryStreamWriter;
use support\Request;
use support\Response;
use Webman\Route;

/**
 * MCP 端点（POST /api/admin/mcp，无状态 Streamable HTTP）。
 * 生产身份是 sand_system_api_token 机器令牌；开发构建另允许本机 dev 令牌，
 * dev 面仍要求回环对端、无转发头、Origin 本机白名单，缺一即当端点不存在（404）。
 * 凭据 → 限流 → SDK 协议层 → McpKernel 收口（权限码/三档/幂等/审计）。
 */
final class McpController
{
    /**
     * 流式写出接线点（U-3：MCP 输出统一走 StreamWriterInterface）。
     * 当前是无状态 Streamable HTTP 的单次 JSON 响应，默认 MemoryStreamWriter
     * 即「缓冲取回」的非流式路径；升级到 SSE 传输时换注入 SseStreamWriter，
     * 本方法与协议层调用面不变。
     */
    private readonly StreamWriterInterface $streamWriter;

    private readonly RequestContextStore $contexts;

    private readonly ?CredentialVerifier $verifier;

    public function __construct(
        ?StreamWriterInterface $streamWriter = null,
        ?RequestContextStore $contexts = null,
        ?CredentialVerifier $verifier = null,
    ) {
        $this->streamWriter = $streamWriter ?? new MemoryStreamWriter();
        $this->contexts = $contexts ?? new RequestContextStore();
        $this->verifier = $verifier;
    }

    public function streamWriter(): StreamWriterInterface
    {
        return $this->streamWriter;
    }

    public function handle(Request $request): Response
    {
        $devEnabled = false;
        // SAND-DEV-BEGIN
        $devEnabled = DevTokenVerifier::configured();
        if ($devEnabled && !McpGate::remoteAllowed($request)) {
            return $this->plain(404, 'Not Found');
        }
        $origin = $request->header('origin');
        if ($devEnabled && !McpGate::originAllowed(is_string($origin) ? $origin : null)) {
            return $this->json(403, ErrorCodeRegistry::MCP_ORIGIN_REJECTED, 'Origin 不在本机白名单');
        }
        // SAND-DEV-END
        $authorization = $request->header('authorization');
        $token = $this->bearerToken(is_string($authorization) ? $authorization : null);
        $identity = $token === null ? null : $this->verifyCredential($token, $devEnabled);
        if ($identity === null) {
            return $this->json(401, ErrorCodeRegistry::MCP_UNAUTHORIZED, '凭据无效或未配置')
                ->withHeader('WWW-Authenticate', 'Bearer realm="mcp"');
        }
        $requestId = $this->contexts->ensure($request)->requestId;
        $limiter = new WindowRateLimiter();
        $window = self::intConfig('mcp.dev.window_seconds', 60);
        if (!$limiter->hit('mcp:credential:' . $identity->credential, self::intConfig('mcp.dev.credential_limit', 60), $window)) {
            return $this->json(429, ErrorCodeRegistry::MCP_RATE_LIMITED, '调用频率超限，稍后再试');
        }
        $kernel = new McpKernel(
            $identity,
            $limiter,
            new LogAuditSink(\support\Log::channel('security')),
            $requestId,
            ClientIpResolver::clientIp($request),
            self::intConfig('mcp.dev.tool_limit', 30),
            $window,
        );
        $specs = $this->specs();

        return $this->withinSingleOrg($requestId, static function () use ($specs, $kernel, $request, $identity): Response {
            $transport = (new McpServerFactory(
                'sandadmin',
                '1.x',
                new \Sandadmin\Infra\Log\SdkQuietLogger(\support\Log::channel('default')),
            ))->build(new ToolCatalog($specs), $kernel);

            return McpHttpBridge::fromPsr7(
                $transport->handle(McpHttpBridge::toPsr7($request, $identity)),
            );
        });
    }

    /**
     * MCP 不走 v1 组织中间件；1.x 宿主是固定单组织，机器工具仍必须在同一
     * fail-closed 组织上下文里创建连接。上下文只活这一次协议调用。
     *
     * @param \Closure(): Response $work
     */
    private function withinSingleOrg(string $requestId, \Closure $work): Response
    {
        $store = new OrgContextStore();
        if ($store->has()) {
            throw new \RuntimeException('organization context is already bound');
        }
        $context = new SingleRequestContext(new SingleOrgContext(), $requestId);
        $store->set($context);
        try {
            return $work->__invoke();
        } finally {
            $context->clear();
            $store->clear();
        }
    }

    /**
     * 工具清单 = 开发期工具 + 业务工具（v1 接口映射）。
     * 业务工具的 BizKernel 延迟求值，库不可用时单个工具回 INTERNAL_ERROR，
     * 不影响 tools/list 与其余工具。
     *
     * @return list<\Sandadmin\Domain\Mcp\ToolSpec>
     */
    private function specs(): array
    {
        $gateway = new KernelBizGateway(BizKernel::fromWebman(...), new OrgActorSource());

        $business = BusinessCatalog::specs($gateway);
        $specs = $business;
        // SAND-DEV-BEGIN
        if (DevTokenVerifier::configured()) {
            $specs = [...$this->devSpecs(), ...$business];
        }
        // SAND-DEV-END

        return $specs;
    }

    // SAND-DEV-BEGIN
    /** @return list<\Sandadmin\Domain\Mcp\ToolSpec> */
    private function devSpecs(): array
    {
        $serverRoot = base_path();
        $repoRoot = dirname($serverRoot);
        $timeout = self::intConfig('mcp.dev.test_timeout', 120);
        $gateTimeout = self::intConfig('mcp.dev.gate_timeout', 180);

        return DevCatalog::specs(
            $serverRoot,
            $repoRoot,
            runtime_path('logs'),
            [
                $serverRoot . '/plugin/sandadmin/basic/contracts/ModelInterface.php',
                $serverRoot . '/plugin/sandadmin/basic/contracts/LogicInterface.php',
            ],
            self::routeReader(...),
            $timeout,
            $gateTimeout,
        );
    }

    /** @return list<array{methods: list<string>, path: string, callback: string}> */
    private static function routeReader(): array
    {
        $routes = [];
        foreach (Route::getRoutes() as $route) {
            $methods = [];
            foreach ($route->getMethods() as $method) {
                if (is_string($method)) {
                    $methods[] = strtoupper($method);
                }
            }
            $routes[] = [
                'methods' => $methods,
                'path' => $route->getPath(),
                'callback' => self::callbackName($route->getCallback()),
            ];
        }

        return $routes;
    }

    private static function callbackName(mixed $callback): string
    {
        if (is_array($callback) && count($callback) === 2) {
            [$class, $method] = $callback;
            $className = is_object($class) ? $class::class : (is_string($class) ? $class : get_debug_type($class));

            return $className . '::' . (is_string($method) ? $method : get_debug_type($method));
        }
        if ($callback instanceof \Closure) {
            return 'closure';
        }

        return is_string($callback) ? $callback : get_debug_type($callback);
    }
    // SAND-DEV-END

    /** config() 返回 mixed；非整数或数值串一律回落默认值，配置写坏也不改语义。 */
    private static function intConfig(string $key, int $default): int
    {
        $value = config($key);
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }

        return $default;
    }

    private function verifyCredential(string $token, bool $devEnabled): ?\Sandadmin\Domain\Mcp\McpIdentity
    {
        // SAND-DEV-BEGIN
        if ($devEnabled) {
            $identity = (new DevTokenVerifier())->verify($token);
            if ($identity !== null) {
                return $identity;
            }
        }
        // SAND-DEV-END
        if ($this->verifier !== null) {
            return $this->verifier->verify($token);
        }
        try {
            $database = ProcessDatabase::fromWebman();
            if ($database === null) {
                return null;
            }

            return DbalTokenVerifier::fromConnection($database->dbal())->verify($token);
        } catch (\Throwable) {
            return null;
        }
    }

    private function bearerToken(?string $header): ?string
    {
        if (!is_string($header) || !str_starts_with($header, 'Bearer ')) {
            return null;
        }
        $token = trim(substr($header, 7));

        return $token === '' ? null : $token;
    }

    private function plain(int $status, string $body): Response
    {
        return new Response($status, ['Content-Type' => 'text/plain; charset=utf-8'], $body);
    }

    private function json(int $status, string $code, string $message): Response
    {
        return new Response($status, ['Content-Type' => 'application/json; charset=utf-8'], json_encode(
            ['code' => $code, 'message' => $message],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        ));
    }
}
