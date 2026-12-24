<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace App\Tests\Unit\Mcp\Dev;

use App\Mcp\Dev\ResourceRegistry;
use PHPUnit\Framework\TestCase;

/** 资源只读取仓库内稳定的普通文件，拒绝路径替换时不输出文件内容。 */
final class ResourceRegistryTest extends TestCase
{
    private const CREDENTIAL = 'fake-resource-password-for-no-leak-assertion';

    /** @var list<string> */
    private array $directories = [];

    protected function tearDown(): void
    {
        foreach ($this->directories as $directory) {
            $this->removeDirectory($directory);
        }
    }

    public function testRegularResourcesRetainMetadataAndTextLimit(): void
    {
        $root = $this->fixture();
        $registry = new ResourceRegistry($root);
        self::assertSame(
            ['uri' => 'sanddev://spec/agents', 'mimeType' => 'text/markdown', 'text' => 'public agents'],
            $registry->read('sanddev://spec/agents'),
        );
        self::assertSame('public conventions', $registry->read('sanddev://spec/api-conventions')['text']);
        file_put_contents($root . '/contract/openapi.yaml', str_repeat('x', 200001));
        self::assertSame(
            str_repeat('x', 200000) . "\n\n[内容过长，已按 MCP 资源上限截断]\n",
            $registry->read('sanddev://spec/contract-sample')['text'],
        );
    }

    public function testRelativeRootsRemainSupported(): void
    {
        $root = $this->fixture();
        $workingDirectory = getcwd();
        self::assertIsString($workingDirectory);
        chdir(__DIR__);
        try {
            self::assertSame('public agents', (new ResourceRegistry('./' . basename($root)))->read('sanddev://spec/agents')['text']);
        } finally {
            chdir($workingDirectory);
        }
    }

    public function testFileAndDirectorySymlinksAreRejectedWithoutLeakingCredentials(): void
    {
        $outside = $this->fixture();
        file_put_contents($outside . '/secret.env', self::CREDENTIAL);
        foreach (['file', 'directory', 'root'] as $kind) {
            $root = $this->fixture();
            if ($kind === 'file') {
                unlink($root . '/AGENTS.md');
                symlink($outside . '/secret.env', $root . '/AGENTS.md');
                $uri = 'sanddev://spec/agents';
            } elseif ($kind === 'directory') {
                rename($root . '/contract', $root . '/original-contract');
                file_put_contents($outside . '/api-conventions.md', self::CREDENTIAL);
                symlink($outside, $root . '/contract');
                $uri = 'sanddev://spec/api-conventions';
            } else {
                symlink($outside, $root . '/linked-root');
                $root .= '/linked-root';
                $uri = 'sanddev://spec/agents';
            }
            $this->assertUnreadable(new ResourceRegistry($root), $uri);
        }
    }

    public function testTraversalAndMissingFilesDoNotExposePrivateContents(): void
    {
        $root = $this->fixture();
        file_put_contents($root . '/.env', self::CREDENTIAL);
        $registry = new ResourceRegistry($root);
        $this->assertUnreadable($registry, 'sanddev://spec/../../.env');
        unlink($root . '/AGENTS.md');
        $this->assertUnreadable($registry, 'sanddev://spec/agents');
    }

    public function testHardLinksAndUnknownUriCredentialsAreNotReturned(): void
    {
        $root = $this->fixture();
        file_put_contents($root . '/.env', self::CREDENTIAL);
        unlink($root . '/AGENTS.md');
        link($root . '/.env', $root . '/AGENTS.md');
        $registry = new ResourceRegistry($root);
        $this->assertUnreadable($registry, 'sanddev://spec/agents');
        try {
            $registry->read('sanddev://spec/' . self::CREDENTIAL);
            self::fail('未知资源必须拒绝');
        } catch (\InvalidArgumentException $error) {
            self::assertSame('未知资源', $error->getMessage());
        }
    }

    public function testIdentityChangesBeforeOpenAndDuringReadAreRejectedWithoutLeakage(): void
    {
        foreach (['before-open', 'during-read-file', 'during-read-directory', 'during-read-content', 'during-read-root', 'during-read-same-size', 'short-digest', 'short-read'] as $phase) {
            $root = $this->fixture();
            file_put_contents($root . '/secret.env', self::CREDENTIAL);
            file_put_contents($root . '/private-conventions.md', self::CREDENTIAL);
            $source = <<<'PHP'
namespace App\Mcp\Dev {
    function lstat(string $filename) {
        $stat = \lstat($filename);
        // 固定秒级时间桶，避免跨秒调度偶然让同秒改写回归假绿。
        if ($GLOBALS['phase'] === 'during-read-same-size' && $filename === $GLOBALS['root'] . '/AGENTS.md') {
            $stat['mtime'] = $GLOBALS['initialStat']['mtime'];
            $stat['ctime'] = $GLOBALS['initialStat']['ctime'];
        }
        return $stat;
    }
    function fstat($stream) {
        $stat = \fstat($stream);
        if ($GLOBALS['phase'] === 'during-read-same-size') {
            $stat['mtime'] = $GLOBALS['initialStat']['mtime'];
            $stat['ctime'] = $GLOBALS['initialStat']['ctime'];
        }
        return $stat;
    }
    function hash_update_stream(\HashContext $context, $stream, int $length): int {
        return \hash_update_stream($context, $stream, $GLOBALS['phase'] === 'short-digest' ? 1 : $length);
    }
    function fopen(string $filename, string $mode) {
        if ($GLOBALS['phase'] === 'before-open') {
            \rename($filename, $filename . '.original');
            \symlink($GLOBALS['root'] . '/secret.env', $filename);
        }
        return \fopen($filename, $mode);
    }
    function stream_get_contents($stream, int $length) {
        $root = $GLOBALS['root'];
        if ($GLOBALS['phase'] === 'during-read-file') {
            \rename($root . '/AGENTS.md', $root . '/original-agents');
            \symlink($root . '/secret.env', $root . '/AGENTS.md');
        } elseif ($GLOBALS['phase'] === 'during-read-directory') {
            \rename($root . '/contract', $root . '/original-contract');
            \mkdir($root . '/contract');
            \symlink($root . '/private-conventions.md', $root . '/contract/api-conventions.md');
        } elseif ($GLOBALS['phase'] === 'during-read-content') {
            \file_put_contents($root . '/AGENTS.md', \file_get_contents($root . '/secret.env'));
        } elseif ($GLOBALS['phase'] === 'during-read-root') {
            \rename($root, $root . '.original');
            \mkdir($root);
            \copy($root . '.original/secret.env', $root . '/AGENTS.md');
        } elseif ($GLOBALS['phase'] === 'during-read-same-size') {
            $before = \stat($root . '/AGENTS.md');
            \file_put_contents($root . '/AGENTS.md', 'fake-secret13');
            \touch($root . '/AGENTS.md', $before['mtime'], $before['atime']);
        }
        return \stream_get_contents($stream, $GLOBALS['phase'] === 'short-read' ? 1 : $length);
    }
}
namespace {
    require $argv[1];
    $GLOBALS['root'] = $argv[2];
    $GLOBALS['phase'] = $argv[3];
    $GLOBALS['initialStat'] = \stat($argv[2] . '/AGENTS.md');
    $uri = $argv[3] === 'during-read-directory' ? 'sanddev://spec/api-conventions' : 'sanddev://spec/agents';
    try {
        echo json_encode(['response' => (new \App\Mcp\Dev\ResourceRegistry($argv[2]))->read($uri)], JSON_THROW_ON_ERROR);
    } catch (\InvalidArgumentException $error) {
        echo json_encode(['error' => $error->getMessage()], JSON_THROW_ON_ERROR);
    }
}
PHP;
            $process = proc_open(
                [PHP_BINARY, '-r', $source, dirname(__DIR__, 4) . '/app/Mcp/Dev/ResourceRegistry.php', $root, $phase],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
            );
            self::assertIsResource($process);
            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $phase . ': ' . $stderr);
            if ($phase === 'during-read-root') {
                $this->directories[] = $root . '.original';
            }
            self::assertIsString($stdout);
            self::assertSame('', $stderr, $phase);
            self::assertStringNotContainsString(self::CREDENTIAL, $stdout . $stderr, $phase);
            self::assertStringNotContainsString('fake-secret13', $stdout . $stderr, $phase);
            $result = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($result);
            self::assertArrayNotHasKey('response', $result, $phase);
            self::assertSame(
                '资源文件不可读：' . ($phase === 'during-read-directory' ? 'contract/api-conventions.md' : 'AGENTS.md'),
                $result['error'] ?? null,
                $phase,
            );
        }
    }

    private function fixture(): string
    {
        $root = __DIR__ . '/.resource-registry-' . bin2hex(random_bytes(6));
        mkdir($root . '/contract', 0775, true);
        $this->directories[] = $root;
        file_put_contents($root . '/AGENTS.md', 'public agents');
        file_put_contents($root . '/contract/api-conventions.md', 'public conventions');
        file_put_contents($root . '/contract/openapi.yaml', 'public contract');

        return $root;
    }

    private function assertUnreadable(ResourceRegistry $registry, string $uri): void
    {
        try {
            $response = $registry->read($uri);
        } catch (\InvalidArgumentException $error) {
            self::assertStringNotContainsString(self::CREDENTIAL, $error->getMessage());

            return;
        }
        self::assertStringNotContainsString(self::CREDENTIAL, json_encode($response, JSON_THROW_ON_ERROR));
        self::fail('不安全资源必须拒绝读取');
    }

    private function removeDirectory(string $directory): void
    {
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                $this->removeDirectory($path);
            } else {
                unlink($path);
            }
        }
        rmdir($directory);
    }
}
