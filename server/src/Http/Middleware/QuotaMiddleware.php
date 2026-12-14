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
use Sandadmin\Domain\Security\RateAlgorithm;
use Sandadmin\Domain\Security\RateBackend;
use Sandadmin\Domain\Security\RateBucket;
use Sandadmin\Domain\Security\RateDimension;
use Sandadmin\Domain\Security\RateEngine;
use Sandadmin\Domain\Security\RateOutcome;
use Sandadmin\Domain\Security\RateRule;
use Sandadmin\Http\JsonErrorResponse;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Infra\Security\MemoryRateBackend;
use Sandadmin\Infra\Security\RedisRateBackend;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\MiddlewareInterface;

/**
 * 多维配额中间件。配置驱动、算法、维度与路由匹配都显式声明；
 * 存储故障按规则策略收敛：敏感端点默认拒绝，普通端点可配置放行。
 */
final class QuotaMiddleware implements MiddlewareInterface
{
    /** @var list<array{rule: RateRule, paths: list<string>, methods: list<string>, policy: string}> */
    private readonly array $rules;

    /** @var list<string> */
    private readonly array $excludes;

    private readonly string $driver;

    private readonly string $policy;

    private readonly int $memoryEntries;

    private readonly int $memoryIdle;

    /** @var \Closure(Request): string */
    private readonly \Closure $ipOf;

    private readonly RequestContextStore $contexts;

    private readonly JsonErrorResponse $json;

    private ?RateBackend $backend;

    /**
     * @param null|array<string, mixed> $config
     * @param null|\Closure(Request): string $ipOf
     */
    public function __construct(
        ?RateBackend $backend = null,
        ?array $config = null,
        ?\Closure $ipOf = null,
    ) {
        $config = $config ?? self::configValues();
        $this->rules = self::parseRules($config['rules'] ?? []);
        $this->excludes = self::excluded($config['excluded_paths'] ?? []);
        $this->driver = self::text($config['driver'] ?? 'redis', 'redis');
        $this->policy = ($config['failure_policy'] ?? 'closed') === 'open' ? 'open' : 'closed';
        $this->memoryEntries = self::positive($config['memory_max_entries'] ?? 10000, 10000);
        $this->memoryIdle = self::positive($config['memory_idle_seconds'] ?? 3600, 3600);
        $this->backend = $backend;
        $this->ipOf = $ipOf ?? static fn (Request $request): string => ClientIpResolver::clientIp($request);
        $this->contexts = new RequestContextStore();
        $this->json = new JsonErrorResponse();
    }

    public function process(Request $request, callable $handler): Response
    {
        if (strtoupper($request->method()) === 'OPTIONS') {
            return $this->downstream($request, $handler);
        }
        if ($this->isExcluded($request->path())) {
            return $this->downstream($request, $handler);
        }
        $matched = $this->matched($request);
        if ($matched === []) {
            return $this->downstream($request, $handler);
        }

        $buckets = [];
        foreach ($matched as $row) {
            $subject = $this->subject($row['rule']->dimension, $request);
            if ($subject === null) {
                continue;
            }
            $scope = $row['rule']->dimension === RateDimension::Route ? $row['paths'][0] : 'global';
            $buckets[] = new RateBucket($row['rule'], $subject, $scope);
        }
        if ($buckets === []) {
            return $this->downstream($request, $handler);
        }

        try {
            $engine = new RateEngine($this->backendInstance());
            $outcome = $engine->consume($buckets);
        } catch (\InvalidArgumentException $error) {
            // 驱动或 worker 拓扑属于部署错误，不能按“存储暂时故障”策略放行。
            return $this->reject($request, 503, ErrorText::detail('quota_config_unavailable'), 5, null);
        } catch (\Throwable $error) {
            if (!$this->mustClose($request->path(), $matched)) {
                return $this->downstream($request, $handler);
            }

            return $this->reject($request, 503, ErrorText::detail('quota_unavailable'), 5, null);
        }

        if (!$outcome->allowed) {
            return $this->reject($request, 429, ErrorText::forCode(ErrorCodeRegistry::RATE_LIMITED), max(1, $outcome->retryAfterSeconds), $outcome);
        }

        return $this->withRateHeaders($this->downstream($request, $handler), $outcome);
    }

    private function isExcluded(string $path): bool
    {
        foreach ($this->excludes as $pattern) {
            if (self::pathMatches($pattern, $path)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array{rule: RateRule, paths: list<string>, methods: list<string>, policy: string}> */
    private function matched(Request $request): array
    {
        $path = $request->path();
        $method = strtoupper($request->method());
        $matched = [];
        foreach ($this->rules as $row) {
            if ($row['methods'] !== [] && !in_array($method, $row['methods'], true)) {
                continue;
            }
            foreach ($row['paths'] as $pattern) {
                if (self::pathMatches($pattern, $path)) {
                    $row['paths'] = [$pattern];
                    $matched[] = $row;
                    break;
                }
            }
        }

        return $matched;
    }

    private function subject(RateDimension $dimension, Request $request): ?string
    {
        $context = $this->contexts->get();

        return match ($dimension) {
            RateDimension::Ip => ClientIpBucket::normalize(($this->ipOf)($request)),
            // 账号、凭证与组织只允许消费已完成认证核实后的请求上下文；
            // 请求体用户名和未验签 Bearer 原文都可伪造，不能作为配额主体。
            RateDimension::Account => $context?->user?->id,
            RateDimension::ApiKey => $context?->credentialId,
            // 已命中的显式路由使用声明模板；默认路由退回参数归一化，
            // 避免文本或编号对象把同一端点拆成无限个配额桶。
            RateDimension::Route => self::routeTemplate($request),
            RateDimension::Organization => $context?->orgId === null ? null : (string) $context->orgId,
        };
    }

    private static function routeTemplate(Request $request): string
    {
        // Webman 实际会在默认路由/兜底响应时保留 null，但 vendor PHPDoc 漏掉 null；
        // 经对象属性表读取以反映真实可空契约。
        $properties = get_object_vars($request);
        $route = $properties['route'] ?? null;
        if ($route instanceof \Webman\Route\Route) {
            return $route->getPath();
        }

        return self::normalizeRoute($request->path());
    }

    private static function normalizeRoute(string $path): string
    {
        $parts = explode('/', $path);
        foreach ($parts as $index => $part) {
            if (preg_match('/^\d+$/', $part) === 1
                || preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $part) === 1) {
                $parts[$index] = '{id}';
            }
        }

        return implode('/', $parts);
    }

    /** @param list<array{rule: RateRule, paths: list<string>, methods: list<string>, policy: string}> $matched */
    private function mustClose(string $path, array $matched): bool
    {
        if (str_contains($path, '/auth/')
            || str_contains($path, '/mfa/')
            || str_contains($path, '/sudo/')
            || in_array($path, ['/core/login', '/api/auth/login', '/api/admin/v1/auth/login'], true)) {
            return true;
        }
        foreach ($matched as $row) {
            if ($row['policy'] === 'closed') {
                return true;
            }
        }
        foreach ($matched as $row) {
            if ($row['policy'] === 'open') {
                return false;
            }
        }

        return $this->policy === 'closed';
    }

    private function reject(Request $request, int $status, string $message, int $retryAfter, ?RateOutcome $outcome): Response
    {
        $context = $this->contexts->ensure($request);
        $code = $status === 429 ? ErrorCodeRegistry::RATE_LIMITED : ErrorCodeRegistry::INTERNAL_ERROR;
        $body = new ErrorBody($status, $code, $message, [], $context->requestId);
        $response = $this->json->fromBody($body)->withHeader('Retry-After', (string) max(1, $retryAfter));

        return $outcome instanceof RateOutcome ? $this->withRateHeaders($response, $outcome) : $response;
    }

    private function withRateHeaders(Response $response, RateOutcome $outcome): Response
    {
        $resetIn = (string) max(0, $outcome->resetEpochSeconds - time());
        $limit = (string) $outcome->rule->limit;
        $remaining = (string) $outcome->remaining;
        $resetAt = (string) $outcome->resetEpochSeconds;

        return $response
            ->withHeader('RateLimit-Limit', $limit)
            ->withHeader('RateLimit-Remaining', $remaining)
            ->withHeader('RateLimit-Reset', $resetIn)
            ->withHeader('X-RateLimit-Limit', $limit)
            ->withHeader('X-RateLimit-Remaining', $remaining)
            ->withHeader('X-RateLimit-Reset', $resetAt);
    }

    /** @param callable(Request): mixed $handler */
    private function downstream(Request $request, callable $handler): Response
    {
        $response = ($handler)($request);
        if (!$response instanceof Response) {
            throw new \RuntimeException(ErrorText::detail('quota_response_invalid'));
        }

        return $response;
    }

    private function backendInstance(): RateBackend
    {
        if ($this->backend instanceof RateBackend) {
            return $this->backend;
        }
        if ($this->driver === 'memory') {
            self::assertSingleWorker();
        }
        $this->backend = match ($this->driver) {
            'memory' => new MemoryRateBackend(null, $this->memoryEntries, $this->memoryIdle),
            'redis' => new RedisRateBackend(),
            default => throw new \InvalidArgumentException(ErrorText::detail('quota_driver_invalid')),
        };

        return $this->backend;
    }

    private static function assertSingleWorker(): void
    {
        $count = function_exists('config') ? config('process.webman.count') : null;
        if (is_numeric($count) && (int) $count > 1) {
            throw new \InvalidArgumentException(ErrorText::detail('quota_memory_multiple_workers'));
        }
    }

    /**
     * @param mixed $rows
     * @return list<array{rule: RateRule, paths: list<string>, methods: list<string>, policy: string}>
     */
    private static function parseRules(mixed $rows): array
    {
        if (!is_array($rows)) {
            return [];
        }
        $rules = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $dimension = RateDimension::tryFrom(self::text($row['dimension'] ?? '', ''));
            $algorithm = RateAlgorithm::tryFrom(self::text($row['algorithm'] ?? '', ''));
            if (!$dimension instanceof RateDimension || !$algorithm instanceof RateAlgorithm) {
                throw new \RuntimeException(ErrorText::detail('quota_rule_invalid'));
            }
            $rule = new RateRule(
                self::text($row['name'] ?? '', ''),
                $dimension,
                $algorithm,
                self::positive($row['limit'] ?? 0, 0),
                self::positive($row['window_seconds'] ?? 0, 0),
            );
            $rules[] = [
                'rule' => $rule,
                'paths' => self::paths($row['paths'] ?? ['*']),
                'methods' => self::methods($row['methods'] ?? []),
                'policy' => self::policy($row['failure_policy'] ?? ''),
            ];
        }

        return $rules;
    }

    /** @return list<string> */
    private static function paths(mixed $value): array
    {
        if (!is_array($value)) {
            return ['*'];
        }
        $paths = [];
        foreach ($value as $path) {
            if (is_string($path) && $path !== '') {
                $paths[] = $path;
            }
        }

        return $paths === [] ? ['*'] : $paths;
    }

    /** @return list<string> */
    private static function excluded(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $paths = [];
        foreach ($value as $path) {
            if (is_string($path) && $path !== '') {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /** @return list<string> */
    private static function methods(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $methods = [];
        foreach ($value as $method) {
            if (is_string($method) && $method !== '') {
                $methods[] = strtoupper($method);
            }
        }

        return $methods;
    }

    private static function pathMatches(string $pattern, string $path): bool
    {
        if ($pattern === '*' || $pattern === $path) {
            return true;
        }
        if (str_ends_with($pattern, '*')) {
            $prefix = rtrim(substr($pattern, 0, -1), '/');
            if ($path === $prefix) {
                return true;
            }

            return str_starts_with($path, $prefix . '/');
        }

        return false;
    }

    private static function policy(mixed $value): string
    {
        if ($value === 'open' || $value === 'closed') {
            return $value;
        }

        return 'inherit';
    }

    private static function text(mixed $value, string $fallback): string
    {
        return is_string($value) && $value !== '' ? $value : $fallback;
    }

    private static function positive(mixed $value, int $fallback): int
    {
        return is_int($value) && $value > 0 ? $value : $fallback;
    }

    /** @return array<string, mixed> */
    private static function configValues(): array
    {
        $config = function_exists('config') ? config('rate_limit.quota') : null;
        if (!is_array($config)) {
            return [];
        }
        $values = [];
        foreach ($config as $name => $value) {
            if (is_string($name)) {
                $values[$name] = $value;
            }
        }

        return $values;
    }
}
