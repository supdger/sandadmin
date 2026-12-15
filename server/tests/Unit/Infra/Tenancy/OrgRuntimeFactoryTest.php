<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Tenancy;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Tenancy\OrgContextException;
use Sandadmin\Domain\Tenancy\OrgContextInterface;
use Sandadmin\Domain\Tenancy\RequestContextInterface;
use Sandadmin\Domain\Tenancy\ScopedOrgContext;
use Sandadmin\Domain\Tenancy\ShardResolverInterface;
use Sandadmin\Domain\Tenancy\SingleRequestContext;
use Sandadmin\Http\OrgContextStore;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Tenancy\OrgConnectionFactory;
use Sandadmin\Infra\Tenancy\OrgStorageFactory;
use Sandadmin\Tests\Support\FileKit;
use Webman\Context;

final class OrgRuntimeFactoryTest extends TestCase
{
    protected function tearDown(): void
    {
        Context::destroy();
    }

    public function testConnectionFactoryResolvesCurrentOrgShardWithoutDefaultBypass(): void
    {
        $resolver = new class implements ShardResolverInterface {
            public function shardKeyOf(RequestContextInterface $ctx): string
            {
                return $ctx->org()->shardKey();
            }

            public function connectionNameOf(string $shardKey): string
            {
                return match ($shardKey) {
                    self::DEFAULT_SHARD_KEY => self::DEFAULT_CONNECTION,
                    'mysql-shard' => 'mysql',
                    'missing-shard' => 'missing',
                    default => throw new \InvalidArgumentException('未知分片'),
                };
            }

            public function broadcastConnections(): array
            {
                return [self::DEFAULT_CONNECTION, 'mysql'];
            }
        };
        $defaultDatabase = new ProcessDatabase(self::databaseConfig('pgsql'));
        $factory = new OrgConnectionFactory([
            'pgsql' => self::databaseConfig('pgsql'),
            'mysql' => self::databaseConfig('mysql'),
        ], 'pgsql', $resolver, null, $defaultDatabase);

        self::scoped(new ScopedOrgContext(7), static function () use ($factory, $defaultDatabase): void {
            self::assertSame($defaultDatabase, $factory->requireDatabase());
            self::assertTrue($factory->requireDatabase()->isPostgresql());
        });
        self::scoped(new ScopedOrgContext(8, 'mysql-shard'), static function () use ($factory): void {
            self::assertTrue($factory->requireDatabase()->isMysql());
        });
        self::scoped(new ScopedOrgContext(9, 'missing-shard'), static function () use ($factory): void {
            try {
                $factory->requireDatabase();
                self::fail('缺失分片连接配置应拒绝');
            } catch (\RuntimeException $error) {
                self::assertSame('组织分片数据库连接配置缺失', $error->getMessage());
            }
        });
    }

    public function testStorageFactoryOpensCurrentOrgAndRejectsObjectAfterOrgSwitch(): void
    {
        $root = FileKit::scratchRoot();
        try {
            $factory = new OrgStorageFactory($root);
            $sevenStorage = null;
            self::scoped(new ScopedOrgContext(7), static function () use ($factory, &$sevenStorage): void {
                $sevenStorage = $factory->openForCurrentRequest();
                $stream = FileKit::stream('seven');
                $key = $sevenStorage->writeStream($stream);
                fclose($stream);
                self::assertStringStartsWith('org/7/', $key);
                self::assertTrue($sevenStorage->exists($key));
            });
            self::scoped(new ScopedOrgContext(8), static function () use ($factory, $sevenStorage): void {
                $eightStorage = $factory->openForCurrentRequest();
                $stream = FileKit::stream('eight');
                $eightKey = $eightStorage->writeStream($stream);
                fclose($stream);
                self::assertStringStartsWith('org/8/', $eightKey);

                self::assertNotNull($sevenStorage);
                try {
                    $sevenStorage->exists('org/7/' . substr($eightKey, strlen('org/8/')));
                    self::fail('组织切换后的旧存储对象应拒绝');
                } catch (OrgContextException $error) {
                    self::assertSame('ORG_CONTEXT_FORBIDDEN', $error->errorCode());
                }
            });
        } finally {
            FileKit::removeTree($root);
        }
    }

    /** @param callable(): void $callback */
    private static function scoped(OrgContextInterface $org, callable $callback): void
    {
        Context::reset();
        $contexts = new OrgContextStore();
        $requestContext = new SingleRequestContext($org, 'req-factory-test');
        $contexts->set($requestContext);
        try {
            $callback();
        } finally {
            $requestContext->clear();
            $contexts->clear();
            Context::destroy();
        }
    }

    /** @return array<string, mixed> */
    private static function databaseConfig(string $driver): array
    {
        return [
            'driver' => $driver === 'mysql' ? 'pdo_mysql' : 'pdo_pgsql',
            'host' => '127.0.0.1',
            'port' => $driver === 'mysql' ? 3306 : 5432,
            'database' => 'sandadmin_test',
            'username' => 'sandadmin_test',
            'password' => 'secret',
        ];
    }
}
