<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Contract;

use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\GeneratedIntegrity;
use Sandadmin\Contract\SourceHash;

final class GeneratedIntegrityTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/generated-integrity-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/server/plugin/sandadmin/config', 0o700, true);
        mkdir($this->root . '/server/plugin/sandadmin/contract', 0o700, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
    }

    public function testStandaloneServerUsesEmbeddedContractCopy(): void
    {
        $serverRoot = $this->root . '/server';
        file_put_contents($serverRoot . '/plugin/sandadmin/contract/openapi.yaml', "openapi: 3.1.0\n");
        $hash = SourceHash::compute(['contract/openapi.yaml' => $serverRoot . '/plugin/sandadmin/contract/openapi.yaml']);
        $this->writeArtifacts($serverRoot, $hash);

        GeneratedIntegrity::assert($serverRoot, [$serverRoot . '/plugin/sandadmin/config/route.generated.php']);
        $this->addToAssertionCount(1);
    }

    public function testStandaloneServerWithoutAnyContractDoesNotRefuseStartup(): void
    {
        $serverRoot = $this->root . '/server';
        $this->writeArtifacts($serverRoot, str_repeat('a', 64));

        GeneratedIntegrity::assert($serverRoot, [$serverRoot . '/plugin/sandadmin/config/route.generated.php']);
        $this->addToAssertionCount(1);
    }

    public function testEmbeddedContractMismatchStillFailsClosed(): void
    {
        $serverRoot = $this->root . '/server';
        file_put_contents($serverRoot . '/plugin/sandadmin/contract/openapi.yaml', "openapi: 3.1.0\n");
        $this->writeArtifacts($serverRoot, str_repeat('a', 64));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('契约产物与源不一致');
        GeneratedIntegrity::assert($serverRoot, [$serverRoot . '/plugin/sandadmin/config/route.generated.php']);
    }

    private function writeArtifacts(string $serverRoot, string $hash): void
    {
        file_put_contents(
            $serverRoot . '/plugin/sandadmin/config/route.generated.php',
            "<?php\n// 源哈希: sha256:{$hash}\nreturn [];\n",
        );
        file_put_contents(
            $serverRoot . '/plugin/sandadmin/config/plugin-routes.generated.json',
            json_encode(['_comment' => ['源哈希: sha256:' . $hash], 'routes' => []], JSON_UNESCAPED_UNICODE),
        );
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo) {
                continue;
            }
            if ($file->isDir()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($dir);
    }
}
