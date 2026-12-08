<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Id;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Id\IdNodeCommand;
use Sandadmin\Infra\Id\IdNodeDialect;
use Sandadmin\Infra\Id\IdNodeRepository;
use Sandadmin\Infra\Id\IdNodeStoreFactory;
use Sandadmin\Infra\Id\IdNodeTarget;
use Sandadmin\Infra\Id\SnowflakeConfig;
use Sandadmin\Infra\Id\SnowflakeConfigException;
use Sandadmin\Infra\Id\SnowflakeUnavailableException;
use Sandadmin\Infra\Id\SnowflakeUnavailableReason;
use Sandadmin\Infra\Migration\MigrationCatalog;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Id\IdWindowWitness;
use Sandadmin\Tests\Support\FileWindowWitness;
use Sandadmin\Tests\Support\IdTestFactory;

/**
 * 节点登记真实双库行为：严格使用正式迁移建立的 0008 表与真实账本，
 * 覆盖独立会话并发领取、独立文件见证下业务库回档拒发、过期旧 worker 晚到、见证拒绝、恢复与登记连接 TLS 拒绝。
 */
final class IdNodeRepositoryTest extends TestCase
{
    private Connection $conn;

    private IdNodeRepository $repository;

    private IdNodeTarget $target;

    private IdNodeDialect $dialect;

    /** @var list<string> */
    private array $witnessFiles = [];

    protected function setUp(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || (!str_starts_with(strtolower($url), 'pgsql://') && !str_starts_with(strtolower($url), 'mysql://'))) {
            self::markTestSkipped('需要 SAND_TEST_DB_URL 指向 PostgreSQL 或 MySQL');
        }
        $this->conn = self::database()->dbal();
        $this->dialect = IdNodeDialect::fromConnection($this->conn);
        $this->assertFormal0008Applied();
        $this->conn->executeStatement('DELETE FROM sand_system_id_node WHERE node_id BETWEEN 100 AND 102');
        $this->repository = new IdNodeRepository($this->conn);
        $this->target = $this->repository->targetIdentity();
    }

    protected function tearDown(): void
    {
        if (isset($this->conn)) {
            $this->conn->executeStatement('DELETE FROM sand_system_id_node WHERE node_id BETWEEN 100 AND 102');
        }
        foreach ($this->witnessFiles as $path) {
            @unlink($path);
            @unlink($path . '.lock');
        }
        $this->witnessFiles = [];
    }

    public function testCompetingWorkersCannotAcquireSameNodeConcurrently(): void
    {
        [$firstCommand] = $this->commands();
        unset($firstCommand);

        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $barrier = sys_get_temp_dir() . '/sand-idnode-barrier-' . bin2hex(random_bytes(6));
        $nowMs = $this->repository->sampleClock()->dbMs;
        $startMs = $nowMs;
        $endMs = $nowMs + 10_000;
        $expireMs = $nowMs + 15_000;

        $workerScript = <<<'PHP'
<?php
require __DIR__ . '/vendor/autoload.php';
$url = $argv[1];
$owner = $argv[2];
$barrier = $argv[3];
$startMs = (int) $argv[4];
$endMs = (int) $argv[5];
$expireMs = (int) $argv[6];

$db = new \Sandadmin\Infra\Db\ProcessDatabase(['url' => $url, 'connect_timeout' => 5]);
$repo = new \Sandadmin\Infra\Id\IdNodeRepository($db->dbal());
$occupy = new \Sandadmin\Infra\Id\IdNodeOccupy(
    100,
    'test-deployment',
    'lease',
    $owner,
    random_bytes(32),
    null,
    $endMs,
);

$deadline = microtime(true) + 5.0;
while (!is_file($barrier) && microtime(true) < $deadline) {
    usleep(5_000);
}
try {
    $result = $repo->acquire($occupy);
    echo json_encode(['ok' => $result->updated, 'owner' => $owner, 'session' => $result->sessionId]) . "\n";
} catch (\Throwable $error) {
    echo json_encode(['ok' => false, 'owner' => $owner, 'error' => $error->getMessage()]) . "\n";
}
PHP;

        $scriptFile = sys_get_temp_dir() . '/sand-idnode-worker-' . bin2hex(random_bytes(6)) . '.php';
        $autoloadDir = dirname(__DIR__, 4);
        file_put_contents($scriptFile, str_replace("__DIR__ . '/vendor/autoload.php'", var_export($autoloadDir . '/vendor/autoload.php', true), $workerScript));

        $owners = [str_repeat('a', 32), str_repeat('b', 32)];
        $procs = [];
        $workerPipes = [];
        try {
            foreach ($owners as $owner) {
                $cmd = [PHP_BINARY, $scriptFile, $url, $owner, $barrier, (string) $startMs, (string) $endMs, (string) $expireMs];
                $pipes = [];
                $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                self::assertIsResource($proc);
                fclose($pipes[0]);
                $procs[] = $proc;
                $workerPipes[] = $pipes;
            }
            usleep(100_000);
            file_put_contents($barrier, 'go');

            $outcomes = [];
            foreach ($procs as $index => $proc) {
                $stdout = stream_get_contents($workerPipes[$index][1]);
                fclose($workerPipes[$index][1]);
                fclose($workerPipes[$index][2]);
                proc_close($proc);
                $decoded = json_decode(trim((string) $stdout), true);
                self::assertIsArray($decoded, '并发 worker 输出非法：' . (string) $stdout);
                $outcomes[] = $decoded;
            }

            $winners = array_values(array_filter($outcomes, static fn (array $item): bool => ($item['ok'] ?? false) === true));
            $losers = array_values(array_filter($outcomes, static fn (array $item): bool => ($item['ok'] ?? false) === false));
            self::assertCount(1, $winners, '并发竞争同一节点必须恰好一方成功');
            self::assertCount(1, $losers, '并发竞争同一节点必须恰好一方失败');
            $winner = $winners[0] ?? [];

            $row = $this->repository->readNode(100);
            self::assertNotNull($row);
            self::assertSame($winner['owner'] ?? null, $row->ownerId);
            self::assertSame($endMs, $row->reservedUntilMs);
            $count = $this->conn->fetchOne('SELECT COUNT(*) FROM sand_system_id_node WHERE node_id = 100');
            self::assertTrue(is_int($count) || (is_string($count) && ctype_digit($count)));
            self::assertSame(1, (int) $count);
        } finally {
            @unlink($barrier);
            @unlink($scriptFile);
        }
    }

    public function testRegistryRollbackCannotReuseLowerWatermark(): void
    {
        [$firstCommand, $secondCommand, $witness] = $this->commands();
        $snapshotFile = sys_get_temp_dir() . '/sand-idnode-backup-' . bin2hex(random_bytes(6)) . '.sql';
        try {
            // 1. 在推进水位之前真实导出业务库登记表旧快照（pg_dump / mysqldump）
            $this->dumpIdNodeTable($snapshotFile);
            self::assertFileExists($snapshotFile);
            self::assertGreaterThan(0, filesize($snapshotFile));

            // 2. 真实领取节点，同时推进业务库与独立文件见证的水位
            $first = $firstCommand->acquire(100);
            $advancedRow = $this->repository->readNode(100);
            self::assertNotNull($advancedRow);
            self::assertSame($first->endMs, $advancedRow->reservedUntilMs);

            // 3. 恢复旧快照模拟真实业务库备份回档（不手写 UPDATE 清水位）
            $this->restoreIdNodeTable($snapshotFile);

            $rolledBackRow = $this->repository->readNode(100);
            self::assertNotNull($rolledBackRow);
            self::assertNull($rolledBackRow->reservedUntilMs, '恢复旧快照后业务库登记行水位必须回到旧值');
            self::assertSame($first->endMs, $witness->readNode(100)->highWatermark(), '独立文件见证必须仍保有高水位');

            // 4. 重新领取必须因业务库水位低于独立见证水位而返回 WatermarkLost
            try {
                $secondCommand->acquire(100);
                self::fail('业务库真实恢复旧快照丢失见证水位时必须拒绝重新发号');
            } catch (SnowflakeUnavailableException $error) {
                self::assertSame(SnowflakeUnavailableReason::WatermarkLost, $error->reason);
            }
        } finally {
            @unlink($snapshotFile);
        }
    }

    private function dumpIdNodeTable(string $snapshotFile): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $parts = parse_url($url);
        self::assertIsArray($parts);
        $host = (string) ($parts['host'] ?? '127.0.0.1');
        $user = rawurldecode((string) ($parts['user'] ?? ''));
        $pass = rawurldecode((string) ($parts['pass'] ?? ''));
        $database = trim((string) ($parts['path'] ?? ''), '/');

        if ($this->dialect === IdNodeDialect::Mysql) {
            $port = (int) ($parts['port'] ?? 3306);
            if (self::hasBinary('mysqldump')) {
                $cmd = sprintf(
                    'MYSQL_PWD=%s mysqldump --protocol=TCP -h %s -P %d -u %s --single-transaction --no-tablespaces --set-gtid-purged=OFF %s sand_system_id_node > %s 2>&1',
                    escapeshellarg($pass),
                    escapeshellarg($host),
                    $port,
                    escapeshellarg($user),
                    escapeshellarg($database),
                    escapeshellarg($snapshotFile),
                );
            } else {
                $cmd = sprintf(
                    'docker run --rm --network host -e MYSQL_PWD=%s mysql:8.4 mysqldump --protocol=TCP -h %s -P %d -u %s --single-transaction --no-tablespaces --set-gtid-purged=OFF %s sand_system_id_node > %s 2>&1',
                    escapeshellarg($pass),
                    escapeshellarg($host),
                    $port,
                    escapeshellarg($user),
                    escapeshellarg($database),
                    escapeshellarg($snapshotFile),
                );
            }
            exec($cmd, $output, $code);
            self::assertSame(0, $code, 'mysqldump 导出旧快照失败：' . implode("\n", $output));

            return;
        }

        $port = (int) ($parts['port'] ?? 5432);
        $serverMajor = $this->postgresServerMajor();
        if (self::pgDumpMajor() === $serverMajor) {
            $cmd = sprintf(
                'PGPASSWORD=%s pg_dump -h %s -p %d -U %s -d %s --clean --if-exists --table=sand_system_id_node --file=%s 2>&1',
                escapeshellarg($pass),
                escapeshellarg($host),
                $port,
                escapeshellarg($user),
                escapeshellarg($database),
                escapeshellarg($snapshotFile),
            );
        } else {
            $dockerHost = PHP_OS_FAMILY === 'Darwin' && in_array($host, ['127.0.0.1', 'localhost'], true)
                ? 'host.docker.internal'
                : $host;
            $networkFlag = PHP_OS_FAMILY === 'Darwin' ? '' : '--network host ';
            $cmd = sprintf(
                'docker run --rm %s-e PGPASSWORD=%s %s pg_dump -h %s -p %d -U %s -d %s --clean --if-exists --table=sand_system_id_node > %s 2>&1',
                $networkFlag,
                escapeshellarg($pass),
                escapeshellarg('postgres:' . $serverMajor),
                escapeshellarg($dockerHost),
                $port,
                escapeshellarg($user),
                escapeshellarg($database),
                escapeshellarg($snapshotFile),
            );
        }
        exec($cmd, $output, $code);
        self::assertSame(0, $code, 'pg_dump 导出旧快照失败：' . implode("\n", $output));
    }

    private function restoreIdNodeTable(string $snapshotFile): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $parts = parse_url($url);
        self::assertIsArray($parts);
        $host = (string) ($parts['host'] ?? '127.0.0.1');
        $user = rawurldecode((string) ($parts['user'] ?? ''));
        $pass = rawurldecode((string) ($parts['pass'] ?? ''));
        $database = trim((string) ($parts['path'] ?? ''), '/');

        if ($this->dialect === IdNodeDialect::Mysql) {
            $port = (int) ($parts['port'] ?? 3306);
            if (self::hasBinary('mysql')) {
                $cmd = sprintf(
                    'MYSQL_PWD=%s mysql --protocol=TCP -h %s -P %d -u %s %s < %s 2>&1',
                    escapeshellarg($pass),
                    escapeshellarg($host),
                    $port,
                    escapeshellarg($user),
                    escapeshellarg($database),
                    escapeshellarg($snapshotFile),
                );
            } else {
                $cmd = sprintf(
                    'docker run --rm -i --network host -e MYSQL_PWD=%s mysql:8.4 mysql --protocol=TCP -h %s -P %d -u %s %s < %s 2>&1',
                    escapeshellarg($pass),
                    escapeshellarg($host),
                    $port,
                    escapeshellarg($user),
                    escapeshellarg($database),
                    escapeshellarg($snapshotFile),
                );
            }
            exec($cmd, $output, $code);
            self::assertSame(0, $code, 'mysql 恢复旧快照失败：' . implode("\n", $output));

            return;
        }

        $port = (int) ($parts['port'] ?? 5432);
        if (self::hasBinary('psql')) {
            $cmd = sprintf(
                'PGPASSWORD=%s psql -v ON_ERROR_STOP=1 -h %s -p %d -U %s -d %s -f %s 2>&1',
                escapeshellarg($pass),
                escapeshellarg($host),
                $port,
                escapeshellarg($user),
                escapeshellarg($database),
                escapeshellarg($snapshotFile),
            );
        } else {
            $serverMajor = $this->postgresServerMajor();
            $cmd = sprintf(
                'docker run --rm -i --network host -e PGPASSWORD=%s %s psql -v ON_ERROR_STOP=1 -h %s -p %d -U %s -d %s < %s 2>&1',
                escapeshellarg($pass),
                escapeshellarg('postgres:' . $serverMajor),
                escapeshellarg($host),
                $port,
                escapeshellarg($user),
                escapeshellarg($database),
                escapeshellarg($snapshotFile),
            );
        }
        exec($cmd, $output, $code);
        self::assertSame(0, $code, 'psql 恢复旧快照失败：' . implode("\n", $output));
    }

    private function postgresServerMajor(): int
    {
        $verNum = $this->conn->fetchOne('SHOW server_version_num');
        self::assertTrue(is_int($verNum) || (is_string($verNum) && ctype_digit($verNum)));

        return intdiv((int) $verNum, 10000);
    }

    private static function pgDumpMajor(): int
    {
        if (!self::hasBinary('pg_dump')) {
            return 0;
        }
        exec('pg_dump --version 2>/dev/null', $lines, $code);
        if ($code !== 0 || !isset($lines[0])) {
            return 0;
        }

        return preg_match('/(\d+)\.\d+/', $lines[0], $match) === 1 ? (int) $match[1] : 0;
    }

    private static function hasBinary(string $binary): bool
    {
        exec('command -v ' . escapeshellarg($binary) . ' >/dev/null 2>&1', result_code: $code);

        return $code === 0;
    }

    public function testLateOldWorkerCannotRewriteOrReleaseAfterExpiredOwnerIsReplaced(): void
    {
        [$firstCommand, $secondCommand] = $this->commands();
        $first = $firstCommand->acquire(100);
        $now = $this->repository->sampleClock()->dbMs;
        $pastExpire = $this->dialect->formatMs($now - 20_000);
        $pastHeartbeat = $this->dialect->formatMs($now - 30_000);
        $this->conn->executeStatement(
            'UPDATE sand_system_id_node SET lease_expire_time = :expire, heartbeat_time = :heartbeat WHERE node_id = 100',
            ['expire' => $pastExpire, 'heartbeat' => $pastHeartbeat],
        );
        $second = $secondCommand->acquire(100);
        self::assertNotSame($first->ownerId, $second->ownerId);
        try {
            $firstCommand->renew($first);
            self::fail('旧 worker 的迟到续租不得改写新持有者');
        } catch (SnowflakeUnavailableException $error) {
            self::assertSame(SnowflakeUnavailableReason::RenewFailed, $error->reason);
        }
        $firstCommand->release($first);
        $row = $this->repository->readNode(100);
        self::assertNotNull($row);
        self::assertSame($second->ownerId, $row->ownerId);
        self::assertSame($second->endMs, $row->reservedUntilMs);
    }

    public function testWitnessRejectionPreventsDatabaseWrite(): void
    {
        [$command, , $witness] = $this->commands();
        $witness->freeze($this->freezeEvidence(), 1);
        try {
            $command->acquire(100);
            self::fail('见证端冻结拒绝时不得领取节点');
        } catch (SnowflakeUnavailableException $error) {
            self::assertSame(SnowflakeUnavailableReason::Frozen, $error->reason);
        }
        $row = $this->repository->readNode(100);
        self::assertNotNull($row);
        self::assertFalse($row->occupied());
        self::assertNull($row->reservedUntilMs);
    }

    public function testRegistryConnectionRejectsInsecureTls(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $insecureUrl = str_contains($url, '?')
            ? $url . '&connect_timeout=2&sslmode=disable'
            : $url . '?connect_timeout=2&sslmode=disable';

        $this->expectException(SnowflakeConfigException::class);
        $config = IdTestFactory::config(['registry_url' => $insecureUrl]);
        IdNodeStoreFactory::create($config);
    }

    public function testRecoveryRestoresMissingRowsOnlyAfterWitnessAuthorization(): void
    {
        [$command, , $witness] = $this->commands();
        $first = $command->acquire(100);
        $witness->freeze($this->freezeEvidence(), 1);
        $this->conn->executeStatement('DELETE FROM sand_system_id_node WHERE node_id IN (100, 101)');
        $command->recover($this->recoveryEvidence());
        self::assertSame('active', $witness->readDomain()->state);
        $restored = $this->repository->readNode(100);
        self::assertNotNull($restored);
        self::assertSame($first->endMs, $restored->reservedUntilMs);
        self::assertFalse($restored->occupied());
        $neverUsed = $this->repository->readNode(101);
        self::assertNotNull($neverUsed);
        self::assertNull($neverUsed->reservedUntilMs);
    }

    public function testRecoveryKeepsFrozenWhenDatabaseWatermarkExceedsEvidence(): void
    {
        [$command, , $witness] = $this->commands();
        $first = $command->acquire(100);
        $witness->freeze($this->freezeEvidence(), 1);
        $this->conn->executeStatement(
            'UPDATE sand_system_id_node SET reserved_until_time = :future WHERE node_id = 100',
            ['future' => $this->dialect->formatMs($first->endMs + 1)],
        );
        try {
            $command->recover($this->recoveryEvidence());
            self::fail('主库水位高于见证证据时禁止覆盖恢复');
        } catch (SnowflakeUnavailableException $error) {
            self::assertSame(SnowflakeUnavailableReason::WatermarkLost, $error->reason);
        }
        self::assertSame('frozen', $witness->readDomain()->state);
    }

    /** @return array{0:IdNodeCommand,1:IdNodeCommand,2:IdWindowWitness} 见证端每次调用从独立文件重载，不依赖本进程内存。 */
    private function commands(): array
    {
        $witnessPath = sys_get_temp_dir() . '/sand-idnode-witness-' . bin2hex(random_bytes(6)) . '.state';
        $this->witnessFiles[] = $witnessPath;
        $witness = new FileWindowWitness($witnessPath, $this->target);
        $config = IdTestFactory::config(['allocation_mode' => 'lease', 'node_id' => '', 'node_range' => '100-102']);
        $firstStore = $this->repository;
        $secondStore = new IdNodeRepository(self::database()->dbal());
        $first = new IdNodeCommand($firstStore, $witness, $config, str_repeat('a', 32));
        $second = new IdNodeCommand($secondStore, $witness, $config, str_repeat('b', 32));
        $first->registerRange($this->registrationEvidence());

        return [$first, $second, $witness];
    }

    private function registrationEvidence(): string
    {
        return implode(';', [
            'target=' . $this->target->digest(),
            'domain=test-domain',
            'deployment=test-deployment',
            'range=100-102',
            'independent_witness=integration-witness-001',
            'old_primary_isolation=integration-isolation-001',
            'clean_range=integration-clean-range-001',
            'approval=integration-approval-001',
        ]);
    }

    private function freezeEvidence(): string
    {
        return implode(';', [
            'target=' . $this->target->digest(),
            'domain=test-domain',
            'independent_witness=integration-freeze-witness-001',
            'freeze=integration-freeze-001',
            'approval=integration-freeze-approval-001',
        ]);
    }

    private function recoveryEvidence(): string
    {
        return implode(';', [
            'target=' . $this->target->digest(),
            'domain=test-domain',
            'old_primary_isolation=integration-isolation-001',
            'recovery=integration-recovery-001',
            'approval=integration-recovery-approval-001',
        ]);
    }

    /** 确认测试目标已通过正式迁移建立 0008 表和真实校验和账本，严禁手造弱表或全零账本。 */
    private function assertFormal0008Applied(): void
    {
        $baseDir = dirname(__DIR__, 4) . '/database/migrations';
        $dir = MigrationDialect::fromConnection($this->conn) === MigrationDialect::Mysql
            ? $baseDir . '/mysql'
            : $baseDir;
        $catalog = MigrationCatalog::load(['host' => $dir]);
        $file0008 = null;
        foreach ($catalog->all() as $file) {
            if ($file->version === '0008') {
                $file0008 = $file;
                break;
            }
        }
        self::assertNotNull($file0008, '迁移目录缺少正式 0008 文件');

        $row = $this->conn->fetchAssociative(
            "SELECT checksum, status FROM sand_system_schema_migration WHERE namespace = 'host' AND version = '0008'",
        );
        self::assertIsArray($row, '测试目标必须先经正式迁移器应用 0008，禁止手造表或伪造账本');
        self::assertSame('applied', $row['status'] ?? null);
        self::assertSame($file0008->checksum, $row['checksum'] ?? null, '0008 账本校验和必须等于正式迁移文件摘要');
    }

    private static function database(): ProcessDatabase
    {
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);

        return new ProcessDatabase(['url' => $url, 'connect_timeout' => 2]);
    }
}
