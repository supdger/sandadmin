<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Http\Middleware;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Auth\AuthenticatedUser;
use Sandadmin\Domain\Auth\RequestContext as AuthRequestContext;
use Sandadmin\Domain\Exception\UnauthenticatedException;
use Sandadmin\Domain\Tenancy\OrgContextException;
use Sandadmin\Domain\Tenancy\OrgContextInterface;
use Sandadmin\Domain\Tenancy\OrgResolutionInput;
use Sandadmin\Domain\Tenancy\RequestContextInterface;
use Sandadmin\Domain\Tenancy\ScopedOrgContext;
use Sandadmin\Domain\Tenancy\ShardResolverInterface;
use Sandadmin\Domain\Tenancy\TenantContextProviderInterface;
use Sandadmin\Http\Middleware\OrgContextMiddleware;
use Sandadmin\Http\OrgContextStore;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Infra\Runtime\ScopedContextStore;
use Sandadmin\Tests\Support\HttpStack;
use Sandadmin\Tests\Support\MapAuthenticator;
use Webman\Context;
use Webman\Http\Request;
use Webman\Http\Response;

final class OrgContextMiddlewareTest extends TestCase
{
    protected function tearDown(): void
    {
        Context::destroy();
    }

    public function testBindsOrgContextAndClearsItAfterSuccess(): void
    {
        $store = new OrgContextStore();
        $middleware = new OrgContextMiddleware($this->mapProvider([7 => new ScopedOrgContext(7)]), null, $store);
        $seen = [];
        $bound = null;

        $response = self::dispatch($middleware, self::request(['X-Org-Id' => '7']), static function () use ($store, &$seen, &$bound): Response {
            $bound = $store->get();
            $seen = [$bound?->org()->orgId(), $bound?->traceId()];

            return new Response(204);
        });

        self::assertSame(204, $response->getStatusCode());
        self::assertSame([7, 'req-org-0001'], $seen);
        self::assertNull($store->get());
        self::assertNotNull($bound);
        $this->expectException(\LogicException::class);
        $bound->org();
    }

    public function testClearsOrgContextWhenHandlerThrows(): void
    {
        $store = new OrgContextStore();
        $middleware = new OrgContextMiddleware($this->mapProvider([7 => new ScopedOrgContext(7)]), null, $store);
        $bound = null;

        try {
            self::dispatch($middleware, self::request(['X-Org-Id' => '7']), static function () use ($store, &$bound): Response {
                $bound = $store->get();
                throw new \RuntimeException('下游失败');
            });
            self::fail('下游异常应透出');
        } catch (\RuntimeException $error) {
            self::assertSame('下游失败', $error->getMessage());
        }

        self::assertNull($store->get());
        self::assertNotNull($bound);
        $this->expectException(\LogicException::class);
        $bound->org();
    }

    public function testRequireCurrentRejectsMissingAndClearedContext(): void
    {
        $store = new OrgContextStore();
        try {
            $store->requireCurrent();
            self::fail('缺失组织上下文应拒放');
        } catch (OrgContextException $error) {
            self::assertSame('ORG_CONTEXT_REQUIRED', $error->errorCode());
        }

        $middleware = new OrgContextMiddleware($this->mapProvider([7 => new ScopedOrgContext(7)]), null, $store);
        self::dispatch($middleware, self::request(['X-Org-Id' => '7']), static function () use ($store): Response {
            self::assertSame(7, $store->requireCurrent()->org()->orgId());

            return new Response(204);
        });

        try {
            $store->requireCurrent();
            self::fail('已清理组织上下文应拒放');
        } catch (OrgContextException $error) {
            self::assertSame('ORG_CONTEXT_REQUIRED', $error->errorCode());
        }
    }

    public function testSequentialRequestsCanSwitchOrganizationsWithoutLeakage(): void
    {
        $store = new OrgContextStore();
        $middleware = new OrgContextMiddleware($this->mapProvider([
            7 => new ScopedOrgContext(7),
            8 => new ScopedOrgContext(8),
        ]), null, $store);
        $seen = [];

        foreach ([7, 8, 7] as $orgId) {
            $response = self::dispatch($middleware, self::request(['X-Org-Id' => (string) $orgId]), static function () use ($store, &$seen): Response {
                $seen[] = $store->get()?->org()->orgId();

                return new Response(204);
            });
            self::assertSame(204, $response->getStatusCode());
        }

        self::assertSame([7, 8, 7], $seen);
        self::assertNull($store->get());
    }

    public function testInterleavedFibersKeepTheirOwnOrganization(): void
    {
        $store = new OrgContextStore();
        $middleware = new OrgContextMiddleware($this->mapProvider([
            7 => new ScopedOrgContext(7),
            8 => new ScopedOrgContext(8),
        ]), null, $store);
        $seen = [];
        $start = static function (int $orgId) use ($middleware, $store, &$seen): \Fiber {
            return new \Fiber(static function () use ($middleware, $store, $orgId, &$seen): void {
                self::dispatch($middleware, self::request(['X-Org-Id' => (string) $orgId]), static function () use ($store, &$seen): Response {
                    $before = $store->get()?->org()->orgId();
                    \Fiber::suspend();
                    $after = $store->get()?->org()->orgId();
                    $seen[] = [$before, $after];

                    return new Response(204);
                });
            });
        };

        $first = $start(7);
        $second = $start(8);
        $first->start();
        $second->start();
        $first->resume();
        $second->resume();

        self::assertSame([[7, 7], [8, 8]], $seen);
    }

    public function testMissingOrganizationIsRejected(): void
    {
        $called = false;
        $response = self::dispatch(
            new OrgContextMiddleware($this->mapProvider([], null)),
            self::request(),
            static function () use (&$called): Response {
                $called = true;

                return new Response(204);
            },
        );

        self::assertFalse($called);
        self::assertSame(400, $response->getStatusCode());
        self::assertSame('ORG_CONTEXT_REQUIRED', self::body($response)['code'] ?? null);
    }

    public function testProtectedRouteRejectsOrganizationBindingBeforeAuthenticatedPrincipal(): void
    {
        Context::reset();
        try {
            $middleware = new OrgContextMiddleware($this->mapProvider([7 => new ScopedOrgContext(7)]));
            $this->expectException(UnauthenticatedException::class);
            $middleware->process(self::request(['X-Org-Id' => '7']), static fn (): Response => new Response(204));
        } finally {
            Context::destroy();
        }
    }

    public function testPhasedDisabledAuthStillBindsSingleOrgForLegacyFrontend(): void
    {
        Context::reset();
        $store = new OrgContextStore();
        $middleware = new OrgContextMiddleware(authRequired: false);
        try {
            $response = $middleware->process(
                self::request(),
                static function () use ($store): Response {
                    self::assertSame(1, $store->requireCurrent()->org()->orgId());

                    return new Response(204);
                },
            );
        } finally {
            Context::destroy();
        }

        self::assertSame(204, $response->getStatusCode());
        self::assertNull($store->get());
    }

    public function testProviderReceivesRequestedOrgUserAndTrace(): void
    {
        $provider = new class implements TenantContextProviderInterface {
            public ?OrgResolutionInput $seen = null;

            public function resolveOrg(OrgResolutionInput $input): OrgContextInterface
            {
                $this->seen = $input;

                return new ScopedOrgContext(7);
            }
        };
        $requestContexts = new RequestContextStore();
        $middleware = new OrgContextMiddleware($provider, null, null, $requestContexts);

        Context::reset();
        try {
            $request = self::request(['X-Org-Id' => '7']);
            $requestContexts->set(new AuthRequestContext(new AuthenticatedUser('42', 1), 'req-org-0001'));
            $response = $middleware->process($request, static fn (): Response => new Response(204));
        } finally {
            Context::destroy();
        }

        self::assertSame(204, $response->getStatusCode());
        self::assertNotNull($provider->seen);
        self::assertSame(7, $provider->seen->requestedOrgId);
        self::assertSame('42', $provider->seen->userId);
        self::assertSame('req-org-0001', $provider->seen->traceId);
    }

    public function testMalformedOrganizationHeaderIsRejected(): void
    {
        foreach (['abc', '0', '01', '1,7', '99999999999999999999'] as $raw) {
            $response = self::dispatch(
                new OrgContextMiddleware($this->mapProvider([1 => new ScopedOrgContext(1)])),
                self::request(['X-Org-Id' => $raw]),
                static fn (): Response => new Response(204),
            );

            self::assertSame(422, $response->getStatusCode(), $raw);
            self::assertSame('ORG_CONTEXT_INVALID', self::body($response)['code'] ?? null, $raw);
        }
    }

    public function testDisabledOrganizationIsRejected(): void
    {
        $provider = new class implements TenantContextProviderInterface {
            public function resolveOrg(OrgResolutionInput $input): OrgContextInterface
            {
                throw OrgContextException::disabled();
            }
        };

        $response = self::dispatch(
            new OrgContextMiddleware($provider),
            self::request(['X-Org-Id' => '7']),
            static fn (): Response => new Response(204),
        );

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('ORG_CONTEXT_DISABLED', self::body($response)['code'] ?? null);
    }

    public function testUnauthorizedOrganizationIsRejected(): void
    {
        $response = self::dispatch(
            new OrgContextMiddleware($this->mapProvider([7 => new ScopedOrgContext(7)])),
            self::request(['X-Org-Id' => '8']),
            static fn (): Response => new Response(204),
        );

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('ORG_CONTEXT_FORBIDDEN', self::body($response)['code'] ?? null);
    }

    public function testProviderFailureIsFailClosed(): void
    {
        $provider = new class implements TenantContextProviderInterface {
            public function resolveOrg(OrgResolutionInput $input): OrgContextInterface
            {
                throw new \RuntimeException('organization store is down');
            }
        };

        $response = self::dispatch(
            new OrgContextMiddleware($provider),
            self::request(['X-Org-Id' => '7']),
            static fn (): Response => new Response(204),
        );

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('ORG_CONTEXT_UNAVAILABLE', self::body($response)['code'] ?? null);
        $message = self::body($response)['message'] ?? '';
        self::assertStringNotContainsString('organization store is down', is_string($message) ? $message : '');
    }

    public function testUnknownShardIsRejectedWithoutDefaultFallback(): void
    {
        $response = self::dispatch(
            new OrgContextMiddleware($this->mapProvider([7 => new ScopedOrgContext(7, 'org-seven')])),
            self::request(['X-Org-Id' => '7']),
            static fn (): Response => new Response(204),
        );

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('ORG_CONTEXT_INVALID', self::body($response)['code'] ?? null);
    }

    public function testMalformedCachePrefixIsRejected(): void
    {
        $response = self::dispatch(
            new OrgContextMiddleware($this->mapProvider([7 => self::orgContext(7, 'org:7', 'org/7/')])),
            self::request(['X-Org-Id' => '7']),
            static fn (): Response => new Response(204),
        );

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('ORG_CONTEXT_INVALID', self::body($response)['code'] ?? null);
    }

    public function testMismatchedOrgPrefixIsRejected(): void
    {
        $response = self::dispatch(
            new OrgContextMiddleware($this->mapProvider([7 => self::orgContext(7, 'org:8:', 'org/8/')])),
            self::request(['X-Org-Id' => '7']),
            static fn (): Response => new Response(204),
        );

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('ORG_CONTEXT_INVALID', self::body($response)['code'] ?? null);
    }

    public function testPublicRouteMetadataDoesNotBindOrganization(): void
    {
        $store = new OrgContextStore();
        $response = self::dispatch(
            new OrgContextMiddleware($this->mapProvider([], null), null, $store),
            self::request([], '/api/admin/v1/system/update/probe', 'GET'),
            static function () use ($store): Response {
                self::assertNull($store->get());

                return new Response(204);
            },
        );

        self::assertSame(204, $response->getStatusCode());
    }

    public function testSingleOrgProviderAcceptsOnlyItsDeclaredOrganization(): void
    {
        $middleware = new OrgContextMiddleware();
        $valid = self::dispatch($middleware, self::request(['X-Org-Id' => '1']), static fn (): Response => new Response(204));
        $invalid = self::dispatch($middleware, self::request(['X-Org-Id' => '7']), static fn (): Response => new Response(204));

        self::assertSame(204, $valid->getStatusCode());
        self::assertSame(403, $invalid->getStatusCode());
    }

    public function testGlobalMiddlewareConfigAuthenticatesBeforeOrganizationBinding(): void
    {
        $config = require dirname(__DIR__, 4) . '/config/middleware.php';
        self::assertIsArray($config);
        $chain = $config[''] ?? [];
        self::assertIsArray($chain);
        $requestIndex = array_search(\Sandadmin\Http\Middleware\RequestContextMiddleware::class, $chain, true);
        $authIndex = array_search(\Sandadmin\Http\Middleware\AuthMiddleware::class, $chain, true);
        $orgIndex = array_search(OrgContextMiddleware::class, $chain, true);
        $rateLimitIndex = array_search(\Sandadmin\Http\Middleware\RateLimitMiddleware::class, $chain, true);

        self::assertIsInt($requestIndex);
        self::assertIsInt($authIndex);
        self::assertIsInt($orgIndex);
        self::assertIsInt($rateLimitIndex);
        self::assertLessThan($authIndex, $requestIndex);
        self::assertLessThan($orgIndex, $authIndex);
        self::assertLessThan($rateLimitIndex, $orgIndex);
    }

    public function testRuntimeGuardSeesNoOrgResidueAfterRequest(): void
    {
        $provider = $this->mapProvider([7 => new ScopedOrgContext(7)]);
        $stack = HttpStack::create(new MapAuthenticator(['token-seven' => new AuthenticatedUser('user-7', 1)]), orgProvider: $provider);
        $store = new OrgContextStore();
        $middleware = new OrgContextMiddleware($provider, null, $store);

        $response = $stack->dispatch(
            self::request(['X-Org-Id' => '7', 'Cookie' => 'sandadmin_session=token-seven']),
            static fn (Request $request): Response => $stack->auth->process(
                $request,
                static fn (Request $authenticated): Response => $middleware->process($authenticated, static fn (): Response => new Response(204)),
            ),
        );

        self::assertSame(204, $response->getStatusCode());
        self::assertNull($store->get());
        self::assertSame([], (new ScopedContextStore())->keys());
    }

    public function testRealHttpPipelineKeepsTwoOrganizationsAndTwoIdentitiesApart(): void
    {
        $provider = new class implements TenantContextProviderInterface {
            public function resolveOrg(OrgResolutionInput $input): OrgContextInterface
            {
                $memberships = [
                    'user-seven' => 7,
                    'user-eight' => 8,
                ];
                $orgId = $input->requestedOrgId;
                $userId = $input->userId;
                if (!is_int($orgId) || ($memberships[$userId] ?? null) !== $orgId) {
                    throw OrgContextException::forbidden();
                }

                return new ScopedOrgContext($orgId);
            }
        };
        $stack = HttpStack::create(new MapAuthenticator([
            'token-seven' => new AuthenticatedUser('user-seven', 1),
            'token-eight' => new AuthenticatedUser('user-eight', 1),
        ]), orgProvider: $provider);
        $orgStore = new OrgContextStore();
        $orgMiddleware = new OrgContextMiddleware($provider, null, $orgStore);
        $seen = [];

        $dispatch = static function (string $token, int $orgId, string $userId) use ($stack, $orgMiddleware, &$seen): Response {
            return $stack->dispatch(
                self::request(['X-Org-Id' => (string) $orgId, 'Cookie' => 'sandadmin_session=' . $token], '/api/admin/v1/files/1'),
                static function (Request $request) use ($stack, $orgMiddleware, &$seen, $orgId, $userId): Response {
                    return $stack->auth->process(
                        $request,
                        static function (Request $authenticated) use ($orgMiddleware, &$seen, $orgId, $userId): Response {
                            return $orgMiddleware->process($authenticated, static function () use (&$seen, $orgId, $userId): Response {
                                $requestContext = (new RequestContextStore())->get();
                                self::assertNotNull($requestContext);
                                $orgContext = (new OrgContextStore())->requireCurrent();
                                self::assertSame($userId, $requestContext->user?->id);
                                self::assertSame($orgId, $orgContext->org()->orgId());
                                $seen[] = [$userId, $orgId];

                                return new Response(204);
                            });
                        },
                    );
                },
            );
        };

        self::assertSame(204, $dispatch('token-seven', 7, 'user-seven')->getStatusCode());
        self::assertSame(204, $dispatch('token-eight', 8, 'user-eight')->getStatusCode());
        self::assertSame([['user-seven', 7], ['user-eight', 8]], $seen);
        self::assertNull($orgStore->get());
    }

    public function testContainerWiresHostProviderIntoOrgContextMiddleware(): void
    {
        $container = require dirname(__DIR__, 4) . '/config/container.php';

        self::assertInstanceOf(\Psr\Container\ContainerInterface::class, $container);
        self::assertInstanceOf(\Sandadmin\Domain\Tenancy\SingleOrgContextProvider::class, $container->get(\Sandadmin\Domain\Tenancy\TenantContextProviderInterface::class));
        self::assertInstanceOf(OrgContextMiddleware::class, $container->get(OrgContextMiddleware::class));
    }

    public function testContainerSessionGatesFailClosedWithoutIdentity(): void
    {
        $container = require dirname(__DIR__, 4) . '/config/container.php';
        self::assertInstanceOf(\Psr\Container\ContainerInterface::class, $container);
        $auth = $container->get(\Sandadmin\Http\Middleware\AuthMiddleware::class);
        $org = $container->get(OrgContextMiddleware::class);
        self::assertInstanceOf(\Sandadmin\Http\Middleware\AuthMiddleware::class, $auth);
        self::assertInstanceOf(OrgContextMiddleware::class, $org);

        try {
            $container->get(\Sandadmin\Http\Middleware\SudoMiddleware::class);
            self::fail('无认证库时容器不得静默装配可放行的 sudo 门禁');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('sudo', $error->getMessage());
        }

        Context::reset();
        $authDownstream = false;
        try {
            $request = self::request(['Authorization' => 'Bearer legacy-token']);
            $authResponse = $auth->process($request, static function () use (&$authDownstream): Response {
                $authDownstream = true;

                return new Response(204);
            });
        } finally {
            Context::destroy();
        }

        self::assertSame(401, $authResponse->getStatusCode());
        self::assertFalse($authDownstream);

        Context::reset();
        try {
            $org->process(self::request(), static fn (): Response => new Response(204));
            self::fail('组织门禁缺少会话身份时必须拒绝');
        } catch (\Sandadmin\Domain\Exception\UnauthenticatedException) {
        } finally {
            Context::destroy();
        }
    }

    public function testContainerRebindingCarriesProviderAndShardResolver(): void
    {
        $container = require dirname(__DIR__, 4) . '/config/container.php';
        self::assertInstanceOf(\Webman\Container::class, $container);
        $provider = new class implements TenantContextProviderInterface {
            public function resolveOrg(OrgResolutionInput $input): OrgContextInterface
            {
                return new ScopedOrgContext(7, 'org-seven');
            }
        };
        $shards = new class implements ShardResolverInterface {
            public function shardKeyOf(RequestContextInterface $ctx): string
            {
                return $ctx->org()->shardKey();
            }

            public function connectionNameOf(string $shardKey): string
            {
                if ($shardKey !== 'org-seven') {
                    throw new \InvalidArgumentException('未知分片');
                }

                return 'org-seven';
            }

            public function broadcastConnections(): array
            {
                return ['org-seven'];
            }
        };
        $container->addDefinitions([
            \Sandadmin\Domain\Tenancy\TenantContextProviderInterface::class => static fn (): TenantContextProviderInterface => $provider,
            \Sandadmin\Domain\Tenancy\ShardResolverInterface::class => static fn (): ShardResolverInterface => $shards,
        ]);
        $middleware = $container->get(OrgContextMiddleware::class);
        self::assertInstanceOf(OrgContextMiddleware::class, $middleware);

        $response = self::dispatch($middleware, self::request(['X-Org-Id' => '7']), static fn (): Response => new Response(204));

        self::assertSame(204, $response->getStatusCode());
    }

    private static function orgContext(int $orgId, string $cachePrefix, string $storagePrefix): OrgContextInterface
    {
        return new class($orgId, $cachePrefix, $storagePrefix) implements OrgContextInterface {
            public function __construct(
                private readonly int $orgId,
                private readonly string $cachePrefix,
                private readonly string $storagePrefix,
            ) {
            }

            public function orgId(): int
            {
                return $this->orgId;
            }

            public function shardKey(): string
            {
                return ShardResolverInterface::DEFAULT_SHARD_KEY;
            }

            public function cachePrefix(): string
            {
                return $this->cachePrefix;
            }

            public function storagePrefix(): string
            {
                return $this->storagePrefix;
            }
        };
    }

    /**
     * @param array<int, OrgContextInterface> $orgs
     */
    private function mapProvider(array $orgs, ?int $fallbackOrgId = null): TenantContextProviderInterface
    {
        return new class($orgs, $fallbackOrgId) implements TenantContextProviderInterface {
            /** @param array<int, OrgContextInterface> $orgs */
            public function __construct(
                private readonly array $orgs,
                private readonly ?int $fallbackOrgId,
            ) {
            }

            public function resolveOrg(OrgResolutionInput $input): OrgContextInterface
            {
                $orgId = $input->requestedOrgId ?? $this->fallbackOrgId;
                if ($orgId === null) {
                    throw OrgContextException::required();
                }
                $org = $this->orgs[$orgId] ?? null;
                if (!$org instanceof OrgContextInterface) {
                    throw OrgContextException::forbidden();
                }

                return $org;
            }
        };
    }

    /**
     * @param array<string, string> $headers
     */
    private static function request(array $headers = [], string $path = '/api/admin/v1/me', string $method = 'GET'): Request
    {
        $block = 'X-Request-Id: req-org-0001' . "\r\n";
        foreach ($headers as $name => $value) {
            $block .= "{$name}: {$value}\r\n";
        }

        return new Request(strtoupper($method) . " {$path} HTTP/1.1\r\nHost: example.test\r\n{$block}\r\n");
    }

    /** @param callable(Request): Response $handler */
    private static function dispatch(OrgContextMiddleware $middleware, Request $request, callable $handler): Response
    {
        Context::reset();
        try {
            // 组织绑定只许发生在可信认证主体之后；直接驱动 OrgContextMiddleware
            // 的用例也先补同一请求里的认证上下文，公开路径会由元数据跳过组织链。
            (new RequestContextStore())->set(new AuthRequestContext(new AuthenticatedUser('42', 1), 'req-org-0001'));
            return $middleware->process($request, $handler);
        } finally {
            Context::destroy();
        }
    }

    /** @return array<string, mixed> */
    private static function body(Response $response): array
    {
        $decoded = json_decode($response->rawBody(), true);
        if (!is_array($decoded)) {
            return [];
        }
        /** @var array<string, mixed> $decoded */

        return $decoded;
    }
}
