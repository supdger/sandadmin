<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Package\DbalLifecycleQueue;
use Sandadmin\Module\Package\DbalPluginRegistry;
use Sandadmin\Module\Package\LifecycleTask;
use Sandadmin\Module\Package\PluginState;

/** 生命周期启停审计：成功审计随状态同事务落库，失败审计随申请终态落库。 */
final class LifecycleQueueAuditTest extends TestCase
{
    public function testFailedEnableFinishWritesSecurityAuditWithActorRequestAndReason(): void
    {
        $conn = self::connection();
        self::createLifecycleSchema($conn);
        self::createAuditSchema($conn);
        $conn->insert('sand_system_user', ['id' => 7, 'nickname' => '超管']);
        $conn->insert('sand_system_lifecycle_request', [
            'public_id' => '8f4b3296-9346-4d85-9e15-a71f9d7f7401',
            'kind' => 'plugin_enable',
            'target_code' => 'sand-ai',
            'from_version' => '1.0.0',
            'to_version' => '1.0.0',
            'source' => 'official',
            'state' => 'queued',
            'progress' => 0,
            'request_id' => 'idem-enable-1',
            'request_hash' => hash('sha256', '{}'),
            'actor_type' => 'user',
            'actor_ref' => '7',
            'attempt_no' => 0,
            'requested_by' => 7,
            'payload' => '{}',
            'session_id' => 22,
            'authz_version' => 2,
            'approval_id' => 33,
            'expected_state_version' => 1,
            'reason' => '人工确认启用',
        ]);

        $queue = new DbalLifecycleQueue($conn);
        $claimed = $queue->claim('worker-a', 41);
        self::assertInstanceOf(LifecycleTask::class, $claimed);
        $finished = $queue->finish($claimed->publicId, 41, LifecycleTask::STATE_FAILED, [
            'error_code' => 'PLUGIN_OPERATION_FORBIDDEN',
        ], $claimed->attemptNo);

        self::assertSame(LifecycleTask::STATE_FAILED, $finished->state);
        $audit = $conn->fetchAssociative('SELECT * FROM sand_system_audit_log');
        self::assertIsArray($audit);
        self::assertSame('user', $audit['actor_type']);
        self::assertIsInt($audit['actor_id']);
        self::assertSame(7, $audit['actor_id']);
        self::assertSame('超管', $audit['actor_name']);
        self::assertSame('plugin_enable', $audit['action']);
        self::assertSame('plugin', $audit['target_type']);
        self::assertSame('sand-ai', $audit['target_id']);
        self::assertIsInt($audit['succeeded']);
        self::assertSame(0, $audit['succeeded']);
        self::assertSame('idem-enable-1', $audit['request_id']);
        self::assertSame('lifecycle-worker', $audit['device_label']);
        self::assertIsString($audit['changes']);
        $changes = json_decode($audit['changes'], true);
        self::assertIsArray($changes);
        self::assertSame('人工确认启用', $changes['reason'] ?? null);
        self::assertSame('8f4b3296-9346-4d85-9e15-a71f9d7f7401', $changes['lifecycle_request_id'] ?? null);
        self::assertSame(33, $changes['approval_id'] ?? null);
        self::assertSame('failed', $changes['state'] ?? null);
        self::assertSame('PLUGIN_OPERATION_FORBIDDEN', $changes['error_code'] ?? null);
    }

    public function testSuccessfulEnableWritesAuditInsideStateTransaction(): void
    {
        $conn = self::connection();
        self::createPluginSchema($conn);
        self::createAuditSchema($conn);
        self::seedPlugin($conn);
        $registry = new DbalPluginRegistry($conn);

        $next = $registry->transitionState('sand-ai', PluginState::Enabled, [
            'desired_state' => PluginState::Enabled,
            'last_error_code' => null,
        ], 1, self::auditTask());

        self::assertSame(PluginState::Enabled, $next->state);
        $audit = $conn->fetchAssociative('SELECT * FROM sand_system_audit_log');
        self::assertIsArray($audit);
        self::assertSame('plugin_enable', $audit['action']);
        self::assertSame('sand-ai', $audit['target_id']);
        self::assertIsInt($audit['succeeded']);
        self::assertSame(1, $audit['succeeded']);
        self::assertSame('idem-enable-1', $audit['request_id']);
    }

    public function testAuditFailureRollsBackPluginStateChange(): void
    {
        $conn = self::connection();
        self::createPluginSchema($conn);
        self::createAuditSchema($conn, false);
        self::seedPlugin($conn);
        $registry = new DbalPluginRegistry($conn);

        $thrown = false;
        try {
            $registry->transitionState('sand-ai', PluginState::Enabled, [
                'desired_state' => PluginState::Enabled,
                'last_error_code' => null,
            ], 1, self::auditTask());
        } catch (\Throwable) {
            $thrown = true;
        }

        self::assertTrue($thrown, '审计写入失败时状态迁移必须失败');
        $record = $registry->pluginRecord('sand-ai');
        self::assertNotNull($record);
        self::assertSame(PluginState::Disabled, $record->state);
        self::assertSame(1, $record->stateVersion);
        self::assertSame(0, $conn->fetchOne('SELECT COUNT(*) FROM sand_system_audit_log'));
    }

    private static function connection(): Connection
    {
        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    }

    private static function auditTask(): LifecycleTask
    {
        return new LifecycleTask(
            id: 9,
            publicId: '8f4b3296-9346-4d85-9e15-a71f9d7f7401',
            kind: 'plugin_enable',
            targetCode: 'sand-ai',
            source: 'official',
            requestId: 'idem-enable-1',
            requestHash: hash('sha256', '{}'),
            actorType: 'user',
            actorRef: '7',
            fromVersion: '1.0.0',
            toVersion: '1.0.0',
            approvalId: 33,
            expectedStateVersion: 1,
            reason: '人工确认启用',
        );
    }

    private static function seedPlugin(Connection $conn): void
    {
        $conn->executeStatement('CREATE TABLE sand_system_user (id INTEGER PRIMARY KEY, nickname VARCHAR(20) NOT NULL)');
        $conn->insert('sand_system_user', ['id' => 7, 'nickname' => '超管']);
        $conn->insert('sand_system_plugin', [
            'code' => 'sand-ai',
            'name' => 'sand-ai',
            'version' => '1.0.0',
            'manifest_sha256' => hash('sha256', 'manifest'),
            'state' => 'disabled',
            'resume_state' => null,
            'desired_state' => 'disabled',
            'state_version' => 1,
            'database_requirements' => '{}',
        ]);
    }

    private static function createPluginSchema(Connection $conn): void
    {
        $conn->executeStatement(
            'CREATE TABLE sand_system_plugin ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT,'
            . ' code VARCHAR(64) NOT NULL UNIQUE,'
            . ' name VARCHAR(128) NOT NULL,'
            . ' version VARCHAR(32) NOT NULL,'
            . ' host_constraint VARCHAR(32),'
            . ' manifest_sha256 VARCHAR(64) NOT NULL,'
            . ' state VARCHAR(16) NOT NULL,'
            . ' resume_state VARCHAR(16),'
            . ' desired_state VARCHAR(16) NOT NULL,'
            . ' state_version INTEGER NOT NULL,'
            . ' active_release_id VARCHAR(64),'
            . ' pending_release_id VARCHAR(64),'
            . ' package_sha256 VARCHAR(64),'
            . ' publisher_key_id VARCHAR(64),'
            . ' database_requirements TEXT,'
            . ' migration_namespace VARCHAR(128),'
            . ' last_request_id INTEGER,'
            . ' residue TEXT,'
            . ' last_error_code VARCHAR(64),'
            . ' uninstall_time DATETIME,'
            . ' create_time DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,'
            . ' update_time DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP)'
        );
    }

    private static function createAuditSchema(Connection $conn, bool $complete = true): void
    {
        $moduleColumn = $complete ? ' module VARCHAR(64) NOT NULL,' : '';
        $conn->executeStatement(
            'CREATE TABLE sand_system_audit_log ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT,'
            . ' actor_type VARCHAR(8) NOT NULL,'
            . ' actor_id INTEGER NULL,'
            . ' actor_name VARCHAR(20) NOT NULL,'
            . $moduleColumn
            . ' action VARCHAR(96) NOT NULL,'
            . ' action_text VARCHAR(255) NOT NULL,'
            . ' target_type VARCHAR(64) NOT NULL,'
            . ' target_id VARCHAR(64) NOT NULL,'
            . ' target_label VARCHAR(128) NOT NULL,'
            . ' succeeded INTEGER NOT NULL,'
            . ' changes TEXT NULL,'
            . ' ip VARCHAR(45) NULL,'
            . ' location VARCHAR(64) NOT NULL,'
            . ' device_label VARCHAR(64) NOT NULL,'
            . ' request_id VARCHAR(64) NOT NULL,'
            . ' create_time DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP)'
        );
    }

    private static function createLifecycleSchema(Connection $conn): void
    {
        $conn->executeStatement(
            'CREATE TABLE sand_system_lifecycle_request ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT,'
            . ' public_id VARCHAR(36) NOT NULL UNIQUE,'
            . ' kind VARCHAR(32) NOT NULL,'
            . ' target_code VARCHAR(64) NOT NULL,'
            . ' from_version VARCHAR(32),'
            . ' to_version VARCHAR(32),'
            . ' source VARCHAR(16) NOT NULL,'
            . ' purge_data INTEGER NOT NULL DEFAULT 0,'
            . ' state VARCHAR(16) NOT NULL,'
            . ' stage VARCHAR(64),'
            . ' stage_key VARCHAR(64),'
            . ' progress INTEGER NOT NULL DEFAULT 0,'
            . ' rolled_back INTEGER NOT NULL DEFAULT 0,'
            . ' error_code VARCHAR(64),'
            . ' error_message TEXT,'
            . ' request_id VARCHAR(64) NOT NULL UNIQUE,'
            . ' request_hash VARCHAR(64),'
            . ' actor_type VARCHAR(16),'
            . ' actor_ref VARCHAR(128),'
            . ' executor_id VARCHAR(128),'
            . ' fence_token INTEGER,'
            . ' attempt_no INTEGER NOT NULL DEFAULT 0,'
            . ' release_id VARCHAR(64),'
            . ' previous_release_id VARCHAR(64),'
            . ' migration_batch_id VARCHAR(64),'
            . ' recovery_ref VARCHAR(255),'
            . ' recovery_required INTEGER NOT NULL DEFAULT 0,'
            . ' requested_by INTEGER,'
            . ' payload TEXT,'
            . ' session_id INTEGER,'
            . ' authz_version INTEGER,'
            . ' approval_id INTEGER,'
            . ' expected_state_version INTEGER,'
            . ' reason VARCHAR(480),'
            . ' start_time DATETIME,'
            . ' heartbeat_time DATETIME,'
            . ' finish_time DATETIME)'
        );
        $conn->executeStatement('CREATE TABLE sand_system_user (id INTEGER PRIMARY KEY, nickname VARCHAR(20) NOT NULL)');
    }
}
