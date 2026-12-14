<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http\Middleware;

use Sandadmin\Application\Error\ErrorText;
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
use Sandadmin\Http\RequestPayload;
use Sandadmin\Infra\Db\ProcessDatabase;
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
        '/api/admin/v1/me/mfa/enrollments/confirm',
        '/api/admin/v1/auth/sudo',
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
        $payload = RequestPayload::values($request);
        $ticketAccount = self::isRecoveryPasswordPath($request->path()) ? $this->recoveryTicketAccount($payload) : null;
        try {
            if ($sessionPrincipal) {
                $sessionAccount = ($this->sessionAccountOf)($request);
            }
            $account = $sessionPrincipal ? $sessionAccount : self::accountOf($payload);
            if ($ticketAccount !== null) {
                $account = $ticketAccount;
            }
            $account = self::bucketedAccount($request->path(), $account);
            $decision = $this->guardInstance()->inspect($account, $ip);
        } catch (\Throwable $error) {
            error_log('登录保护检查失败 ' . $error::class . ': ' . $error->getMessage());
            return $this->reject($request, 503, ErrorText::detail('login_guard_unavailable'), 5);
        }
        if (!$decision->allowed) {
            return $this->reject($request, 429, ErrorText::detail('login_guard_limited'), max(1, $decision->retryAfterSeconds));
        }

        $response = $this->downstream($request, $handler);
        if ($sessionPrincipal) {
            // 改密接口的对象必须是下游认证出的会话本人；请求体里的 username
            // 只是客户端输入，不能用来清零或污染其他账号的失败计数。
            $user = $this->contexts->get()?->user;
            $account = $user instanceof AuthenticatedUser ? $user->id : $sessionAccount;
            $account = self::bucketedAccount($request->path(), $account === null ? null : (string) $account);
        } elseif ($ticketAccount !== null) {
            // 找回改密只按服务端票据反查到的用户记账；请求体不能冒充他人清零。
            $account = self::bucketedAccount($request->path(), $ticketAccount);
        }
        $outcome = $this->attemptOutcome($request->path(), $response);
        if ($outcome === 'success' && !$sessionPrincipal && $ticketAccount === null) {
            // 登录成功清零只认服务端新会话反查到的用户。请求体账号只是声明，
            // 攻击者不能用别人的账号名提交自己的正确口令来清掉别人的失败计数。
            $account = self::bucketedAccount($request->path(), $this->verifiedLoginAccount($response, self::accountOf($payload)));
        }
        if ($outcome === 'ignore') {
            return $response;
        }

        if ($outcome === 'failure') {
            try {
                $this->guardInstance()->recordFailure($account, $ip);
            } catch (\Throwable $error) {
                error_log('登录保护失败记账失败 ' . $error::class . ': ' . $error->getMessage());
                return $this->reject($request, 503, ErrorText::detail('login_guard_unavailable'), 5);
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

    /** @return 'failure'|'success'|'ignore' */
    private function attemptOutcome(string $path, Response $response): string
    {
        $status = $response->getStatusCode();
        $body = json_decode((string) $response->rawBody(), true);
        $body = is_array($body) ? $body : null;
        if ($this->isSuccess($path, $status, $body, $response)) {
            return 'success';
        }
        // 401 的状态语义本身就是认证失败；403 可能是普通授权拒绝，
        // 只有响应码明确属于凭证错误分桶时才计入防爆破。
        if ($status === 401 || $this->hasCredentialCode($body)) {
            return 'failure';
        }
        if ($status === 422
            && is_array($body)
            && ($body['code'] ?? null) === 'VALIDATION_FAILED'
            && self::hasFailureField($path, $body['fields'] ?? null)) {
            return 'failure';
        }
        // legacy 登录面用数字业务码表达凭证失败；只在这些路由识别，
        // 普通数字信封不会被误计入防爆破。
        if (in_array($path, ['/core/login', '/api/auth/login', '/api/auth/captcha/verify'], true)
            && is_array($body)
            && in_array($body['code'] ?? null, [400, 4001, 4002], true)) {
            return 'failure';
        }

        return 'ignore';
    }

    /** @param null|array<array-key, mixed> $body */
    private function isSuccess(string $path, int $status, ?array $body, Response $response): bool
    {
        if (!in_array($status, [200, 201], true) || !is_array($body)) {
            return false;
        }
        if (($body['code'] ?? null) === ErrorCodeRegistry::OK) {
            return true;
        }
        if (($body['code'] ?? null) !== 200) {
            return false;
        }
        if (in_array($path, ['/api/auth/login'], true)) {
            return self::sessionCookieToken($response) !== null;
        }
        if ($path !== '/core/login') {
            return false;
        }
        $data = $body['data'] ?? null;

        return is_array($data) && (isset($data['access_token']) || isset($data['token']));
    }

    /** @param null|array<array-key, mixed> $body */
    private function hasCredentialCode(?array $body): bool
    {
        if (!is_array($body) || !is_string($body['code'] ?? null)) {
            return false;
        }

        return in_array($body['code'], [
            'UNAUTHENTICATED',
            'SESSION_EXPIRED',
            'CREDENTIAL_INVALID',
            'PASSWORD_INVALID',
            'CAPTCHA_INVALID',
            'MFA_INVALID',
            'RECOVERY_CODE_INVALID',
            'SUDO_INVALID',
        ], true);
    }

    private static function hasFailureField(string $path, mixed $fields): bool
    {
        if (!is_array($fields)) {
            return false;
        }
        foreach (self::failureFields($path) as $field) {
            if (array_key_exists($field, $fields) && $fields[$field] !== [] && $fields[$field] !== '') {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function failureFields(string $path): array
    {
        if (str_contains($path, '/password/change')) {
            return ['old_password'];
        }
        if (str_contains($path, '/captcha/verify')) {
            return ['captcha', 'challenge', 'code'];
        }
        if (str_contains($path, '/recovery/verifications')) {
            return ['verification_code', 'recovery_code', 'token', 'code'];
        }
        if (str_contains($path, '/recovery/password')) {
            return ['verification_code', 'recovery_code', 'token'];
        }
        if (str_contains($path, '/mfa/')) {
            return ['mfa_code', 'totp_code', 'recovery_code', 'code'];
        }
        if (str_contains($path, '/sudo')) {
            return ['sudo_password', 'current_password', 'password', 'code'];
        }
        if (str_contains($path, '/login')) {
            return ['password', 'captcha', 'code'];
        }

        return [];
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
            throw new \RuntimeException(ErrorText::detail('login_guard_response_invalid'));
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
            self::assertSingleWorker();
            $store = new MemoryGuardStore(null, self::positive($config['memory_max_entries'] ?? 10000, 10000));

            return new LoginGuard($store, $policy);
        }
        if ($driver !== 'db') {
            throw new \RuntimeException(ErrorText::detail('login_guard_driver_invalid'));
        }
        $database = ProcessDatabase::fromWebman();
        if (!$database instanceof ProcessDatabase) {
            throw new \RuntimeException(ErrorText::detail('login_guard_database_missing'));
        }
        $retention = max(86400, $policy->windowSeconds + 3600);
        $store = new DatabaseGuardStore($database->dbal(), $policy->lockThreshold, $retention);

        return new LoginGuard($store, $policy);
    }

    private static function assertSingleWorker(): void
    {
        $count = function_exists('config') ? config('process.webman.count') : null;
        if (is_numeric($count) && (int) $count > 1) {
            throw new \RuntimeException(ErrorText::detail('login_guard_memory_multiple_workers'));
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

    private static function isRecoveryPasswordPath(string $path): bool
    {
        return $path === '/api/auth/recovery/password' || $path === '/api/admin/v1/auth/recovery/password';
    }

    /** @param array<string, mixed> $payload */
    private function recoveryTicketAccount(array $payload): ?string
    {
        $token = $payload['token'] ?? null;
        if (!is_string($token) || preg_match('/^[0-9a-f]{64}$/', trim($token)) !== 1) {
            return null;
        }
        try {
            $database = ProcessDatabase::fromWebman();
            if (!$database instanceof ProcessDatabase) {
                return null;
            }
            $userId = $database->dbal()->fetchOne(
                'SELECT user_id FROM sand_system_recovery_ticket WHERE token_hash = :hash',
                ['hash' => hash('sha256', trim($token))],
            );

            return is_numeric($userId) && (int) $userId > 0 ? (string) (int) $userId : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** 从下游登录成功响应里的新会话令牌反查用户；查不到就绝不清零。 */
    private function verifiedLoginAccount(Response $response, ?string $submittedAccount): ?string
    {
        $body = json_decode((string) $response->rawBody(), true);
        if (!is_array($body)) {
            return null;
        }
        $data = $body['data'] ?? null;
        $token = null;
        if (is_array($data)) {
            foreach (['access_token', 'token'] as $field) {
                if (is_string($data[$field] ?? null)) {
                    $token = trim((string) $data[$field]);
                    break;
                }
            }
        }
        if ($token === null) {
            $token = self::sessionCookieToken($response);
        }
        if ($token === null || preg_match('/^[0-9a-f]{64}$/', $token) !== 1) {
            return null;
        }
        try {
            $database = ProcessDatabase::fromWebman();
            if (!$database instanceof ProcessDatabase) {
                return null;
            }
            $row = $database->dbal()->fetchAssociative(
                'SELECT u.username, u.phone FROM sand_system_session s'
                . ' JOIN sand_system_user u ON u.id = s.user_id AND u.status = 1 AND u.delete_time IS NULL'
                . ' WHERE s.token_hash = :hash AND s.revoked_time IS NULL AND s.expire_time > CURRENT_TIMESTAMP',
                ['hash' => hash('sha256', $token)],
            );
            if (!is_array($row) || $submittedAccount === null) {
                return null;
            }
            $username = self::accountOf(['username' => $row['username'] ?? '']);
            $phone = self::accountOf(['username' => $row['phone'] ?? '']);
            if ($submittedAccount === $username || $submittedAccount === $phone) {
                return $submittedAccount;
            }

            return null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** 登录成功令牌只经 HttpOnly Cookie 下发；清计数时从响应头反查，正文不再可读。 */
    private static function sessionCookieToken(Response $response): ?string
    {
        $headers = [];
        foreach (['Set-Cookie', 'set-cookie'] as $name) {
            $value = $response->getHeader($name);
            if (is_string($value)) {
                $headers[] = $value;
            } elseif (is_array($value)) {
                foreach ($value as $item) {
                    if (is_string($item)) {
                        $headers[] = $item;
                    }
                }
            }
        }
        foreach ($headers as $header) {
            if (preg_match('/(?:^|;)\s*sandadmin_session=([0-9a-f]{64})(?:;|$)/', $header, $match) === 1) {
                return $match[1];
            }
        }

        return null;
    }

    private static function usesSessionPrincipal(string $path): bool
    {
        return in_array($path, [
            '/api/auth/password/change',
            '/api/admin/v1/auth/password/change',
                '/api/admin/v1/auth/sudo',
            '/api/admin/v1/me/mfa/enrollments/confirm',
        ], true);
    }

    /** 登录、找回和已登录敏感验证分桶计数；跨流程不能互相清零或共享冷却。 */
    private static function bucketedAccount(string $path, ?string $account): ?string
    {
        if ($account === null || $account === '') {
            return null;
        }
        if (str_contains($path, '/recovery/')) {
            return 'recovery:' . $account;
        }
        if (str_contains($path, '/password/change') || str_contains($path, '/sudo') || str_contains($path, '/mfa/')) {
            return 'session:' . $account;
        }

        return 'login:' . $account;
    }

    /** @param array<string, mixed> $payload */
    private static function accountOf(array $payload): ?string
    {
        $raw = $payload['username'] ?? $payload['account'] ?? '';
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
