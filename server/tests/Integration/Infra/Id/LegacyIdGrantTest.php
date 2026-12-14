<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Id;

use PHPUnit\Framework\Attributes\Group;
use Sandadmin\Infra\Db\DatabaseConfig;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Id\LegacyIdActivation;
use Sandadmin\Infra\Id\LegacyIdTarget;
use Sandadmin\Infra\Id\LegacyIdWatermark;
use Sandadmin\Tests\Integration\Support\PgFileCase;

/** 用普通角色验证运行文档要求的 PostgreSQL 最小探测授权。 */
#[Group('integration')]
final class LegacyIdGrantTest extends PgFileCase
{
    private const ROLE = 'sand_legacy_probe';

    public function testProbeUsesDocumentedNarrowGrants(): void
    {
        $dialect = SqlDialect::fromPdo(self::pdo());
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $config = DatabaseConfig::normalize(['url' => $url]);
        $this->dropRole();
        if ($dialect->isPostgresql()) {
            self::pdo()->exec('CREATE ROLE ' . self::ROLE . " LOGIN PASSWORD 'probe_pw'");
            self::pdo()->exec('GRANT USAGE ON SCHEMA public TO ' . self::ROLE);
            self::pdo()->exec('GRANT EXECUTE ON FUNCTION pg_catalog.pg_control_system() TO ' . self::ROLE);
            self::pdo()->exec('GRANT SELECT ON sand_system_file, sand_system_session, sand_system_lifecycle_request, sand_system_audit_log, sand_system_idempotency_key, sand_system_task_run TO ' . self::ROLE);
            self::pdo()->exec('GRANT SELECT ON SEQUENCE sand_system_file_id_seq, sand_system_session_id_seq, sand_system_lifecycle_request_id_seq, sand_system_audit_log_id_seq, sand_system_idempotency_key_id_seq, sand_system_task_run_id_seq TO ' . self::ROLE);
            self::pdo()->exec('GRANT SELECT, INSERT ON sand_system_setting TO ' . self::ROLE);
        } else {
            self::pdo()->exec("CREATE USER '" . self::ROLE . "'@'%' IDENTIFIED BY 'probe_pw'");
            foreach (['sand_system_file', 'sand_system_session', 'sand_system_lifecycle_request', 'sand_system_audit_log', 'sand_system_idempotency_key', 'sand_system_task_run'] as $table) {
                self::pdo()->exec('GRANT SELECT ON `' . $config['dbname'] . '`.' . $table . " TO '" . self::ROLE . "'@'%'");
            }
            self::pdo()->exec('GRANT SELECT, INSERT ON `' . $config['dbname'] . "`.sand_system_setting TO '" . self::ROLE . "'@'%'");
        }
        try {
            $probe = new \PDO(DatabaseConfig::buildPdoDsn($config), self::ROLE, 'probe_pw');
            self::assertSame(LegacyIdTarget::digestPdo(self::pdo()), LegacyIdTarget::digestPdo($probe));
            $watermarks = LegacyIdWatermark::readPdo($probe);
            self::assertNotEmpty($watermarks);
            foreach ($watermarks as $row) {
                self::assertSame($dialect->isPostgresql(), $row['sequence_stable']);
            }
            $probe->beginTransaction();
            try {
                LegacyIdActivation::ensurePdo($probe, [
                    'version' => 1,
                    'target' => LegacyIdTarget::digestPdo($probe),
                    'release' => 'grant-test',
                    'floor' => '1',
                    'writers' => 'grant-test',
                    'drain' => 'grant-test',
                    'recovery' => 'grant-test',
                    'approval' => 'grant-test',
                    'activated_epoch_seconds' => 1,
                ]);
                LegacyIdActivation::readPdo($probe);
            } finally {
                $probe->rollBack();
            }
        } finally {
            $this->dropRole();
        }
    }

    private function dropRole(): void
    {
        $dialect = SqlDialect::fromPdo(self::pdo());
        if ($dialect->isMysql()) {
            self::pdo()->exec("DROP USER IF EXISTS '" . self::ROLE . "'@'%'");

            return;
        }
        // 按角色目录判断，避免重复执行用例时残留。
        $statement = self::pdo()->prepare('SELECT 1 FROM pg_roles WHERE rolname = :role');
        $statement->execute(['role' => self::ROLE]);
        if ($statement->fetchColumn() === false) {
            return;
        }
        self::pdo()->exec('REVOKE EXECUTE ON FUNCTION pg_catalog.pg_control_system() FROM ' . self::ROLE);
        self::pdo()->exec('REVOKE ALL PRIVILEGES ON ALL TABLES IN SCHEMA public FROM ' . self::ROLE);
        self::pdo()->exec('REVOKE ALL PRIVILEGES ON ALL SEQUENCES IN SCHEMA public FROM ' . self::ROLE);
        self::pdo()->exec('REVOKE USAGE ON SCHEMA public FROM ' . self::ROLE);
        self::pdo()->exec('DROP ROLE ' . self::ROLE);
    }

}
