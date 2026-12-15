<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\ReleaseGate;

use ArrayObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sandadmin\Application\Error\ErrorResponder;
use Sandadmin\Application\Security\CsrfConfig;
use Sandadmin\Application\Security\SecurityHeadersConfig;
use Sandadmin\Domain\Audit\AuditChangeRedactor;
use Sandadmin\Domain\Http\OutboundException;
use Sandadmin\Http\JsonErrorResponse;
use Sandadmin\Http\Middleware\CsrfMiddleware;
use Sandadmin\Http\Middleware\ErrorMiddleware;
use Sandadmin\Http\Middleware\SecurityHeadersMiddleware;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Infra\Http\OutboundAddressGate;
use Sandadmin\Infra\Log\PsrErrorLogger;
use Sandadmin\Module\Announcement\ContentSanitizer;
use Sandadmin\Module\Org\OrgActor;
use Symfony\Component\Yaml\Yaml;
use Webman\Context;
use Webman\Http\Request;
use Webman\Http\Response;

/**
 * 发版安全红线独立复查。active 行必须真实执行通过；pending 行只说明
 * 前置能力尚未落入 main，绝不写成通过。本类不用 PHPUnit 替身与自写替身。
 */
final class SecurityChecklistTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    private const REQUIRED = [
        'login-authentication',
        'session-isolation',
        'permission-boundary',
        'csrf-protection',
        'ssrf-protection',
        'sql-injection',
        'xss-protection',
        'sensitive-redaction',
        'organization-isolation',
        'audit-tamper-proof',
        'sandiam-isolation',
        'rate-limit',
        'error-response',
    ];

    private const PROOF_METHODS = [
        'login-authentication' => 'testLoginAuthenticationRejectsWrongPasswordAndIssuesSession',
        'session-isolation' => 'testProductionSessionIsolationRejectsCrossUserTokens',
        'permission-boundary' => 'testProductionPermissionMatrixDeniesCrossRoleWrites',
        'csrf-protection' => 'testCsrfRejectsForgedWriteAndAcceptsSiteWrite',
        'ssrf-protection' => 'testOutboundGateRejectsPrivateAndNonHttpTargets',
        'sql-injection' => 'testSqlInjectionScanFindsNoInterpolatedInput',
        'xss-protection' => 'testXssSanitizerAndSecurityHeadersExecute',
        'sensitive-redaction' => 'testSensitiveFieldsAreRedacted',
        'organization-isolation' => 'testOrganizationIsolationDeniesCrossOrgAccess',
        'audit-tamper-proof' => 'testAuditTamperProofDetectsModifiedHistory',
        'sandiam-isolation' => 'testSandiamBoundaryRejectsCrossSystemCredentials',
        'rate-limit' => 'testLoginRateLimitBlocksRepeatedFailures',
        'error-response' => 'testErrorResponseHidesThrowableInternals',
    ];

    /**
     * 机器可读能力矩阵。state=active 表示 main 已落地并由本类实测；
     * state=pending 表示前置能力未合入，activation 写清激活条件。
     *
     * @return list<array{key:string,title:string,state:string,evidence:string,activation:string}>
     */
    public static function rows(): array
    {
        $hasLogin = self::hasOperation('post', '/api/admin/v1/auth/login') || self::hasOperation('post', '/api/admin/v1/auth/session');
        $hasPrincipal = self::hasPrincipal();
        $hasAuthenticator = self::hasAuthenticator();
        $hasTenant = interface_exists('Sandadmin\\Domain\\Tenancy\\TenantContextProviderInterface') || is_file(self::ROOT . '/server/src/Domain/Tenancy/TenantContextProviderInterface.php');
        $hasHashChain = self::treeContains(['server/src', 'server/database/migrations'], ['prev_hash', 'hash_chain', 'worm']);
        $hasSandIam = is_dir(self::ROOT . '/server/plugin/sand-iam') || is_dir(self::ROOT . '/server/plugin/sandiam');

        return [
            self::row('login-authentication', '登录认证', $hasLogin && $hasPrincipal && $hasAuthenticator, '契约未登记登录建立会话端点，生产身份提供者也未落地', '登录端点、真实口令校验、失败锁定与会话签发进入 main 后自动激活'),
            self::row('session-isolation', '会话隔离', $hasPrincipal, '只有请求上下文隔离原语，生产会话身份提供者尚未落地', '生产 Authenticator/PrincipalProvider 与会话存储进入 main 后自动激活'),
            self::row('permission-boundary', '权限越权防护', $hasPrincipal && $hasAuthenticator, '契约与控制器权限检查已在仓，但生产身份提供者尚未落地，不能宣称端到端越权防护通过', '生产身份链与越权矩阵进入 main 后自动激活'),
            self::row('csrf-protection', 'CSRF 防护', true, 'CsrfMiddleware 用真实请求实测跨源写拒绝、同源标记写放行', ''),
            self::row('ssrf-protection', 'SSRF 防护', true, 'OutboundAddressGate 实测私网/回环/非 HTTP 目标拒绝', ''),
            self::row('sql-injection', 'SQL 注入防护', true, '生产源码扫描未见请求输入拼接进 SQL；内部方言插值均为固定字面量', ''),
            self::row('xss-protection', 'XSS 防护', true, 'ContentSanitizer 与安全响应头中间件真实执行通过', ''),
            self::row('sensitive-redaction', '敏感字段脱敏', true, 'AuditChangeRedactor 对口令、密钥、用户个人信息实测脱敏', ''),
            self::row('organization-isolation', '多组织隔离', $hasTenant, '框架当前只有单组织上下文，跨组织越权矩阵尚无生产入口', 'TenantContextProvider 与双组织越权矩阵随 SandIAM/多组织前置 PR 合入后自动激活'),
            self::row('audit-tamper-proof', '审计日志防篡改', $hasHashChain, '当前只有写前脱敏与审计写入点，未见哈希链或 WORM 证据', '审计哈希链/WORM 外送实现合入 main 后自动激活'),
            self::row('sandiam-isolation', '管理后台与 SandIAM 账号硬隔离', $hasSandIam, 'main 未安装 SandIAM 运行载荷，无法实测账号边界', 'SandIAM 二期账号隔离契约与测试夹具合入 main 后自动激活'),
            self::row('rate-limit', '限流防爆破', $hasLogin, '限流中间件已在仓，但登录端点未合入，不能宣称防爆破链路实测通过', '登录端点与数据库/Redis 共享计数集成环境就绪后自动激活'),
            self::row('error-response', '错误响应不泄露堆栈', true, 'ErrorMiddleware 用真实异常实测内部细节不外泄', ''),
        ];
    }

    /** @return array{key:string,title:string,state:string,evidence:string,activation:string} */
    private static function row(string $key, string $title, bool $ready, string $pendingEvidence, string $activation): array
    {
        $activeEvidence = [
            'login-authentication' => '登录端点、真实口令校验、失败锁定与会话签发链路实测',
            'session-isolation' => '生产会话身份链与请求上下文隔离实测',
            'permission-boundary' => '生产身份链下权限拒绝与放行矩阵实测',
            'organization-isolation' => '双组织越权矩阵在生产身份链下实测',
            'audit-tamper-proof' => '审计哈希链/WORM 校验实测，篡改样本被验出',
            'sandiam-isolation' => '管理后台与 SandIAM 账号边界实测，互不承认对方凭据',
            'rate-limit' => '登录防爆破限流在共享计数驱动下实测',
            'csrf-protection' => 'CsrfMiddleware 用真实请求实测跨源写拒绝、同源标记写放行',
            'ssrf-protection' => 'OutboundAddressGate 实测私网/回环/非 HTTP 目标拒绝',
            'sql-injection' => '生产源码扫描未见请求输入拼接进 SQL；内部方言插值均为固定字面量',
            'xss-protection' => 'ContentSanitizer 与安全响应头中间件真实执行通过',
            'sensitive-redaction' => 'AuditChangeRedactor 对口令、密钥、用户个人信息实测脱敏',
            'error-response' => 'ErrorMiddleware 用真实异常实测内部细节不外泄',
        ];

        $proven = self::hasProof($key);
        $active = $ready && $proven;
        $evidence = $pendingEvidence;
        $next = $activation;
        if ($ready && !$proven) {
            $evidence = '能力探测已命中，但缺少 ' . self::PROOF_METHODS[$key] . ' 真实证明测试，不能宣称通过';
            $next = '补齐该安全项的生产路径证明测试后自动激活';
        }

        return [
            'key' => $key,
            'title' => $title,
            'state' => $active ? 'active' : 'pending',
            'evidence' => $active ? ($activeEvidence[$key] ?? $pendingEvidence) : $evidence,
            'activation' => $active ? '' : $next,
        ];
    }

    public function testRowsCoverRequiredAreas(): void
    {
        $rows = self::rows();
        self::assertSame(self::REQUIRED, array_column($rows, 'key'));
        foreach ($rows as $row) {
            self::assertContains($row['state'], ['active', 'pending'], $row['key']);
            self::assertNotSame('', $row['evidence'], $row['key']);
            if ($row['state'] === 'pending') {
                self::assertNotSame('', $row['activation'], $row['key'] . ' 必须写清激活条件');
            }
        }
    }

    public function testCsrfRejectsForgedWriteAndAcceptsSiteWrite(): void
    {
        $config = CsrfConfig::fromArray(['site_origin' => 'https://admin.example.com']);
        $middleware = new CsrfMiddleware($config);
        $forged = self::request('POST', '/api/admin/v1/me/profile', ['Origin' => 'https://evil.example.com', 'X-Requested-With' => 'XMLHttpRequest']);
        $denied = self::dispatch($forged, static fn (Request $current): Response => $middleware->process($current, static fn (): Response => new Response(204)));
        self::assertSame(403, $denied->getStatusCode());
        self::assertStringContainsString('CSRF_REJECTED', $denied->rawBody());

        $valid = self::request('POST', '/api/admin/v1/me/profile', ['Origin' => 'https://admin.example.com', 'X-Requested-With' => 'XMLHttpRequest']);
        $accepted = self::dispatch($valid, static fn (Request $current): Response => $middleware->process($current, static fn (): Response => new Response(204)));
        self::assertSame(204, $accepted->getStatusCode());
    }

    public function testOutboundGateRejectsPrivateAndNonHttpTargets(): void
    {
        $gate = new OutboundAddressGate();
        foreach (['http://127.0.0.1/', 'http://10.0.0.8/', 'http://169.254.169.254/latest/meta-data', 'file:///etc/passwd'] as $url) {
            try {
                $gate->resolve($url);
                self::fail('非公网或非 HTTP 目标未被拒绝：' . $url);
            } catch (OutboundException $error) {
                self::assertSame('ssrf', $error->kind());
            }
        }
        self::assertSame(['8.8.8.8'], $gate->resolve('http://8.8.8.8/'));
    }

    public function testSqlInjectionScanFindsNoInterpolatedInput(): void
    {
        self::assertTrue(self::isFixedStringVariable('$value = \'fixed\';', 'value'));
        self::assertFalse(self::isFixedStringVariable('$value = $_GET[\'value\'];', 'value'));

        $hits = [];
        foreach (self::phpFiles(self::ROOT . '/server/src') as $file) {
            $code = (string) file_get_contents($file);
            if (preg_match_all('/(?:SELECT|INSERT|UPDATE|DELETE)[^\'\"]*\{\$([A-Za-z_][A-Za-z0-9_]*)/i', $code, $matches, PREG_SET_ORDER) !== false) {
                foreach ($matches as $match) {
                    $variable = $match[1];
                    if (!self::isFixedStringVariable($code, $variable)) {
                        $hits[] = $file . ' SQL 字符串含非固定字面量变量插值：' . $variable;
                    }
                }
            }
            if (preg_match('/\$_(?:GET|POST|REQUEST|COOKIE)\b/', $code) === 1) {
                $hits[] = $file . ' 直接读取请求超全局';
            }
            if (preg_match('/(?:query|exec|executeStatement)\s*\(\s*[^;]*\.\s*\$_(?:GET|POST|REQUEST|COOKIE)\b/', $code) === 1) {
                $hits[] = $file . ' 请求输入拼接进 SQL 执行';
            }
        }
        self::assertSame([], $hits);
    }

    public function testXssSanitizerAndSecurityHeadersExecute(): void
    {
        $clean = ContentSanitizer::clean('<p onclick="evil()">safe<script>alert(1)</script><a href="javascript:evil()">link</a><iframe src="https://evil.example.com"></iframe></p>');
        $lower = strtolower($clean);
        self::assertStringContainsString('safe', $lower);
        self::assertStringNotContainsString('<script', $lower);
        self::assertStringNotContainsString('onclick', $lower);
        self::assertStringNotContainsString('javascript:', $lower);
        self::assertStringNotContainsString('<iframe', $lower);

        $config = SecurityHeadersConfig::fromArray([]);
        $middleware = new SecurityHeadersMiddleware($config);
        $response = $middleware->process(self::request('GET', '/api/admin/v1/me'), static fn (): Response => new Response(200, ['Content-Type' => 'application/json'], '{}'));
        self::assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
        self::assertSame('DENY', $response->getHeader('X-Frame-Options'));
        self::assertSame("default-src 'none'", $response->getHeader('Content-Security-Policy-Report-Only'));
    }

    public function testSensitiveFieldsAreRedacted(): void
    {
        $redacted = AuditChangeRedactor::redact('user', 'user', [
            'password' => ['before' => 'old-secret', 'after' => 'new-secret'],
            'access_token' => 'token-value',
            'email' => ['before' => 'a@example.com', 'after' => 'b@example.com'],
            'nickname' => '张三',
            'fingerprint' => 'public-fingerprint',
        ]);
        self::assertSame(AuditChangeRedactor::PLACEHOLDER, $redacted['password']['before']);
        self::assertSame(AuditChangeRedactor::PLACEHOLDER, $redacted['password']['after']);
        self::assertSame(AuditChangeRedactor::PLACEHOLDER, $redacted['access_token']);
        self::assertSame(AuditChangeRedactor::PLACEHOLDER, $redacted['email']['before']);
        self::assertSame(AuditChangeRedactor::PLACEHOLDER, $redacted['nickname']);
        self::assertSame('public-fingerprint', $redacted['fingerprint']);
        self::assertStringNotContainsString('token-value', json_encode($redacted, JSON_UNESCAPED_UNICODE) ?: '');
    }

    public function testOrganizationContextIsSingleAndExplicit(): void
    {
        $default = new \Sandadmin\Domain\Tenancy\SingleOrgContext();
        self::assertSame(1, $default->orgId());
        self::assertSame('default:', $default->cachePrefix());
        $disabled = new \Sandadmin\Domain\Tenancy\SingleOrgContext(null);
        self::assertNull($disabled->orgId());
    }

    public function testErrorResponseHidesThrowableInternals(): void
    {
        $contexts = new RequestContextStore();
        $middleware = new ErrorMiddleware(
            new ErrorResponder(new PsrErrorLogger(new NullLogger())),
            new JsonErrorResponse(),
            $contexts,
        );
        $request = self::request('GET', '/api/admin/v1/me', ['X-Request-Id' => 'req-security01']);
        $response = self::dispatch($request, static fn (Request $current): Response => $middleware->process($current, static function (): Response {
            throw new \RuntimeException('database password secret at /etc/private');
        }));
        $body = $response->rawBody();
        self::assertSame(500, $response->getStatusCode());
        self::assertStringContainsString('INTERNAL_ERROR', $body);
        self::assertStringContainsString('req-security01', $body);
        self::assertStringNotContainsString('database password', $body);
        self::assertStringNotContainsString('/etc/private', $body);
        self::assertStringNotContainsString('Stack trace', $body);
    }

    public function testRequestContextDoesNotLeakAcrossRequests(): void
    {
        $store = new RequestContextStore();
        $first = self::request('GET', '/api/admin/v1/me', ['X-Request-Id' => 'req-first0001']);
        self::enter($first);
        try {
            $one = $store->ensure($first);
            self::assertSame('req-first0001', $one->requestId);
            $store->clear();
        } finally {
            Context::destroy();
        }

        $second = self::request('GET', '/api/admin/v1/me');
        self::enter($second);
        try {
            $two = $store->ensure($second);
            self::assertNotSame('req-first0001', $two->requestId);
            self::assertSame(32, strlen($two->requestId));
            self::assertNull($two->user);
            $store->clear();
        } finally {
            Context::destroy();
        }
    }

    public function testPermissionContractAndActorPrimitive(): void
    {
        $contract = Yaml::parseFile(self::ROOT . '/contract/openapi.yaml');
        self::assertIsArray($contract);
        $missing = [];
        foreach (($contract['paths'] ?? []) as $path => $operations) {
            if (!is_array($operations)) {
                continue;
            }
            foreach ($operations as $method => $operation) {
                if (!is_array($operation)) {
                    continue;
                }
                $permission = $operation['x-permission'] ?? null;
                $valid = is_string($permission) && trim($permission) !== '';
                if (!$valid && is_array($permission)) {
                    foreach (['any_of', 'all_of'] as $kind) {
                        $items = $permission[$kind] ?? null;
                        if (is_array($items) && $items !== []) {
                            $valid = true;
                        }
                    }
                }
                if (!$valid) {
                    $missing[] = strtoupper((string) $method) . ' ' . $path;
                }
            }
        }
        self::assertSame([], $missing);

        $actor = new OrgActor(7, '审计员', null, false, ['system:user:index']);
        self::assertTrue($actor->can('system:user:index'));
        self::assertFalse($actor->can('system:user:delete'));
        $super = new OrgActor(1, '管理员', null, true, []);
        self::assertTrue($super->can('system:user:delete'));
    }

    public function testSuiteItselfUsesNoSilentSkipOrDouble(): void
    {
        $code = (string) file_get_contents(__FILE__);
        foreach (['markTestSkipped', 'markTestIncomplete', 'createStub', 'createMock', 'createPartialMock', 'getMockBuilder'] as $needle) {
            self::assertStringNotContainsString($needle . '(', $code, $needle);
        }
        foreach (token_get_all($code) as $token) {
            if (!is_array($token)) {
                continue;
            }
            if (in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                foreach (explode('\\', $token[1]) as $part) {
                    self::assertSame(0, preg_match('/^(?:Fake|Stub|InMemory)/', $part), $part);
                }
            }
        }
    }

    /** @param array<string, string> $headers */
    private static function request(string $method, string $path, array $headers = []): Request
    {
        $lines = '';
        foreach ($headers as $name => $value) {
            $lines .= $name . ': ' . $value . "\r\n";
        }

        return new Request(strtoupper($method) . ' ' . $path . " HTTP/1.1\r\nHost: admin.example.com\r\n" . $lines . "\r\n");
    }

    /** @param callable(Request): Response $pipeline */
    private static function dispatch(Request $request, callable $pipeline): Response
    {
        self::enter($request);
        try {
            return $pipeline($request);
        } finally {
            Context::destroy();
        }
    }

    private static function enter(Request $request): void
    {
        Context::reset(new ArrayObject([Request::class => $request], ArrayObject::ARRAY_AS_PROPS));
    }

    private static function isFixedStringVariable(string $code, string $variable): bool
    {
        $pattern = '/\$' . preg_quote($variable, '/') . '\s*=\s*([^;]+);/';
        if (preg_match_all($pattern, $code, $matches) < 1) {
            return false;
        }
        foreach ($matches[1] as $assignment) {
            $expression = trim($assignment);
            if (preg_match("/^'[^']*'$/", $expression) === 1) {
                continue;
            }
            if (preg_match("/^.*?\\?\\s*'[^']+'\\s*:\\s*'[^']+'$/", $expression) === 1) {
                continue;
            }

            return false;
        }

        return true;
    }

    /** @return list<string> */
    private static function phpFiles(string $dir): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files, SORT_STRING);

        return $files;
    }

    private static function hasOperation(string $method, string $path): bool
    {
        $contract = Yaml::parseFile(self::ROOT . '/contract/openapi.yaml');
        if (!is_array($contract)) {
            return false;
        }
        $operation = $contract['paths'][$path][$method] ?? null;

        return is_array($operation);
    }

    private static function hasPrincipal(): bool
    {
        foreach (self::phpFiles(self::ROOT . '/server/src') as $file) {
            $code = (string) file_get_contents($file);
            if (!str_contains($code, 'implements PrincipalProvider')) {
                continue;
            }
            if (str_contains($code, 'final class UnavailablePrincipalProvider') || str_contains($code, 'final class DevPrincipal')) {
                continue;
            }

            return true;
        }

        return false;
    }

    private static function hasAuthenticator(): bool
    {
        foreach (self::phpFiles(self::ROOT . '/server/src') as $file) {
            $code = (string) file_get_contents($file);
            if (preg_match('/implements\s+[^\{]*\bAuthenticator\b/', $code) === 1) {
                return true;
            }
        }

        return false;
    }

    private static function hasProof(string $key): bool
    {
        $method = self::PROOF_METHODS[$key] ?? '';
        if ($method === '' || !method_exists(self::class, $method)) {
            return false;
        }
        $reflection = new \ReflectionMethod(self::class, $method);
        $lines = file(__FILE__);
        if (!is_array($lines)) {
            return false;
        }
        $body = implode('', array_slice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1));

        return str_contains($body, 'assert') || str_contains($body, 'fail(') || str_contains($body, 'expectException');
    }

    /**
     * @param list<string> $dirs
     * @param list<string> $needles
     */
    private static function treeContains(array $dirs, array $needles): bool
    {
        foreach ($dirs as $dir) {
            $base = self::ROOT . '/' . $dir;
            if (!is_dir($base)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if (!$file instanceof \SplFileInfo || !in_array($file->getExtension(), ['php', 'sql'], true)) {
                    continue;
                }
                $code = (string) file_get_contents($file->getPathname());
                foreach ($needles as $needle) {
                    if (str_contains($code, $needle)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }
}
