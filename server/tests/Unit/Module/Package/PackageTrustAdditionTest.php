<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Package\PackageTrustAddition;
use Sandadmin\Module\Package\PackageTrustAudit;
use Sandadmin\Module\Package\PackageTrustFile;
use Sandadmin\Module\Package\PackageTrustKey;
use Sandadmin\Tests\Support\FileKit;

/** 部署方公钥白名单：审计先成功才激活；sqlite 内存库只验证写入字段，不启动外部数据库。 */
final class PackageTrustAdditionTest extends TestCase
{
    private string $dir = '';
    private string $whitelistFile = '';
    private Connection $connection;

    protected function setUp(): void
    {
        $this->dir = FileKit::scratchRoot();
        if (!mkdir($this->dir, 0755, true) && !is_dir($this->dir)) {
            self::fail('无法创建测试临时目录');
        }
        $this->whitelistFile = $this->dir . '/trust/whitelist.json';
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->createAuditTable();
    }

    protected function tearDown(): void
    {
        $this->connection->close();
        if ($this->dir !== '' && is_dir($this->dir)) {
            FileKit::removeTree($this->dir);
            $this->dir = '';
        }
    }

    public function testAddWritesWhitelistAndAuditFields(): void
    {
        [$kid, $pubkeyFile, $publicKey] = $this->writeDeployKey('deploy-main');

        $result = $this->addition()->add($kid, $pubkeyFile);

        self::assertTrue($result['added'], implode("\n", $result['problems']));
        $trusted = PackageTrustFile::load($this->whitelistFile, PackageTrustKey::SOURCE_WHITELIST, false);
        self::assertSame([], $trusted->problems());
        self::assertNotNull($trusted->key($kid));
        self::assertSame(PackageTrustKey::fingerprintFor($publicKey), $result['fingerprint']);
        $row = $this->connection->fetchAssociative('SELECT * FROM sand_system_audit_log');
        self::assertIsArray($row);
        self::assertSame('system', $row['actor_type']);
        self::assertNull($row['actor_id']);
        self::assertSame('deploy-operator', $row['actor_name']);
        self::assertSame('plugin', $row['module']);
        self::assertSame('package_trust_add', $row['action']);
        self::assertSame('package_trust_key', $row['target_type']);
        self::assertSame($kid, $row['target_id']);
        self::assertSame($result['fingerprint'], $row['target_label']);
        $changesJson = $row['changes'] ?? null;
        self::assertIsString($changesJson);
        $changes = json_decode($changesJson, true);
        self::assertIsArray($changes);
        self::assertSame($kid, $changes['kid']);
        self::assertSame($result['fingerprint'], $changes['fingerprint']);
        self::assertSame('package_trust_add', $changes['action']);
        self::assertIsString($changes['time']);
        self::assertStringNotContainsString(base64_encode($publicKey), $changesJson);
    }

    public function testAuditFailureDoesNotActivateKey(): void
    {
        $this->connection->executeStatement('DROP TABLE sand_system_audit_log');
        [$kid, $pubkeyFile] = $this->writeDeployKey('deploy-audit-fail');

        $result = $this->addition()->add($kid, $pubkeyFile);

        self::assertFalse($result['added']);
        self::assertFileDoesNotExist($this->whitelistFile);
    }

    public function testOfficialPrefixIsRejected(): void
    {
        [$kid, $pubkeyFile] = $this->writeDeployKey('official-copycat');

        $result = $this->addition()->add($kid, $pubkeyFile);

        self::assertFalse($result['added']);
        self::assertFileDoesNotExist($this->whitelistFile);
        self::assertSame(0, $this->auditCount());
    }

    public function testDuplicateKeyIsRejectedBeforeAudit(): void
    {
        [$kid, $pubkeyFile, $publicKey] = $this->writeDeployKey('deploy-main');
        $first = $this->addition()->add($kid, $pubkeyFile);
        self::assertTrue($first['added']);
        $otherFile = $this->dir . '/deploy-other.pub';
        file_put_contents($otherFile, base64_encode($publicKey));

        $again = $this->addition()->add('deploy-other', $otherFile);

        self::assertFalse($again['added']);
        self::assertSame(1, $this->auditCount());
    }

    public function testCorruptWhitelistFailsClosed(): void
    {
        mkdir(dirname($this->whitelistFile), 0700, true);
        file_put_contents($this->whitelistFile, '{"version":1,"keys":');
        [$kid, $pubkeyFile] = $this->writeDeployKey('deploy-main');

        $result = $this->addition()->add($kid, $pubkeyFile);

        self::assertFalse($result['added']);
        self::assertSame('{"version":1,"keys":', file_get_contents($this->whitelistFile));
        self::assertSame(0, $this->auditCount());
    }

    public function testWhitelistFileUsesPrivatePermissions(): void
    {
        [$kid, $pubkeyFile] = $this->writeDeployKey('deploy-main');

        $result = $this->addition()->add($kid, $pubkeyFile);

        self::assertTrue($result['added']);
        $fileMode = substr(sprintf('%o', fileperms($this->whitelistFile)), -3);
        $dirMode = substr(sprintf('%o', fileperms(dirname($this->whitelistFile))), -3);
        self::assertSame('600', $fileMode);
        self::assertSame('700', $dirMode);
    }

    private function addition(): PackageTrustAddition
    {
        return new PackageTrustAddition(
            $this->whitelistFile,
            new PackageTrustAudit($this->connection, 'deploy-operator'),
        );
    }

    /** @return array{0: string, 1: string, 2: string} kid、公钥文件、原始公钥 */
    private function writeDeployKey(string $kid): array
    {
        $pair = sodium_crypto_sign_keypair();
        $publicKey = sodium_crypto_sign_publickey($pair);
        $file = $this->dir . '/' . $kid . '.pub';
        file_put_contents($file, base64_encode($publicKey) . "\n");

        return [$kid, $file, $publicKey];
    }

    private function createAuditTable(): void
    {
        $this->connection->executeStatement(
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
            . ' succeeded BOOLEAN NOT NULL,'
            . ' changes TEXT NULL,'
            . ' ip VARCHAR(64) NULL,'
            . ' location VARCHAR(64) NOT NULL,'
            . ' device_label VARCHAR(64) NOT NULL,'
            . ' request_id VARCHAR(64) NOT NULL,'
            . ' create_time DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP)',
        );
    }

    private function auditCount(): int
    {
        $count = $this->connection->fetchOne('SELECT COUNT(*) FROM sand_system_audit_log');

        return is_numeric($count) ? (int) $count : -1;
    }
}
