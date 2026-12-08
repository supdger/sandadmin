<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Id;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\Group;
use Sandadmin\Domain\File\FileDraft;
use Sandadmin\Domain\File\FileKind;
use Sandadmin\Domain\File\FilePurpose;
use Sandadmin\Domain\File\FileVisibility;
use Sandadmin\Infra\Db\DatabaseConfig;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\File\PdoFileRepository;
use Sandadmin\Infra\Id\CliSnowflake;
use Sandadmin\Infra\Id\LegacyIdPolicy;
use Sandadmin\Infra\Id\LegacyIdWatermark;
use Sandadmin\Infra\Id\SnowflakeGenerator;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Infra\Idempotency\ConnectionIdempotencyStore;
use Sandadmin\Infra\Idempotency\PdoIdempotencyStore;
use Sandadmin\Module\Announcement\AnnouncementActor;
use Sandadmin\Module\Announcement\AnnouncementAuditWriter;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgAudit;
use Sandadmin\Module\Org\OrgIdempotency;
use Sandadmin\Module\Org\UserExportFile;
use Sandadmin\Module\Org\UserService;
use Sandadmin\Module\Package\PackageOps;
use Sandadmin\Module\Package\PackageTrustAudit;
use Sandadmin\Task\Clock;
use Sandadmin\Tests\Integration\Support\LegacyIdFixture;
use Sandadmin\Tests\Integration\Support\PgFileCase;

/** 验证 leased 模式下的显式雪花写点与存量自增行兼容。 */
#[Group('integration')]
final class LegacyIdWriteTest extends PgFileCase
{
    private static ?Connection $connection = null;

    /** @var array<string, string|false> */
    private array $envBackup = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (!self::$available) {
            return;
        }
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            throw new \LogicException('测试数据库连接串缺失');
        }
        self::$connection = DriverManager::getConnection(DatabaseUrlParser::parse($url));
    }

    public static function tearDownAfterClass(): void
    {
        self::$connection?->close();
        self::$connection = null;
    }

    protected function setUp(): void
    {
        if (self::$available) {
            self::pdo()->exec('DELETE FROM sand_system_lifecycle_request');
            self::pdo()->exec('DELETE FROM sand_system_session');
            self::pdo()->exec('DELETE FROM sand_system_audit_log');
        }
        parent::setUp();
        $this->envBackup = LegacyIdFixture::enableLeased(self::pdo());
    }

    protected function tearDown(): void
    {
        LegacyIdFixture::restoreEnv($this->envBackup);
    }

    public function testEveryEnabledWriterUsesExplicitId(): void
    {
        $connection = $this->connection();
        $repo = new PdoFileRepository(self::pdo());
        $uploadId = $repo->insert(new FileDraft(
            originalName: '编号上传.pdf',
            kind: FileKind::Document,
            mediaType: 'application/pdf',
            extension: 'pdf',
            sizeBytes: 128,
            sha256: hash('sha256', 'upload'),
            storageKey: bin2hex(random_bytes(16)),
            visibility: FileVisibility::Private,
            purpose: FilePurpose::Attachment,
            usageTracked: false,
            uploaderId: self::$userId,
        ));
        LegacyIdFixture::assertSnowflakeId($uploadId);

        $exportId = UserExportFile::write($connection, "name,phone\n张三,13900000011\n", self::$userId);
        LegacyIdFixture::assertSnowflakeId($exportId);

        $ops = new PackageOps($connection);
        $storePackage = new \ReflectionMethod(PackageOps::class, 'storePackage');
        $storePackage->setAccessible(true);
        $packageId = $storePackage->invoke($ops, '安装包.json', '{"ok":true}', self::$userId);
        LegacyIdFixture::assertSnowflakeId($packageId);

        $service = new UserService($connection, new OrgAudit($connection), new OrgIdempotency(null));
        $issueSession = new \ReflectionMethod(UserService::class, 'issueSession');
        $issueSession->setAccessible(true);
        $token = bin2hex(random_bytes(32));
        $issueSession->invoke($service, self::$userId, $token, '127.0.0.1', 'integration');
        $sessionId = $connection->fetchOne(
            'SELECT id FROM sand_system_session WHERE token_hash = ?',
            [hash('sha256', $token)],
        );
        LegacyIdFixture::assertSnowflakeId($sessionId);

        $enqueue = new \ReflectionMethod(PackageOps::class, 'enqueue');
        $enqueue->setAccessible(true);
        $accepted = $enqueue->invoke(
            $ops,
            new OrgActor(self::$userId, '测试用户', null, true, ['*']),
            'plugin_install',
            'flow',
            'official',
            null,
            '1.0.0',
            false,
            null,
            null,
            'legacy-id-write',
        );
        self::assertIsArray($accepted);
        $body = $accepted['body'] ?? null;
        self::assertIsArray($body);
        $data = $body['data'] ?? null;
        self::assertIsArray($data);
        $publicId = $data['request_id'] ?? null;
        self::assertIsString($publicId);
        $lifecycleId = $connection->fetchOne(
            'SELECT id FROM sand_system_lifecycle_request WHERE public_id = ?',
            [$publicId],
        );
        LegacyIdFixture::assertSnowflakeId($lifecycleId);

        $requestId = 'audit-' . bin2hex(random_bytes(8));
        (new OrgAudit($connection))->record(
            new OrgActor(self::$userId, '测试用户', null, true, ['*']),
            'user',
            'legacy_id_test',
            '测试编号写入',
            'user',
            (string) self::$userId,
            '测试用户',
            $requestId,
            '127.0.0.1',
            'integration',
        );
        LegacyIdFixture::assertSnowflakeId($connection->fetchOne(
            'SELECT id FROM sand_system_audit_log WHERE request_id = ?',
            [$requestId],
        ));

        (new AnnouncementAuditWriter($connection))->record(
            new AnnouncementActor(self::$userId, '测试用户', null, [], true),
            'legacy_id_test',
            '测试公告审计写入',
            1,
            '测试公告',
            $requestId . '-a',
            '127.0.0.1',
            'integration',
        );
        LegacyIdFixture::assertSnowflakeId($connection->fetchOne(
            'SELECT id FROM sand_system_audit_log WHERE request_id = ?',
            [$requestId . '-a'],
        ));

        (new PackageTrustAudit($connection, 'deploy-operator'))->recordAdd(
            'kid-' . bin2hex(random_bytes(4)),
            hash('sha256', 'trust-key'),
        );
        LegacyIdFixture::assertSnowflakeId($connection->fetchOne(
            "SELECT id FROM sand_system_audit_log WHERE action = 'package_trust_add' ORDER BY id DESC LIMIT 1",
        ));

        $hash = hash('sha256', 'request');
        $dbalKey = 'legacy-dbal-' . bin2hex(random_bytes(4));
        (new ConnectionIdempotencyStore($connection))->record(self::$userId, $dbalKey, $hash, ['ok' => true]);
        $pdoKey = 'legacy-pdo-' . bin2hex(random_bytes(4));
        (new PdoIdempotencyStore(self::pdo()))->record(self::$userId, $pdoKey, $hash, ['ok' => true]);
        $keyColumn = SqlDialect::fromPdo(self::pdo())->identifier('key');
        foreach ([$dbalKey, $pdoKey] as $key) {
            $statement = self::pdo()->prepare(
                'SELECT id FROM sand_system_idempotency_key WHERE user_id = :user_id AND ' . $keyColumn . ' = :key'
            );
            $statement->execute(['user_id' => self::$userId, 'key' => $key]);
            LegacyIdFixture::assertSnowflakeId($statement->fetchColumn());
        }

        LegacyIdPolicy::resetForTests();
        LegacyIdPolicy::mountPdo(self::pdo());
        self::assertTrue(LegacyIdPolicy::current()->isLeased(), '已出现越 floor 新号后，重启必须用同一耐久激活登记通过水位复核');

        self::assertGreaterThan(0, self::$userId);
        self::assertLessThan(1_000_000_000_000, self::$userId, '账号目录主键仍是数据库自增，不是雪花');
    }

    public function testOldRowsAndForeignKeysRemainReadable(): void
    {
        $legacyId = 900_000_001 + random_int(0, 1000);
        $dialect = SqlDialect::fromPdo(self::pdo());
        $statement = self::pdo()->prepare(
            'INSERT INTO sand_system_file (id, original_name, kind, media_type, extension, size_bytes, sha256, storage_key, visibility, purpose, usage_tracked, uploader_id)'
            . ' VALUES (:id, :name, :kind, :media, :ext, :size, :sha, :storage, :visibility, :purpose, :tracked, :uploader)'
        );
        $statement->execute([
            'id' => $legacyId,
            'name' => '存量文件.pdf',
            'kind' => 'document',
            'media' => 'application/pdf',
            'ext' => 'pdf',
            'size' => 10,
            'sha' => hash('sha256', 'legacy'),
            'storage' => bin2hex(random_bytes(16)),
            'visibility' => 'private',
            'purpose' => 'attachment',
            'tracked' => (int) $dialect->booleanValue(true),
            'uploader' => self::$userId,
        ]);
        self::pdo()->prepare(
            'INSERT INTO sand_system_file_usage (file_id, subject_type, subject_id, label) VALUES (:file, :type, :subject, :label)'
        )->execute([
            'file' => $legacyId,
            'type' => 'announcement',
            'subject' => 'legacy-1',
            'label' => '存量引用',
        ]);

        $repo = new PdoFileRepository(self::pdo());
        $record = $repo->findById($legacyId);
        self::assertNotNull($record);
        self::assertSame($legacyId, $record->id);
        self::assertCount(1, $repo->usagesFor($legacyId));
    }


    public function testWatermarkProbeReportsDialectAndRestoresMysqlCache(): void
    {
        $dialect = SqlDialect::fromPdo(self::pdo());
        $expiryBefore = null;
        if ($dialect->isMysql()) {
            $statement = self::pdo()->query('SELECT @@SESSION.information_schema_stats_expiry');
            self::assertInstanceOf(\PDOStatement::class, $statement);
            $expiryBefore = $statement->fetchColumn();
        }
        $watermarks = LegacyIdWatermark::readPdo(self::pdo());
        foreach ($watermarks as $row) {
            self::assertSame($dialect->isPostgresql(), $row['sequence_stable']);
        }
        if ($dialect->isMysql()) {
            $statement = self::pdo()->query('SELECT @@SESSION.information_schema_stats_expiry');
            self::assertInstanceOf(\PDOStatement::class, $statement);
            self::assertSame($expiryBefore, $statement->fetchColumn(), '水位探测不得永久改写 MySQL 会话元数据缓存策略');
        }
    }

    public function testMysqlWatermarkReadsFreshAutoIncrementWithWarmCache(): void
    {
        if (!SqlDialect::fromPdo(self::pdo())->isMysql()) {
            self::markTestSkipped('MySQL information_schema 缓存用例');
        }
        $current = self::pdo()->query('SELECT @@SESSION.information_schema_stats_expiry');
        self::assertInstanceOf(\PDOStatement::class, $current);
        $original = $current->fetchColumn();
        self::assertIsNumeric($original);
        try {
            self::pdo()->exec('SET SESSION information_schema_stats_expiry = 86400');
            // 先热缓存，再立刻显式写入大 id；探测会话切实时读后必须看到新 AUTO_INCREMENT。
            $warm = self::pdo()->prepare('SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table');
            $warm->execute(['table' => LegacyIdPolicy::TABLE_SESSION]);
            $warm->fetchColumn();
            $id = SnowflakeRuntime::next();
            $insert = self::pdo()->prepare(
                'INSERT INTO sand_system_session (id, user_id, token_hash, auth_method, ip, device_label, expire_time)'
                . ' VALUES (:id, :user_id, :hash, \'password\', \'0.0.0.0\', \'watermark-test\', DATE_ADD(NOW(), INTERVAL 1 DAY))'
            );
            $insert->execute([
                'id' => $id,
                'user_id' => self::$userId,
                'hash' => hash('sha256', 'watermark-' . bin2hex(random_bytes(8))),
            ]);
            $watermarks = LegacyIdWatermark::readPdo(self::pdo());
            self::assertGreaterThan($id, (int) $watermarks[LegacyIdPolicy::TABLE_SESSION]['next_value']);
        } finally {
            self::pdo()->exec('SET SESSION information_schema_stats_expiry = ' . (int) $original);
        }
    }

    public function testTaskDispatchCliBootsLeasedPolicy(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $database = DatabaseConfig::normalize(['url' => $url]);
        $environment = getenv();
        $environment['DB_TYPE'] = $database['driver'] === 'pdo_mysql' ? 'mysql' : 'pgsql';
        $environment['DB_HOST'] = $database['host'];
        $environment['DB_PORT'] = (string) $database['port'];
        $environment['DB_NAME'] = $database['dbname'];
        $environment['DB_USER'] = $database['user'];
        $environment['DB_PASSWORD'] = $database['password'];
        $environment['SAND_IDGEN_CLI_NODE_RANGE'] = '720-730';
        $environment['SAND_IDGEN_MAX_CLOCK_BACKWARDS_MS'] = '10';
        $root = dirname(__DIR__, 5);
        $command = implode(' ', [
            escapeshellarg(PHP_BINARY),
            escapeshellarg($root . '/server/bin/task-dispatch.php'),
            'noop',
            (string) self::$userId,
        ]);
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        self::assertSame(0, $exit, 'task-dispatch leased CLI 启动失败：' . (is_string($stderr) ? $stderr : ''));
        self::assertIsString($stdout);
        $publicId = trim($stdout);
        self::assertNotSame('', $publicId);
        $statement = self::pdo()->prepare('SELECT id FROM sand_system_task_run WHERE public_id = :public_id');
        $statement->execute(['public_id' => $publicId]);
        self::assertNotFalse($statement->fetchColumn());
    }

    public function testCliMissingNodeRangeFailsBeforeActivationMarker(): void
    {
        $dialect = SqlDialect::fromPdo(self::pdo());
        $delete = self::pdo()->prepare('DELETE FROM sand_system_setting WHERE ' . $dialect->identifier('key') . ' = :key');
        $delete->execute(['key' => \Sandadmin\Infra\Id\LegacyIdActivation::SETTING_KEY]);
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $database = DatabaseConfig::normalize(['url' => $url]);
        $environment = getenv();
        $environment['DB_TYPE'] = $database['driver'] === 'pdo_mysql' ? 'mysql' : 'pgsql';
        $environment['DB_HOST'] = $database['host'];
        $environment['DB_PORT'] = (string) $database['port'];
        $environment['DB_NAME'] = $database['dbname'];
        $environment['DB_USER'] = $database['user'];
        $environment['DB_PASSWORD'] = $database['password'];
        unset($environment['SAND_IDGEN_CLI_NODE_RANGE']);
        $environment['SAND_IDGEN_MAX_CLOCK_BACKWARDS_MS'] = '10';
        $root = dirname(__DIR__, 5);
        $command = implode(' ', [
            escapeshellarg(PHP_BINARY),
            escapeshellarg($root . '/server/bin/task-dispatch.php'),
            'noop',
            (string) self::$userId,
        ]);
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
        self::assertIsResource($process);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        self::assertSame(1, $exit);
        self::assertIsString($stderr);
        self::assertStringContainsString('SAND_IDGEN_CLI_NODE_RANGE', $stderr);
        $marker = self::pdo()->prepare('SELECT ' . $dialect->identifier('value') . ' FROM sand_system_setting WHERE ' . $dialect->identifier('key') . ' = :key');
        $marker->execute(['key' => \Sandadmin\Infra\Id\LegacyIdActivation::SETTING_KEY]);
        self::assertFalse($marker->fetchColumn(), 'CLI 发号节点缺失时不得先写入半激活登记');
    }

    public function testCliSnowflakeDoesNotReuseLockedNode(): void
    {
        $oldRange = getenv('SAND_IDGEN_CLI_NODE_RANGE');
        $oldBackwards = getenv('SAND_IDGEN_MAX_CLOCK_BACKWARDS_MS');
        $previousGenerator = null;
        try {
            $previousGenerator = SnowflakeRuntime::generator();
        } catch (\Sandadmin\Infra\Id\SnowflakeConfigException) {
            $previousGenerator = null;
        }
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $database = DatabaseConfig::normalize(['url' => $url]);
        $holder = new \PDO(DatabaseConfig::buildPdoDsn($database), $database['user'], $database['password']);
        $scriptFile = null;
        try {
            putenv('SAND_IDGEN_CLI_NODE_RANGE=740-740');
            putenv('SAND_IDGEN_MAX_CLOCK_BACKWARDS_MS=10');
            CliSnowflake::mountPdo($holder);
            $scriptFile = tempnam(sys_get_temp_dir(), 'legacy-cli-lock-');
            self::assertIsString($scriptFile);
            $root = dirname(__DIR__, 5);
            file_put_contents($scriptFile, sprintf(<<<'PHP'
<?php
declare(strict_types=1);
use Sandadmin\Infra\Db\DatabaseConfig;
use Sandadmin\Infra\Id\CliSnowflake;
require %s;
putenv('SAND_IDGEN_CLI_NODE_RANGE=740-740');
putenv('SAND_IDGEN_MAX_CLOCK_BACKWARDS_MS=10');
$config = DatabaseConfig::normalize(['url' => %s]);
$pdo = new PDO(DatabaseConfig::buildPdoDsn($config), $config['user'], $config['password']);
try {
    CliSnowflake::mountPdo($pdo);
    exit(0);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage());
    exit(1);
}
PHP, var_export($root . '/server/vendor/autoload.php', true), var_export($url, true)));
            $process = proc_open(implode(' ', [escapeshellarg(PHP_BINARY), escapeshellarg($scriptFile)]), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($process);
            self::assertNotSame(0, $exit);
            self::assertIsString($stderr);
            self::assertStringContainsString('占满', $stderr);
        } finally {
            if (is_string($scriptFile) && is_file($scriptFile)) {
                unlink($scriptFile);
            }
            if ($oldRange === false) {
                putenv('SAND_IDGEN_CLI_NODE_RANGE');
            } else {
                putenv('SAND_IDGEN_CLI_NODE_RANGE=' . $oldRange);
            }
            if ($oldBackwards === false) {
                putenv('SAND_IDGEN_MAX_CLOCK_BACKWARDS_MS');
            } else {
                putenv('SAND_IDGEN_MAX_CLOCK_BACKWARDS_MS=' . $oldBackwards);
            }
            if ($previousGenerator instanceof SnowflakeGenerator) {
                SnowflakeRuntime::mount($previousGenerator);
            } else {
                SnowflakeRuntime::reset();
            }
            $holder = null;
        }
    }

    public function testPackageOpsCliBootsPolicyAndWritesAuditId(): void
    {
        $kid = 'integration-cli-' . bin2hex(random_bytes(4));
        $keypair = sodium_crypto_sign_keypair();
        $publicFile = tempnam(sys_get_temp_dir(), 'legacy-pub-');
        self::assertIsString($publicFile);
        file_put_contents($publicFile, base64_encode(sodium_crypto_sign_publickey($keypair)));
        $trustDir = sys_get_temp_dir() . '/legacy-trust-' . bin2hex(random_bytes(4));
        self::assertTrue(mkdir($trustDir, 0700));
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $environment = getenv();
        $environment['SAND_DB_URL'] = $url;
        $environment['SAND_PACKAGE_OPS_ACTOR'] = 'integration';
        $environment['SAND_IDGEN_CLI_NODE_RANGE'] = '700-710';
        $environment['SAND_IDGEN_MAX_CLOCK_BACKWARDS_MS'] = '10';
        $root = dirname(__DIR__, 5);
        $command = implode(' ', [
            escapeshellarg(PHP_BINARY),
            escapeshellarg($root . '/tools/package-ops'),
            'trust-add',
            escapeshellarg($kid),
            escapeshellarg($publicFile),
            '--trust-dir',
            escapeshellarg($trustDir),
        ]);
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        foreach ([$publicFile, $trustDir . '/whitelist.json', $trustDir . '/.whitelist.lock'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($trustDir);
        self::assertSame(0, $exit, 'package-ops leased CLI 启动失败：' . (is_string($stderr) ? $stderr : ''));
        self::assertIsString($stdout);
        self::assertStringContainsString($kid, $stdout);

        $statement = self::pdo()->prepare(
            "SELECT id FROM sand_system_audit_log WHERE action = 'package_trust_add' AND target_id = :kid"
        );
        $statement->execute(['kid' => $kid]);
        LegacyIdFixture::assertSnowflakeId($statement->fetchColumn());
    }

    public function testSwitchBackToDatabaseDefaultDoesNotReuseCommittedIds(): void
    {
        $dialect = SqlDialect::fromPdo(self::pdo());
        $seed = $dialect->pdoInsertAndReturn(
            self::pdo(),
            'INSERT INTO sand_system_file (original_name, kind, media_type, extension, size_bytes, sha256, storage_key, visibility, purpose, usage_tracked, uploader_id)'
            . ' VALUES (:name, :kind, :media, :ext, :size, :sha, :storage, :visibility, :purpose, :tracked, :uploader)',
            [
                'name' => '切换前默认行.pdf',
                'kind' => 'document',
                'media' => 'application/pdf',
                'ext' => 'pdf',
                'size' => 10,
                'sha' => hash('sha256', 'default-before-switch'),
                'storage' => bin2hex(random_bytes(16)),
                'visibility' => 'private',
                'purpose' => 'attachment',
                'tracked' => 0,
                'uploader' => self::$userId,
            ],
            'sand_system_file',
            ['id'],
        );
        $seedValue = $seed['id'] ?? null;
        if (!is_int($seedValue) && !(is_string($seedValue) && ctype_digit($seedValue))) {
            throw new \LogicException('切换前默认行缺少 bigint 主键');
        }
        $seedId = (int) $seedValue;
        self::assertGreaterThan(0, $seedId);

        $repo = new PdoFileRepository(self::pdo());
        $row = new FileDraft(
            originalName: '切回默认.pdf',
            kind: FileKind::Document,
            mediaType: 'application/pdf',
            extension: 'pdf',
            sizeBytes: 128,
            sha256: hash('sha256', 'switch-back'),
            storageKey: bin2hex(random_bytes(16)),
            visibility: FileVisibility::Private,
            purpose: FilePurpose::Attachment,
            usageTracked: false,
            uploaderId: self::$userId,
        );
        $leasedId = $repo->insert($row);
        LegacyIdFixture::assertSnowflakeId($leasedId);

        LegacyIdFixture::restoreEnv($this->envBackup);
        $this->envBackup = LegacyIdFixture::backupEnv();
        $defaultRow = new FileDraft(
            originalName: '切回默认后.pdf',
            kind: $row->kind,
            mediaType: $row->mediaType,
            extension: $row->extension,
            sizeBytes: $row->sizeBytes,
            sha256: hash('sha256', 'switch-back-default'),
            storageKey: bin2hex(random_bytes(16)),
            visibility: $row->visibility,
            purpose: $row->purpose,
            usageTracked: false,
            uploaderId: self::$userId,
        );
        $defaultId = $repo->insert($defaultRow);
        self::assertNotSame($leasedId, $defaultId);
        self::assertGreaterThan($seedId, $defaultId, '默认序列必须继续推进，不能复用切换前已提交行');
        if ($dialect->isMysql()) {
            self::assertGreaterThan($leasedId, $defaultId, 'MySQL auto_increment 必须越过显式大 id');
        } else {
            self::assertLessThan($leasedId, $defaultId, 'PostgreSQL identity 不应被显式雪花劫持');
        }
        self::assertNotNull($repo->findById($seedId));
        self::assertNotNull($repo->findById($leasedId));
        self::assertNotNull($repo->findById($defaultId));
    }

    public function testDuplicateOrDeniedIdNeverCommits(): void
    {
        $mounted = SnowflakeRuntime::generator();
        $clock = new class implements Clock {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-01-02T00:00:00+00:00');
            }
        };
        try {
            SnowflakeRuntime::reset();
            SnowflakeRuntime::mount(new SnowflakeGenerator(17, $clock, 10));
            $first = SnowflakeRuntime::next();
            $repo = new PdoFileRepository(self::pdo());
            $row = new FileDraft(
                originalName: '冲突占用.pdf',
                kind: FileKind::Document,
                mediaType: 'application/pdf',
                extension: 'pdf',
                sizeBytes: 128,
                sha256: hash('sha256', 'duplicate-target'),
                storageKey: bin2hex(random_bytes(16)),
                visibility: FileVisibility::Private,
                purpose: FilePurpose::Attachment,
                usageTracked: false,
                uploaderId: self::$userId,
            );
            $insert = self::pdo()->prepare(
                'INSERT INTO sand_system_file (id, original_name, kind, media_type, extension, size_bytes, sha256, storage_key, visibility, purpose, usage_tracked, uploader_id)'
                . ' VALUES (:id, :name, :kind, :media, :ext, :size, :sha, :storage, :visibility, :purpose, :tracked, :uploader)'
            );
            $insert->execute([
                'id' => $first,
                'name' => '冲突占位.pdf',
                'kind' => 'document',
                'media' => 'application/pdf',
                'ext' => 'pdf',
                'size' => 10,
                'sha' => hash('sha256', 'occupied'),
                'storage' => bin2hex(random_bytes(16)),
                'visibility' => 'private',
                'purpose' => 'attachment',
                'tracked' => 0,
                'uploader' => self::$userId,
            ]);

            SnowflakeRuntime::reset();
            SnowflakeRuntime::mount(new SnowflakeGenerator(17, $clock, 10));
            try {
                $repo->insert($row);
                self::fail('重复雪花 id 不应提交');
            } catch (\Throwable) {
                $this->addToAssertionCount(1);
            }
            $count = self::pdo()->prepare('SELECT COUNT(*) FROM sand_system_file WHERE original_name = :name');
            $count->execute(['name' => '冲突占用.pdf']);
            self::assertSame(0, (int) $count->fetchColumn());

            LegacyIdFixture::restoreEnv($this->envBackup);
            $this->envBackup = LegacyIdFixture::enableLeased(self::pdo(), (string) (PHP_INT_MAX - 1));
            try {
                $repo->insert($row);
                self::fail('未越过下界的发号不应提交');
            } catch (\Throwable) {
                $this->addToAssertionCount(1);
            }
            $count->execute(['name' => '冲突占用.pdf']);
            self::assertSame(0, (int) $count->fetchColumn());
        } finally {
            SnowflakeRuntime::reset();
            SnowflakeRuntime::mount($mounted);
        }
    }


    public function testCompatModeKeepsDialectSplitForLegacyMysqlWriters(): void
    {
        $compatBackup = LegacyIdFixture::backupEnv();
        foreach (['DB_LEGACY_SNOWFLAKE_FLOOR', 'DB_LEGACY_SNOWFLAKE_EVIDENCE', 'DB_LEGACY_SNOWFLAKE_TABLES', 'DB_LEGACY_SNOWFLAKE_TASK_RUN', 'DB_LEGACY_SNOWFLAKE_DRAIN_FILE'] as $name) {
            putenv($name);
        }
        putenv('DB_LEGACY_SNOWFLAKE_MODE=compat');
        \Sandadmin\Infra\Id\LegacyIdPolicy::resetForTests();
        try {
            $dialect = SqlDialect::fromPdo(self::pdo());
            $expectSnowflake = $dialect->isMysql();
            $exportId = UserExportFile::write($this->connection(), "name,phone\n兼容,13900000013\n", self::$userId);
            if ($expectSnowflake) {
                LegacyIdFixture::assertSnowflakeId($exportId);
            } else {
                self::assertLessThan(1_000_000_000_000, $exportId);
            }

            $service = new UserService($this->connection(), new OrgAudit($this->connection()), new OrgIdempotency(null));
            $issueSession = new \ReflectionMethod(UserService::class, 'issueSession');
            $issueSession->setAccessible(true);
            $token = bin2hex(random_bytes(32));
            $issueSession->invoke($service, self::$userId, $token, '127.0.0.1', 'compat-integration');
            $sessionValue = $this->connection()->fetchOne(
                'SELECT id FROM sand_system_session WHERE token_hash = ?',
                [hash('sha256', $token)],
            );
            if (!is_int($sessionValue) && !(is_string($sessionValue) && ctype_digit($sessionValue))) {
                throw new \LogicException('compat 会话缺少 bigint 主键');
            }
            $sessionId = (int) $sessionValue;
            if ($expectSnowflake) {
                LegacyIdFixture::assertSnowflakeId($sessionId);
            } else {
                self::assertLessThan(1_000_000_000_000, $sessionId);
            }
        } finally {
            LegacyIdFixture::restoreEnv($compatBackup);
        }
    }

    private function connection(): Connection
    {
        $connection = self::$connection;
        if (!$connection instanceof Connection) {
            throw new \LogicException('测试数据库未连接');
        }

        return $connection;
    }
}
