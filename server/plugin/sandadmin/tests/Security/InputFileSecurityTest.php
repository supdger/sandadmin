<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Security;

use PHPUnit\Framework\Attributes\Group;
use Sandadmin\Application\File\BoundedCopier;
use Sandadmin\Application\File\UploadService;
use Sandadmin\Domain\File\FileException;
use Sandadmin\Domain\File\FileVisibility;
use Sandadmin\Infra\Db\Exception\InvalidQueryException;
use Sandadmin\Infra\Db\Query\ListQuery;
use Sandadmin\Infra\File\FinfoMimeSniffer;
use Sandadmin\Infra\File\LocalFileStorage;
use Sandadmin\Infra\File\PdoFileRepository;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgSql;
use Sandadmin\Module\Org\UserRepository;
use Sandadmin\Tests\Support\FileKit;

#[Group('security')]
final class InputFileSecurityTest extends SecurityCase
{
    private const PNG = "\x89PNG\r\n\x1a\n\x00\x00\x00\x0DIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89";

    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();
        if (isset($this->conn)) {
            $this->root = FileKit::scratchRoot();
        }
    }

    protected function tearDown(): void
    {
        if ($this->root !== '') {
            FileKit::removeTree($this->root);
        }
        parent::tearDown();
    }

    public function testUploadPathNeutralized(): void
    {
        $deptId = $this->addDept('安测文件部');
        $userId = $this->addUser($deptId, '13800121501', '安测上传员');
        $stream = FileKit::stream(self::PNG . 'path');
        $record = $this->uploads()->upload($stream, null, '../../../etc/passwd.png', FileVisibility::Private, null, $userId);
        fclose($stream);

        self::assertSame('passwd.png', $record->originalName);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{32}\z/', $record->storageKey);
        self::assertStringNotContainsString('..', $record->storageKey);
        self::assertStringNotContainsString('/', $record->storageKey);
        self::assertFileDoesNotExist($this->root . '/../passwd.png');
    }

    public function testForgedMimeRejected(): void
    {
        $deptId = $this->addDept('安测类型部');
        $userId = $this->addUser($deptId, '13800121502', '安测类型员');
        $cases = [
            [self::PNG . 'fake-text', 'fake.txt'],
            ['plain text file', 'fake.png'],
            ['plain text file', 'no-extension'],
            [self::PNG . 'fake-exe', 'fake.exe'],
        ];
        foreach ($cases as [$content, $name]) {
            $stream = FileKit::stream($content);
            try {
                $this->uploads()->upload($stream, null, $name, FileVisibility::Private, null, $userId);
                self::fail('伪造或不合法文件类型必须拒绝：' . $name);
            } catch (FileException $error) {
                self::assertSame('FILE_TYPE_NOT_ALLOWED', $error->errorCode);
                self::assertSame(422, $error->status);
            } finally {
                fclose($stream);
            }
        }
    }

    public function testSqlInjectionContained(): void
    {
        $deptId = $this->addDept('安测注入部');
        $userId = $this->addUser($deptId, '13800121503', '安测注入员');
        $super = new OrgActor(0, '安测超管', null, true, ['*']);
        $keyword = "%'; DROP TABLE sand_system_user;--";
        $page = $this->kernel->users->search(['keyword' => $keyword], $super);

        self::assertSame(0, $page['total']);
        $exists = $this->conn->fetchOne('SELECT COUNT(*) FROM sand_system_user WHERE id = ?', [$userId]);
        self::assertSame(1, OrgSql::int($exists));

        try {
            $query = ListQuery::fromArray(['sort' => 'password_hash']);
            $paginate = new \ReflectionMethod(UserRepository::class, 'paginate');
            $paginate->setAccessible(true);
            $paginate->invoke(new UserRepository($this->conn), $query);
            self::fail('未登记排序字段必须拒绝');
        } catch (InvalidQueryException) {
        }
    }

    public function testResponsesHideSecrets(): void
    {
        $deptId = $this->addDept('安测响应部');
        $roleId = $this->addRole('安测响应角色', 'self');
        $super = new OrgActor(0, '安测超管', null, true, ['*']);
        $created = $this->kernel->users->create([
            'nickname' => '安测响应员',
            'phone' => '13800121504',
            'password' => self::PASSWORD,
            'dept_id' => $deptId,
            'role_ids' => [$roleId],
        ], $super, 'req-sec-response', '127.0.0.1', 'phpunit');

        $this->assertNoSecretKeys($created);
        $shown = $this->kernel->users->show(OrgSql::int($created['id'] ?? null), $super);
        $this->assertNoSecretKeys($shown);
        self::assertStringNotContainsString(self::PASSWORD, (string) json_encode($shown, JSON_UNESCAPED_UNICODE));
    }

    private function uploads(): UploadService
    {
        $native = $this->conn->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $native);

        return new UploadService(
            LocalFileStorage::open($this->root),
            new PdoFileRepository($native),
            FileKit::config(),
            new FinfoMimeSniffer(),
            new BoundedCopier(),
        );
    }

    /** @param array<string, mixed> $payload */
    private function assertNoSecretKeys(array $payload): void
    {
        $forbidden = ['password', 'password_hash', 'session_token', 'token', 'private_key', 'secret', 'captcha_key'];
        $walk = function (array $items) use (&$walk, $forbidden): void {
            foreach ($items as $key => $value) {
                if (is_string($key)) {
                    self::assertNotContains(strtolower($key), $forbidden);
                }
                if (is_array($value)) {
                    $walk($value);
                }
            }
        };
        $walk($payload);
    }
}
