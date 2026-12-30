<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\HostGeneration;
use Sandadmin\Module\Package\FileAssemblyPort;
use Sandadmin\Tests\Support\FileKit;

/** 持久 assembly 的 A/B 顺序发布与逐插件内容身份回归。 */
final class FileAssemblyPortTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = FileKit::scratchRoot();
    }

    protected function tearDown(): void
    {
        if ($this->dir !== '' && is_dir($this->dir)) {
            FileKit::removeTree($this->dir);
            $this->dir = '';
        }
    }

    public function testABPublishOrderAndRollbackAreExplicit(): void
    {
        $port = new FileAssemblyPort($this->dir . '/assembly');
        $a = $this->writeRelease('a-release', ['contract/generated.txt' => 'A'], ['sand-one' => ['manifest' => 'am', 'content' => 'ac']]);
        $b = $this->writeRelease('b-release', ['contract/generated.txt' => 'B'], ['sand-one' => ['manifest' => 'bm', 'content' => 'bc']]);

        $first = $port->activate($a, null);
        self::assertTrue($first->succeeded, implode(';', $first->problems));
        self::assertSame($a, $port->currentReleaseId());

        $wrongOrder = $port->activate($b, null);
        self::assertFalse($wrongOrder->succeeded, 'expectedPrevious 不一致时不得切换代次');
        self::assertSame($a, $port->currentReleaseId());

        $second = $port->activate($b, $a);
        self::assertTrue($second->succeeded, implode(';', $second->problems));
        self::assertSame($b, $port->currentReleaseId());

        $back = $port->rollbackTo($a);
        self::assertTrue($back->succeeded, implode(';', $back->problems));
        self::assertSame($a, $port->currentReleaseId());

        $forward = $port->activate($b, $a);
        self::assertTrue($forward->succeeded, implode(';', $forward->problems));
        self::assertSame($b, $port->currentReleaseId());

        $plugin = $port->releasePluginState($b, 'sand-one');
        self::assertIsArray($plugin);
        self::assertSame(hash('sha256', 'bm'), $plugin['manifest_sha256']);
        self::assertSame(hash('sha256', 'bc'), $plugin['content_sha256']);
    }

    /**
     * @param array<string, string> $artifacts
     * @param array<string, array{manifest: string, content: string}> $plugins
     */
    private function writeRelease(string $sourceHash, array $artifacts, array $plugins): string
    {
        $artifactHashes = [];
        foreach ($artifacts as $rel => $content) {
            $artifactHashes[$rel] = hash('sha256', $content);
        }
        $pluginHashes = [];
        foreach ($plugins as $app => $entry) {
            $pluginHashes[$app] = [
                'manifest_sha256' => hash('sha256', $entry['manifest']),
                'content_sha256' => hash('sha256', $entry['content']),
            ];
        }
        ksort($artifactHashes);
        ksort($pluginHashes);
        $draft = [
            'schema' => 1,
            'source_hash' => $sourceHash,
            'generator_hash' => '',
            'artifacts' => $artifactHashes,
            'plugins' => $pluginHashes,
        ];
        $releaseId = HostGeneration::releaseIdOf($draft);
        $manifest = ['release_id' => $releaseId] + $draft;
        $encoded = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        self::assertIsString($encoded);
        $dir = $this->dir . '/assembly/releases/' . $releaseId;
        foreach ($artifacts as $rel => $content) {
            $file = $dir . '/artifacts/' . $rel;
            if (!is_dir(dirname($file)) && !mkdir(dirname($file), 0755, true)) {
                self::fail('无法创建 assembly 测试目录');
            }
            file_put_contents($file, $content);
        }
        if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
            self::fail('无法创建 assembly 测试目录');
        }
        file_put_contents($dir . '/assembly-manifest.json', $encoded);

        return $releaseId;
    }
}
