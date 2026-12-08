<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Org;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Auth\AuthzVersionOutbox;
use Sandadmin\Module\Org\AuthzVersionService;

final class AuthzVersionServiceTest extends TestCase
{
    private Connection $connection;
    private RecordingAuthzOutbox $outbox;
    private AuthzVersionService $service;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TABLE sand_system_user (id integer primary key, authz_version integer not null default 1, status integer not null default 1, dept_id integer null, delete_time text null, update_time text null)');
        $this->connection->executeStatement('CREATE TABLE sand_system_role (id integer primary key, data_scope text not null)');
        $this->connection->executeStatement('CREATE TABLE sand_system_user_role (user_id integer not null, role_id integer not null)');
        $this->connection->insert('sand_system_role', ['id' => 20, 'data_scope' => 'dept_and_child']);
        $this->connection->insert('sand_system_role', ['id' => 30, 'data_scope' => 'dept']);
        $this->connection->insert('sand_system_role', ['id' => 40, 'data_scope' => 'dept_and_child']);
        foreach ([1, 2, 3] as $id) {
            $this->connection->insert('sand_system_user', ['id' => $id, 'authz_version' => 1]);
        }
        $this->connection->insert('sand_system_user_role', ['user_id' => 1, 'role_id' => 20]);
        $this->connection->insert('sand_system_user_role', ['user_id' => 2, 'role_id' => 20]);
        $this->connection->insert('sand_system_user_role', ['user_id' => 3, 'role_id' => 30]);
        $this->connection->insert('sand_system_user_role', ['user_id' => 3, 'role_id' => 40]);
        $this->outbox = new RecordingAuthzOutbox();
        $this->service = new AuthzVersionService($this->connection, $this->outbox);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public function testVersionIncrementsMonotonicallyAndNeverRewritesSmallerValue(): void
    {
        self::assertSame(1, $this->service->currentVersion(1));
        self::assertSame(1, $this->service->bumpUsers([1], AuthzVersionService::CAUSE_USER_ROLES_CHANGED));
        self::assertSame(2, $this->service->currentVersion(1));
        self::assertSame(1, $this->service->bumpUsers([1], AuthzVersionService::CAUSE_USER_ROLES_CHANGED));
        self::assertSame(3, $this->service->currentVersion(1));
        self::assertSame([
            [[1], AuthzVersionService::CAUSE_USER_ROLES_CHANGED],
            [[1], AuthzVersionService::CAUSE_USER_ROLES_CHANGED],
        ], $this->outbox->users);
    }

    public function testRoleHolderBumpOnlyTouchesUsersHoldingRole(): void
    {
        self::assertSame(2, $this->service->bumpRoleHolders([20], AuthzVersionService::CAUSE_ROLE_CHANGED));

        self::assertSame(2, $this->service->currentVersion(1));
        self::assertSame(2, $this->service->currentVersion(2));
        self::assertSame(1, $this->service->currentVersion(3));
    }

    public function testDeptTreeBumpOnlyTouchesHoldersOnChangedChain(): void
    {
        $this->connection->update('sand_system_user', ['dept_id' => 10], ['id' => 1]);
        $this->connection->update('sand_system_user', ['dept_id' => 11], ['id' => 2]);
        $this->connection->update('sand_system_user', ['dept_id' => 10], ['id' => 3]);
        $this->connection->insert('sand_system_user', ['id' => 4, 'authz_version' => 1, 'dept_id' => 10]);
        $this->connection->insert('sand_system_user_role', ['user_id' => 4, 'role_id' => 30]);

        self::assertSame(2, $this->service->bumpDeptTreeUsers([10], AuthzVersionService::CAUSE_DATA_SCOPE_CHANGED));

        self::assertSame(2, $this->service->currentVersion(1));
        self::assertSame(1, $this->service->currentVersion(2));
        self::assertSame(2, $this->service->currentVersion(3));
        self::assertSame(1, $this->service->currentVersion(4));
    }

    public function testBumpInsideCallerTransactionRollsBackAtomically(): void
    {
        $this->connection->beginTransaction();
        $this->service->bumpUsers([1], AuthzVersionService::CAUSE_ACCOUNT_CHANGED);
        self::assertSame(2, $this->service->currentVersion(1));
        $this->connection->rollBack();

        self::assertSame(1, $this->service->currentVersion(1));
    }

    public function testBumpAllUsersUsesOneGenerationWideEvent(): void
    {
        self::assertSame(3, $this->service->bumpAllUsers(AuthzVersionService::CAUSE_MENU_CHANGED));

        self::assertSame(2, $this->service->currentVersion(1));
        self::assertSame(2, $this->service->currentVersion(2));
        self::assertSame(2, $this->service->currentVersion(3));
        self::assertSame([AuthzVersionService::CAUSE_MENU_CHANGED], $this->outbox->all);
    }

    public function testInvalidCauseIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->service->bumpUsers([1], 'role changed; DROP TABLE user');
    }
}

final class RecordingAuthzOutbox implements AuthzVersionOutbox
{
    /** @var list<array{0: list<int>, 1: string}> */
    public array $users = [];

    /** @var list<string> */
    public array $all = [];

    public function appendUsers(array $userIds, string $cause): void
    {
        $this->users[] = [$userIds, $cause];
    }

    public function appendAll(string $cause): void
    {
        $this->all[] = $cause;
    }
}
