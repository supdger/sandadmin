<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Package\DbalLifecycleQueue;
use Sandadmin\Module\Package\LifecycleTask;

/** 生命周期启停终态审计：申请人、申请号、原因与结果必须随终态事务落库。 */
final class DbalLifecycleQueueAuditTest extends TestCase
{
    public function testEnableFinishWritesSecurityAuditWithActorRequestAndReason(): void
    {
        $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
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
        $conn->executeStatement(
            'CREATE TABLE sand_system_audit_log ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT,'
            . ' actor_type VARCHAR(8) NOT NULL,'
            . ' actor_id INTEGER NULL,'
            . ' actor_name VARCHAR(20) NOT NULL,'
            . ' module VARCHAR(64) NOT NULL,'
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
        $finished = $queue->finish($claimed->publicId, 41, LifecycleTask::STATE_SUCCEEDED, [], $claimed->attemptNo);

        self::assertSame(LifecycleTask::STATE_SUCCEEDED, $finished->state);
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
        self::assertSame(1, $audit['succeeded']);
        self::assertSame('idem-enable-1', $audit['request_id']);
        self::assertSame('lifecycle-worker', $audit['device_label']);
        self::assertIsString($audit['changes']);
        $changes = json_decode($audit['changes'], true);
        self::assertIsArray($changes);
        self::assertSame('人工确认启用', $changes['reason'] ?? null);
        self::assertSame('8f4b3296-9346-4d85-9e15-a71f9d7f7401', $changes['lifecycle_request_id'] ?? null);
        self::assertSame(33, $changes['approval_id'] ?? null);
        $auditCount = $conn->fetchOne('SELECT COUNT(*) FROM sand_system_audit_log');
        self::assertIsInt($auditCount);
        self::assertSame(1, $auditCount);
    }
}
