<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Application\File;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\Group;
use Sandadmin\Domain\File\FileException;
use Sandadmin\Domain\File\FileVisibility;
use Sandadmin\Domain\File\UploadChunk;
use Sandadmin\Domain\File\UploadSession;
use Sandadmin\Domain\File\UploadSessionState;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\File\DbalUploadLedger;
use Sandadmin\Infra\Id\LeasedSnowflakeIssuer;
use Sandadmin\Tests\Integration\Support\IntegrationSnowflakeFactory;
use Sandadmin\Tests\Integration\Support\PgFileCase;

/**
 * 分片账本真实双连接竞态：同一 open 快照被两条连接分别推进，
 * 数据库行锁与条件转换必须让后写者失败，不能悄悄覆盖先到结果。
 */
#[Group('integration')]
final class ChunkUploadLedgerTest extends PgFileCase
{
    private Connection $first;

    private Connection $second;

    protected function setUp(): void
    {
        parent::setUp();
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::fail('需要 SAND_TEST_DB_URL 指向 PostgreSQL 或 MySQL');
        }
        $params = DatabaseUrlParser::parse($url);
        $this->first = DriverManager::getConnection($params);
        $this->second = DriverManager::getConnection($params);
        IntegrationSnowflakeFactory::ensureRuntime();
    }

    protected function tearDown(): void
    {
        if (isset($this->first)) {
            $this->first->close();
        }
        if (isset($this->second)) {
            $this->second->close();
        }
    }

    public function testConflictingChunkAcrossTwoConnectionsIsRejected(): void
    {
        $firstLedger = new DbalUploadLedger($this->first, new LeasedSnowflakeIssuer());
        $secondLedger = new DbalUploadLedger($this->second, new LeasedSnowflakeIssuer());
        $session = $this->session();
        $firstLedger->insert($session);

        $firstSnapshot = $firstLedger->find($session->id);
        $secondSnapshot = $secondLedger->find($session->id);
        self::assertNotNull($firstSnapshot);
        self::assertNotNull($secondSnapshot);

        $firstLedger->save(
            $firstSnapshot->withChunk(new UploadChunk(0, 4, hash('sha256', 'aaaa'))),
            UploadSessionState::Open,
        );
        try {
            $secondLedger->save(
                $secondSnapshot->withChunk(new UploadChunk(0, 4, hash('sha256', 'bbbb'))),
                UploadSessionState::Open,
            );
            self::fail('双连接同序号不同分片不能互相覆盖');
        } catch (FileException $error) {
            self::assertSame('VALIDATION_FAILED', $error->errorCode);
        }

        $stored = $firstLedger->find($session->id);
        self::assertNotNull($stored);
        self::assertSame(hash('sha256', 'aaaa'), $stored->chunks[0]->sha256);
    }

    public function testTerminalStateAcrossTwoConnectionsCannotBeOverwritten(): void
    {
        $firstLedger = new DbalUploadLedger($this->first, new LeasedSnowflakeIssuer());
        $secondLedger = new DbalUploadLedger($this->second, new LeasedSnowflakeIssuer());
        $session = $this->session();
        $firstLedger->insert($session);

        $firstSnapshot = $firstLedger->find($session->id);
        $secondSnapshot = $secondLedger->find($session->id);
        self::assertNotNull($firstSnapshot);
        self::assertNotNull($secondSnapshot);

        $firstLedger->save($firstSnapshot->withState(UploadSessionState::Aborted), UploadSessionState::Open);
        try {
            $secondLedger->save($secondSnapshot->withState(UploadSessionState::Expired), UploadSessionState::Open);
            self::fail('后到终态不能覆盖先到终态');
        } catch (FileException $error) {
            self::assertSame('VALIDATION_FAILED', $error->errorCode);
        }

        $stored = $secondLedger->find($session->id);
        self::assertNotNull($stored);
        self::assertSame(UploadSessionState::Aborted, $stored->state);
    }

    public function testInflightBytesAreCountedByUserAndOrganization(): void
    {
        $ledger = new DbalUploadLedger($this->first, new LeasedSnowflakeIssuer());
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $own = $this->session(sizeBytes: 100, uploaderId: self::$userId);
        $other = $this->session(sizeBytes: 200, uploaderId: self::$otherUserId);
        $ledger->insert($own);
        $ledger->insert($other);

        self::assertSame(['user' => 100, 'org' => 300], $ledger->inflightBytes(1, self::$userId, $now));
        self::assertSame(['user' => 0, 'org' => 0], $ledger->inflightBytes(2, self::$userId, $now));
    }

    public function testInsertWithinQuotaRechecksUserAndOrgTotalsInsideLedger(): void
    {
        $ledger = new DbalUploadLedger($this->first, new LeasedSnowflakeIssuer());
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $ledger->insertWithinQuota($this->session(sizeBytes: 100), 150, 150, $now);

        try {
            $ledger->insertWithinQuota($this->session(sizeBytes: 100), 150, 150, $now);
            self::fail('同一上传人在途总量超限应拒绝');
        } catch (FileException $error) {
            self::assertSame('FILE_TOO_LARGE', $error->errorCode);
        }
        try {
            $ledger->insertWithinQuota($this->session(sizeBytes: 100, uploaderId: self::$otherUserId), 500, 150, $now);
            self::fail('同一组织在途总量超限应拒绝');
        } catch (FileException $error) {
            self::assertSame('FILE_TOO_LARGE', $error->errorCode);
        }
    }

    public function testTerminalChunkRowsAreCleanupRetryQueue(): void
    {
        $ledger = new DbalUploadLedger($this->first, new LeasedSnowflakeIssuer());
        $session = $this->session();
        $ledger->insert($session);
        $withChunk = $session->withChunk(new UploadChunk(0, 4, hash('sha256', 'aaaa')));
        $ledger->save($withChunk, UploadSessionState::Open);
        $ledger->save($withChunk->withState(UploadSessionState::Aborted), UploadSessionState::Open);

        $pending = array_values(array_filter(
            $ledger->terminalWithChunks(),
            static fn (UploadSession $candidate): bool => $candidate->id === $session->id,
        ));
        self::assertCount(1, $pending);
        $candidate = $pending[0] ?? null;
        self::assertNotNull($candidate);
        self::assertArrayHasKey(0, $candidate->chunks);

        $ledger->removeChunk($session->id, 0);
        $remaining = array_filter(
            $ledger->terminalWithChunks(),
            static fn (UploadSession $candidate): bool => $candidate->id === $session->id,
        );
        self::assertSame([], $remaining);
    }

    private function session(int $sizeBytes = 8, ?int $uploaderId = null): UploadSession
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return new UploadSession(
            id: bin2hex(random_bytes(16)),
            orgId: 1,
            originalName: 'a.png',
            extension: 'png',
            sizeBytes: $sizeBytes,
            chunkSize: 4,
            chunkCount: intdiv($sizeBytes + 3, 4),
            sha256: hash('sha256', 'content'),
            state: UploadSessionState::Open,
            chunks: [],
            createTime: $now,
            expireTime: $now->modify('+60 seconds'),
            uploaderId: $uploaderId ?? self::$userId,
            visibility: FileVisibility::Private,
        );
    }
}
