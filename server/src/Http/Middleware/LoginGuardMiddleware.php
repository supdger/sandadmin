<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http\Middleware;

use Sandadmin\Application\Error\ErrorBody;
use Sandadmin\Application\Security\ClientIpBucket;
use Sandadmin\Application\Security\ClientIpResolver;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Auth\AuthenticatedUser;
use Sandadmin\Domain\Security\GuardPolicy;
use Sandadmin\Domain\Security\LoginGuard;
use Sandadmin\Http\BizKernel;
use Sandadmin\Http\JsonErrorResponse;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Infra\Db\DbalConnection;
use Sandadmin\Infra\Security\DatabaseGuardStore;
use Sandadmin\Infra\Security\MemoryGuardStore;
use Sandadmin\Infra\Security\RedisGuardStore;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\MiddlewareInterface;

/**
 * 登录与敏感验证防爆破中间件。先查冷却/锁定，再按下游结果记账；
 * 认证失败写计数失败时按安全端点口径 fail-closed，不静默跳过。
 */
final class LoginGuardMiddleware implements MiddlewareInterface
{
    /** @var list<string> */
    private const PATHS = [
        '/core/login',
        '/api/auth/login',
        '/api/admin/v1/auth/login',
        '/api/auth/password/change',
        '/api/admin/v1/auth/password/change',
        '/api/auth/captcha/verify',
        '/api/admin/v1/auth/captcha/verify',
        '/api/auth/recovery/verifications',
        '/api/admin/v1/auth/recovery/verifications',
        '/api/auth/recovery/password',
        '/api/admin/v1/auth/recovery/password',
        '/api/auth/mfa/verify',
        '/api/admin/v1/auth/mfa/verify',
        '/api/auth/sudo/verify',
        '/api/admin/v1/auth/sudo/verify',
    ];

    /** @var list<string> */
    private readonly array $paths;

    /** @var \Closure(Request): string */
    private readonly \Closure $ipOf;

    /** @var \Closure(Request): ?string */
    private readonly \Closure $sessionAccountOf;

    private ?LoginGuard $guard;

    private readonly RequestContextStore $contexts;

    private readonly JsonErrorResponse $json;

    /**
     * @param null|list<string> $paths
     * @param null|\Closure(Request): string $ipOf
     * @param null|\Closure(Request): ?string $sessionAccountOf
     */
    public function __construct(
        ?LoginGuard $guard = null,
        ?array $paths = null,
        ?\Closure $ipOf = null,
        ?\Closure $sessionAccountOf = null,
    ) {
        // 防爆破存储 lazy 绑定：未命中敏感路径时不触碰数据库/Redis，
        // 未安装或存储配置缺失也不影响健康探针与普通 API 的安全响应头链。
        $this->guard = $guard;
        $this->paths = $paths ?? self::configuredPaths();
        $this->ipOf = $ipOf ?? static fn (Request $request): string => ClientIpResolver::clientIp($request);
        $this->sessionAccountOf = $sessionAccountOf ?? static function (Request $request): ?string {
            $kernel = BizKernel::fromWebman();
            $actor = $kernel?->principal->resolve($request);

            return $actor === null ? null : (string) $actor->userId;
        };
        $this->contexts = new RequestContextStore();
        $this->json = new JsonErrorResponse();
    }

    public function process(Request $request, callable $handler): Response
    {
        if (!$this->matches($request->path()) || strtoupper($request->method()) === 'OPTIONS') {
            return $this->downstream($request, $handler);
        }
        $sessionPrincipal = self::usesSessionPrincipal($request->path());
        $sessionAccount = null;
        $ip = ClientIpBucket::normalize(($this->ipOf)($request));
        try {
            if ($sessionPrincipal) {
                $sessionAccount = ($this->sessionAccountOf)($request);
            }
            $account = $sessionPrincipal ? $sessionAccount : self::accountOf($request);
            $decision = $this->guardInstance()->inspect($account, $ip);
        } catch (\Throwable $error) {
            return $this->reject($request, 503, '登录保护服务暂时不可用，请稍后再试', 5);
        }
        if (!$decision->allowed) {
            return $this->reject($request, 429, '失败次数过多，请稍后再试', max(1, $decision->retryAfterSeconds));
        }

        $response = $this->downstream($request, $handler);
        if ($sessionPrincipal) {
            // 改密接口的对象必须是下游认证出的会话本人；请求体里的 username
            // 只是客户端输入，不能用来清零或污染其他账号的失败计数。
            $user = $this->contexts->get()?->user;
            $account = $user instanceof AuthenticatedUser ? $user->id : $sessionAccount;
        }
        $failure = $this->isFailure($response);
        $success = !$failure && $response->getStatusCode() >= 200 && $response->getStatusCode() < 300;
        if (!$failure && !$success) {
            return $response;
        }

        if ($failure) {
            try {
                $this->guardInstance()->recordFailure($account, $ip);
            } catch (\Throwable $error) {
                return $this->reject($request, 503, '登录保护服务暂时不可用，请稍后再试', 5);
            }

            return $response;
        }

        try {
            $this->guardInstance()->recordSuccess($account, $ip);
        } catch (\Throwable $error) {
            // 下游已经成功签发新凭证或完成改密，不能把已提交结果改报成失败；
            // 清理失败只保留原冷却状态，记录后由过期淘汰兜底。
            error_log('登录保护成功清理失败 ' . $error::class);
        }

        return $response;
    }

    private function matches(string $path): bool
    {
        foreach ($this->paths as $pattern) {
            if ($pattern === $path) {
                return true;
            }
            if (str_ends_with($pattern, '*') && str_starts_with($path, substr($pattern, 0, -1))) {
                return true;
            }
        }

        return false;
    }

    private function isFailure(Response $response): bool
    {
        $status = $response->getStatusCode();
        if ($status === 401 || $status === 403) {
            return true;
        }
        if ($status < 400) {
            return false;
        }
        $body = json_decode((string) $response->rawBody(), true);
        if (!is_array($body) || !is_string($body['code'] ?? null)) {
            return false;
        }
        if ($status === 422) {
            $fields = $body['fields'] ?? null;
            $oldPassword = is_array($fields) ? ($fields['old_password'] ?? null) : null;

            return $body['code'] === 'VALIDATION_FAILED' && is_array($oldPassword) && $oldPassword !== [];
        }

        return in_array($body['code'], [
            'UNAUTHENTICATED',
            'MCP_UNAUTHORIZED',
            'SESSION_EXPIRED',
        ], true);
    }

    private function reject(Request $request, int $status, string $message, int $retryAfter): Response
    {
        $context = $this->contexts->ensure($request);
        $code = $status === 429 ? ErrorCodeRegistry::RATE_LIMITED : ErrorCodeRegistry::INTERNAL_ERROR;
        $body = new ErrorBody($status, $code, $message, [], $context->requestId);

        return $this->json->fromBody($body)->withHeader('Retry-After', (string) max(1, $retryAfter));
    }

    /** @param callable(Request): mixed $handler */
    private function downstream(Request $request, callable $handler): Response
    {
        $response = ($handler)($request);
        if (!$response instanceof Response) {
            throw new \RuntimeException('登录保护中间件下游必须返回 Response');
        }

        return $response;
    }

    private function guardInstance(): LoginGuard
    {
        return $this->guard ??= self::defaultGuard();
    }

    private static function defaultGuard(): LoginGuard
    {
        $config = function_exists('config') ? config('rate_limit.guard') : null;
        $config = is_array($config) ? $config : [];
        $policy = new GuardPolicy(
            self::positive($config['failure_threshold'] ?? 5, 5),
            self::positive($config['lock_threshold'] ?? 10, 10),
            self::positive($config['base_cooldown_seconds'] ?? 30, 30),
            self::positive($config['max_cooldown_seconds'] ?? 900, 900),
            self::positive($config['lock_seconds'] ?? 900, 900),
            self::positive($config['window_seconds'] ?? 3600, 3600),
        );
        $driver = is_string($config['driver'] ?? null) ? $config['driver'] : 'db';
        if ($driver === 'redis') {
            $store = new RedisGuardStore(null, self::text($config['redis_prefix'] ?? null, 'sand:login-guard:'));

            return new LoginGuard($store, $policy);
        }
        if ($driver === 'memory') {
            self::assertSingleWorker('防爆破');
            $store = new MemoryGuardStore(null, self::positive($config['memory_max_entries'] ?? 10000, 10000));

            return new LoginGuard($store, $policy);
        }
        if ($driver !== 'db') {
            throw new \RuntimeException('防爆破驱动配置不正确');
        }
        $database = function_exists('config') ? config('database.connections.pgsql') : null;
        if (!is_array($database)) {
            throw new \RuntimeException('数据库防爆破驱动缺少数据库配置');
        }
        $retention = max(86400, $policy->windowSeconds + 3600);
        $store = new DatabaseGuardStore(DbalConnection::connection($database), $policy->lockThreshold, $retention);

        return new LoginGuard($store, $policy);
    }

    private static function assertSingleWorker(string $label): void
    {
        $count = function_exists('config') ? config('process.webman.count') : null;
        if (is_numeric($count) && (int) $count > 1) {
            throw new \RuntimeException($label . ' memory 驱动只允许单 worker，多 worker 部署必须使用 db 或 redis');
        }
    }

    /** @return list<string> */
    private static function configuredPaths(): array
    {
        $config = function_exists('config') ? config('rate_limit.guard.paths') : null;
        if (!is_array($config)) {
            return self::PATHS;
        }
        $paths = [];
        foreach ($config as $path) {
            if (is_string($path) && $path !== '') {
                $paths[] = $path;
            }
        }

        return $paths === [] ? self::PATHS : $paths;
    }

    private static function positive(mixed $value, int $fallback): int
    {
        return is_int($value) && $value > 0 ? $value : $fallback;
    }

    private static function text(mixed $value, string $fallback): string
    {
        return is_string($value) && $value !== '' ? $value : $fallback;
    }

    private static function usesSessionPrincipal(string $path): bool
    {
        return $path === '/api/auth/password/change' || $path === '/api/admin/v1/auth/password/change';
    }

    private static function accountOf(Request $request): ?string
    {
        $raw = $request->post('username', $request->post('account', ''));
        if (!is_string($raw)) {
            return null;
        }
        $account = trim($raw);
        $account = preg_replace('/[\x{200B}\x{200C}\x{200D}\x{FEFF}]/u', '', $account) ?? $account;
        if (class_exists(\Normalizer::class)) {
            $normalized = \Normalizer::normalize($account, \Normalizer::FORM_C);
            if (is_string($normalized)) {
                $account = $normalized;
            }
        }
        $account = mb_strtolower($account);

        return $account === '' ? null : $account;
    }
}
