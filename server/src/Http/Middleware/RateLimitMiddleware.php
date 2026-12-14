<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http\Middleware;

use Sandadmin\Application\Error\ErrorBody;
use Sandadmin\Application\Security\ClientIpBucket;
use Sandadmin\Application\Security\ClientIpResolver;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Security\RateLimitStore;
use Sandadmin\Http\JsonErrorResponse;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Security\DatabaseLimitStore;
use Sandadmin\Infra\Security\RedisLimitStore;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\MiddlewareInterface;

/**
 * 登录与公开认证端点的共享计数限流。第一批覆盖现有 /core 登录、验证码、
 * 及预留 /api/auth 登录/验证码/找回路径；健康探针按契约不查库、不查 Redis，
 * 故不在本批计数面内。每条命中请求先计全局公开桶，安全端点
 * 再计自己的敏感桶；账号失败软阈值/验证码票据属后续登录链，本批只按既定公开阈值限速。
 * 本批覆盖端点全是安全敏感公开面，存储不可用时 fail-closed。
 */
final class RateLimitMiddleware implements MiddlewareInterface
{
    /** @var list<string> */
    private const LOGIN_PATHS = [
        '/core/login',
        '/api/auth/login',
        '/api/admin/v1/auth/login',
        '/api/iam/v1/auth/login',
        '/api/iam/v1/auth/portal-login',
    ];

    /** @var list<string> */
    private const CAPTCHA_PATHS = [
        '/core/captcha',
        '/api/auth/captcha',
        '/api/auth/captcha/verify',
        '/api/admin/v1/auth/captcha',
        '/api/admin/v1/auth/captcha/verify',
    ];

    /** worker 级共享计数存储；只在首次命中时 lazy 绑定，不保存请求状态。 */
    private ?RateLimitStore $store;

    /** @var array<string, mixed> */
    private readonly array $rules;

    /** @var \Closure(Request): string */
    private readonly \Closure $ipOf;

    private readonly JsonErrorResponse $json;

    private readonly RequestContextStore $contexts;

    /**
     * @param null|array<string, mixed> $rules
     * @param null|\Closure(Request): string $ipOf
     */
    public function __construct(
        ?RateLimitStore $store = null,
        ?array $rules = null,
        ?\Closure $ipOf = null,
    ) {
        $this->store = $store;
        $this->rules = $rules ?? self::configRules();
        $this->ipOf = $ipOf ?? static fn (Request $request): string => ClientIpResolver::clientIp($request);
        $this->json = new JsonErrorResponse();
        $this->contexts = new RequestContextStore();
    }

    public function process(Request $request, callable $handler): Response
    {
        $group = self::groupOf($request->path());
        if ($group === null || strtoupper($request->method()) === 'OPTIONS') {
            return $this->downstream($request, $handler);
        }

        $ip = ClientIpBucket::normalize(($this->ipOf)($request));
        try {
            $store = $this->storeInstance();
        } catch (\Throwable $error) {
            return $this->reject($request, 503, '限流服务暂时不可用，请稍后再试', 5);
        }

        $publicRule = $this->ipRule('public');
        $public = $this->hit(
            $request,
            $store,
            'ip',
            'public|ip:' . $ip,
            $publicRule['limit'],
            $publicRule['window'],
        );
        if ($public instanceof Response) {
            return $public;
        }

        if ($group === 'captcha') {
            $rule = $this->captchaRule($request->path());
            $result = $this->hit(
                $request,
                $store,
                'ip',
                'endpoint:' . strtoupper($request->method()) . ' ' . $request->path() . '|ip:' . $ip,
                $rule['limit'],
                $rule['window'],
            );
            if ($result instanceof Response) {
                return $result;
            }
        }

        if ($group === 'login' || $group === 'recovery') {
            $rule = $this->loginRule();
            $result = $this->hit(
                $request,
                $store,
                'ip',
                $group . '|ip:' . $ip,
                $rule['ip_limit'],
                $rule['ip_window'],
            );
            if ($result instanceof Response) {
                return $result;
            }
            $account = self::accountOf($request);
            if ($account !== null) {
                $result = $this->hit(
                    $request,
                    $store,
                    'account',
                    $group . '|account:' . $account,
                    $rule['account_limit'],
                    $rule['account_window'],
                );
                if ($result instanceof Response) {
                    return $result;
                }
            }
        }

        return $this->downstream($request, $handler);
    }

    /** 存储实例是 worker 级服务，不按请求反复建连接；首次命中公开面时 lazy 建。 */
    private function storeInstance(): RateLimitStore
    {
        if ($this->store === null) {
            $this->store = self::defaultStore();
        }

        return $this->store;
    }

    /** @return true|Response true 表示允许，Response 表示已短路 */
    private function hit(
        Request $request,
        RateLimitStore $store,
        string $kind,
        string $subject,
        int $limit,
        int $windowSeconds,
    ): true|Response {
        try {
            $decision = $store->hit($kind, $subject, $limit, $windowSeconds);
        } catch (\Throwable $error) {
            return $this->reject($request, 503, '限流服务暂时不可用，请稍后再试', 5);
        }
        if (!$decision->allowed) {
            return $this->reject($request, 429, '请求太频繁，请稍后再试', max(1, $decision->retryAfterSeconds));
        }

        return true;
    }

    /** 429 走契约错误壳；503 是存储故障的入口层短路，不声明业务数据。 */
    private function reject(Request $request, int $status, string $message, int $retryAfter): Response
    {
        if ($status === 429) {
            $context = $this->contexts->ensure($request);
            $body = new ErrorBody($status, ErrorCodeRegistry::RATE_LIMITED, $message, [], $context->requestId);
            $response = $this->json->fromBody($body);
        } else {
            $encoded = json_encode([
                'code' => $status,
                'message' => $message,
                'data' => null,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $response = new Response($status, ['Content-Type' => 'application/json; charset=utf-8'], $encoded);
        }

        return $response->withHeader('Retry-After', (string) max(1, $retryAfter));
    }

    /** @param callable(Request): mixed $handler */
    private function downstream(Request $request, callable $handler): Response
    {
        $response = ($handler)($request);
        if (!$response instanceof Response) {
            throw new \RuntimeException('限流中间件下游必须返回 Response');
        }

        return $response;
    }

    private static function groupOf(string $path): ?string
    {
        if (in_array($path, self::LOGIN_PATHS, true)) {
            return 'login';
        }
        if (in_array($path, self::CAPTCHA_PATHS, true)) {
            return 'captcha';
        }
        if (str_starts_with($path, '/api/auth/recovery/')
            || str_starts_with($path, '/api/admin/v1/auth/recovery/')
            || str_starts_with($path, '/api/iam/v1/auth/password-reset/')
        ) {
            return 'recovery';
        }

        return null;
    }

    /** @return array{limit: int, window: int} */
    private function ipRule(string $name): array
    {
        $row = $this->rules[$name] ?? [];
        if (!is_array($row)) {
            $row = [];
        }

        return [
            'limit' => max(1, is_int($row['ip_limit'] ?? null) ? $row['ip_limit'] : 1),
            'window' => max(1, is_int($row['ip_window_seconds'] ?? null) ? $row['ip_window_seconds'] : 60),
        ];
    }

    /** @return array{limit: int, window: int} */
    private function captchaRule(string $path): array
    {
        $rule = $this->ipRule('captcha');
        if (!str_ends_with($path, '/verify')) {
            return $rule;
        }
        $row = $this->rules['captcha'] ?? [];
        if (!is_array($row)) {
            return $rule;
        }
        $limit = is_int($row['verify_ip_limit'] ?? null) ? $row['verify_ip_limit'] : 20;

        return ['limit' => max(1, $limit), 'window' => $rule['window']];
    }

    /** @return array{ip_limit: int, ip_window: int, account_limit: int, account_window: int} */
    private function loginRule(): array
    {
        $row = $this->rules['login'] ?? [];
        if (!is_array($row)) {
            $row = [];
        }

        return [
            'ip_limit' => max(1, is_int($row['ip_limit'] ?? null) ? $row['ip_limit'] : 10),
            'ip_window' => max(1, is_int($row['ip_window_seconds'] ?? null) ? $row['ip_window_seconds'] : 60),
            'account_limit' => max(1, is_int($row['account_limit'] ?? null) ? $row['account_limit'] : 20),
            'account_window' => max(1, is_int($row['account_window_seconds'] ?? null) ? $row['account_window_seconds'] : 3600),
        ];
    }

    /**
     * 账号限流键只做计数归一，不做存在性判断：去首尾空白与零宽字符、
     * Unicode 环境可用时做 NFC，再小写；空值不进账号桶。
     */
    private static function accountOf(Request $request): ?string
    {
        if (in_array($request->path(), ['/api/iam/v1/auth/login', '/api/iam/v1/auth/portal-login'], true)
            || str_starts_with($request->path(), '/api/iam/v1/auth/password-reset/')
        ) {
            $account = self::normalizedAccount(self::iamField($request, 'login_name'));
            if ($account === null) {
                return null;
            }
            $tenant = self::normalizedAccount(self::iamField($request, 'tenant_code')) ?? '';

            return 'iam:' . $tenant . ':' . $account;
        }
        $raw = $request->post('username', $request->post('account', ''));

        return self::normalizedAccount($raw);
    }

    private static function normalizedAccount(mixed $raw): ?string
    {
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

    private static function iamField(Request $request, string $name): mixed
    {
        $posted = $request->post();
        if (is_array($posted) && $posted !== []) {
            return $posted[$name] ?? null;
        }
        $decoded = json_decode($request->rawBody(), true);
        if (!is_array($decoded)) {
            return null;
        }

        return $decoded[$name] ?? null;
    }

    /** @return array<string, mixed> */
    private static function configRules(): array
    {
        $config = function_exists('config') ? config('rate_limit') : null;

        if (!is_array($config)) {
            return [];
        }
        $rules = [];
        foreach ($config as $name => $value) {
            if (is_string($name)) {
                $rules[$name] = $value;
            }
        }

        return $rules;
    }

    private static function defaultStore(): RateLimitStore
    {
        $config = self::configRules();
        $driver = is_string($config['driver'] ?? null) ? $config['driver'] : 'db';
        if ($driver === 'redis') {
            $prefix = is_string($config['redis_prefix'] ?? null) ? $config['redis_prefix'] : 'sand:rate-limit:';

            return new RedisLimitStore(null, $prefix);
        }
        if ($driver !== 'db') {
            throw new \RuntimeException('限流驱动配置不正确');
        }
        $registry = ConnectionRegistry::fromWebman();
        if (!$registry instanceof ConnectionRegistry) {
            throw new \RuntimeException('database rate-limit driver requires a named connection registry');
        }

        return new DatabaseLimitStore($registry->host());
    }
}
