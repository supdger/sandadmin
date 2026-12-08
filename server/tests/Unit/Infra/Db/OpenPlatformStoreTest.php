<?php

declare(strict_types=1);

namespace Sandadmin\Tests\Unit\Infra\Db;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Result;
use Doctrine\DBAL\Driver\PDO\MySQL\Driver as MysqlDriver;
use Doctrine\DBAL\Driver\PDO\PgSQL\Driver as PostgresqlDriver;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\OpenPlatformStore;
use Sandadmin\Module\OpenPlatform\WebhookDelivery;
use Sandadmin\Module\OpenPlatform\WebhookSubscription;

final class OpenPlatformStoreTest extends TestCase
{
    public function testSaveSubscriptionMysqlUsesAtomicUpsert(): void
    {
        $connection = $this->mockConnection(true);
        $executed = null;
        $connection->expects($this->once())
            ->method('executeStatement')
            ->willReturnCallback(function (string $sql, array $params) use (&$executed): int {
                $executed = ['sql' => $sql, 'params' => $params];
                return 1;
            });

        (new OpenPlatformStore($connection))->saveSubscription($this->subscription());

        self::assertIsArray($executed);
        self::assertStringContainsString('AS new ON DUPLICATE KEY UPDATE', $executed['sql']);
        self::assertStringContainsString('`failure_count` = new.`failure_count`', $executed['sql']);
        self::assertSame('sub-1', $executed['params']['id'] ?? null);
    }

    public function testSaveSubscriptionPostgresqlCastsJsonAndUsesConflictUpdate(): void
    {
        $connection = $this->mockConnection(false);
        $executed = null;
        $connection->expects($this->once())
            ->method('executeStatement')
            ->willReturnCallback(function (string $sql, array $params) use (&$executed): int {
                $executed = ['sql' => $sql, 'params' => $params];
                return 1;
            });

        (new OpenPlatformStore($connection))->saveSubscription($this->subscription());

        self::assertIsArray($executed);
        self::assertStringContainsString('CAST(:topics_json AS jsonb)', $executed['sql']);
        self::assertStringContainsString('ON CONFLICT ("id") DO UPDATE SET', $executed['sql']);
        self::assertStringContainsString('"failure_count" = EXCLUDED."failure_count"', $executed['sql']);
    }


    public function testAddDeliveryPostgresqlUsesNaturalEventConflict(): void
    {
        $connection = $this->mockConnection(false);
        $connection->method('createQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder($connection));
        $executed = null;
        $connection->expects($this->once())
            ->method('executeStatement')
            ->willReturnCallback(function (string $sql, array $params) use (&$executed): int {
                $executed = ['sql' => $sql, 'params' => $params];
                return 1;
            });
        $result = $this->createMock(Result::class);
        $result->method('fetchAssociative')->willReturn([
            'id' => '900',
            'subscription_id' => 'sub-1',
            'org_key' => 'org-a',
            'event_id' => 'evt-1',
            'topic' => 'order.created',
            'payload' => '{}',
            'state' => 'pending',
            'attempt_count' => 0,
            'next_time' => '2027-01-14 06:40:00',
            'response_status' => null,
            'error' => null,
        ]);
        $connection->expects($this->once())->method('executeQuery')->willReturn($result);

        $stored = (new OpenPlatformStore($connection))->addDelivery(new WebhookDelivery('901', 'sub-1', 'org-a', 'evt-1', 'order.created', '{}', 'pending', 0, new \DateTimeImmutable('@1800000000')));

        self::assertSame('900', $stored->id);
        self::assertIsArray($executed);
        self::assertStringContainsString('ON CONFLICT ("subscription_id", "event_id") DO NOTHING', $executed['sql']);
        self::assertSame('901', $executed['params']['id'] ?? null);
    }

    /** @return Connection&MockObject */
    private function mockConnection(bool $mysql): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDriver')->willReturn($mysql ? new MysqlDriver() : new PostgresqlDriver());
        $connection->method('getParams')->willReturn(['serverVersion' => $mysql ? '8.4.0' : '15.0']);
        return $connection;
    }

    private function subscription(): WebhookSubscription
    {
        return new WebhookSubscription('sub-1', 'org-a', 'https://example.com/hook', ['order.created'], 'box', 1, 0);
    }
}
