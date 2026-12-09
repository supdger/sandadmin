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
use Sandadmin\Domain\Mcp\McpIdentity;
use Sandadmin\Domain\Stream\StreamWriterInterface;
use Sandadmin\Domain\Tenancy\OrgContextException;
use Sandadmin\Domain\Tenancy\OrgContextInterface;
use Sandadmin\Domain\Tenancy\OrgKeyException;
use Sandadmin\Domain\Tenancy\OrgKeyGuard;
use Sandadmin\Domain\Tenancy\OrgResolutionInput;
use Sandadmin\Domain\Tenancy\ShardResolverInterface;
use Sandadmin\Domain\Tenancy\SingleRequestContext;
use Sandadmin\Domain\Tenancy\TenantContextProviderInterface;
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
use Psr\Container\ContainerInterface;
use Sandadmin\Infra\Stream\MemoryStreamWriter;
use support\Container;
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
        private readonly ?TenantContextProviderInterface $orgProvider = null,
        private readonly ?ShardResolverInterface $shards = null,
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
        try {
            $orgContext = $this->bindMachineOrg($identity, $request, $requestId);
        } catch (OrgContextException $error) {
            return $this->json($error->httpStatus(), $error->errorCode(), $error->getMessage());
        }
        try {
            $transport = (new McpServerFactory(
                'sandadmin',
                '1.x',
                new \Sandadmin\Infra\Log\SdkQuietLogger(\support\Log::channel('default')),
            ))->build(new ToolCatalog($specs), $kernel);

            return McpHttpBridge::fromPsr7(
                $transport->handle(McpHttpBridge::toPsr7($request, $identity)),
            );
        } finally {
            $this->clearSingleOrg($orgContext);
        }
    }

    /**
     * MCP 不走 v1 组织中间件，必须在这里走同一个 provider 接缝完成成员、
     * 启停与越权校验；机器主体落不到用户或 provider 给不出组织时直接拒绝。
     */
    private function bindMachineOrg(McpIdentity $identity, Request $request, string $requestId): SingleRequestContext
    {
        $store = new OrgContextStore();
        if ($store->has()) {
            throw new \RuntimeException('organization context is already bound');
        }
        $userId = $this->machineUserId($identity);
        if ($userId === null) {
            throw OrgContextException::forbidden();
        }
        $org = $this->tenantProvider()->resolveOrg(new OrgResolutionInput(
            $this->requestedOrgId($request),
            $userId,
            $requestId,
        ));
        $this->assertTrustworthyOrg($org);
        $context = new SingleRequestContext($org, $requestId);
        if ($this->shardResolver()->shardKeyOf($context) !== $org->shardKey()) {
            throw OrgContextException::invalid();
        }
        $store->set($context);

        return $context;
    }

    private function machineUserId(McpIdentity $identity): ?string
    {
        if (preg_match('/^user:([1-9]\d*)$/', $identity->subject, $match) === 1) {
            return (string) (int) $match[1];
        }
        // 开发面历史主体是用户名；用数据库账号行换出真实用户号，不让无法
        // 绑定组织成员关系的伪主体进入业务工具。
        $database = ProcessDatabase::fromWebman();
        if (!$database instanceof ProcessDatabase) {
            return null;
        }
        try {
            $row = $database->dbal()->fetchOne(
                'SELECT id FROM sand_system_user WHERE lower(username) = lower(:name) AND status = 1 AND delete_time IS NULL',
                ['name' => $identity->subject],
            );

            return is_numeric($row) ? (string) (int) $row : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function requestedOrgId(Request $request): ?int
    {
        $raw = $request->header('x-org-id');
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }
        $raw = trim($raw);
        if (preg_match('/\A[1-9][0-9]{0,18}\z/', $raw) !== 1) {
            throw OrgContextException::invalid();
        }

        return (int) $raw;
    }

    private function assertTrustworthyOrg(OrgContextInterface $org): void
    {
        if ($org->orgId() === null) {
            throw OrgContextException::required();
        }
        try {
            if ($this->shardResolver()->connectionNameOf($org->shardKey()) === '') {
                throw OrgContextException::invalid();
            }
            OrgKeyGuard::assertCachePrefix($org->cachePrefix());
            OrgKeyGuard::assertStoragePrefix($org->storagePrefix());
        } catch (OrgKeyException|\InvalidArgumentException $error) {
            throw OrgContextException::invalid($error);
        }
    }

    private function tenantProvider(): TenantContextProviderInterface
    {
        if ($this->orgProvider instanceof TenantContextProviderInterface) {
            return $this->orgProvider;
        }
        try {
            $container = Container::instance();
            if (!$container instanceof ContainerInterface) {
                throw new \RuntimeException('host container shape invalid');
            }
            $candidate = $container->get(TenantContextProviderInterface::class);
            if ($candidate instanceof TenantContextProviderInterface) {
                return $candidate;
            }
        } catch (\Throwable) {
            // 容器故障和显式拒绝都不能回落到固定组织。
        }

        throw OrgContextException::unavailable();
    }

    private function shardResolver(): ShardResolverInterface
    {
        if ($this->shards instanceof ShardResolverInterface) {
            return $this->shards;
        }
        try {
            $container = Container::instance();
            if (!$container instanceof ContainerInterface) {
                throw new \RuntimeException('host container shape invalid');
            }
            $candidate = $container->get(ShardResolverInterface::class);
            if ($candidate instanceof ShardResolverInterface) {
                return $candidate;
            }
        } catch (\Throwable) {
            // 容器故障和显式拒绝都不能回落到固定分片。
        }

        throw OrgContextException::unavailable();
    }

    private function clearSingleOrg(SingleRequestContext $context): void
    {
        $context->clear();
        (new OrgContextStore())->clear();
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
