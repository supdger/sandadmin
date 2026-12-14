<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package\Lifecycle;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleAction;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleEvent;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleException;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleHook;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleRecord;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecyclePhase;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleState;
use Sandadmin\Infra\Plugin\Lifecycle\MemoryStateStore;
use Sandadmin\Module\Package\Lifecycle\PackageExecutorOperation;
use Sandadmin\Module\Package\Lifecycle\PluginHookDispatcher;
use Sandadmin\Module\Package\Lifecycle\PluginLifecycleService;
use Sandadmin\Module\Package\PluginPackageExecutor;
use Sandadmin\Module\Package\PluginPackageRollback;

/** PackageOps 桥：生命周期动作经清晰接口进入既有执行器，失败结果转成回滚异常。 */
final class PackageExecutorOperationTest extends TestCase
{
    public function testInstallDelegatesPackageParameters(): void
    {
        $executor = new FakePackageExecutor();
        $operation = new PackageExecutorOperation(
            $executor,
            PluginLifecycleAction::Install,
            '/tmp/sand-hello.zip',
            str_repeat('a', 64),
            '/tmp/sand-hello.sig',
            true,
        );

        $operation->run($this->event(PluginLifecycleAction::Install));

        self::assertSame('/tmp/sand-hello.zip', $executor->zipFile);
        self::assertSame(str_repeat('a', 64), $executor->sha256);
        self::assertSame('/tmp/sand-hello.sig', $executor->signatureFile);
        self::assertTrue($executor->allowUnsigned);
        self::assertSame(1, $executor->installCount);
    }

    public function testServiceInstallUsesPackageExecutorBridge(): void
    {
        $executor = new FakePackageExecutor();
        $service = new PluginLifecycleService(new MemoryStateStore(), new PluginHookDispatcher());
        $operation = new PackageExecutorOperation($executor, PluginLifecycleAction::Install, '/tmp/sand-hello.zip');

        $service->install('default', 'sand-hello', '1.0.0', $operation);

        self::assertSame(PluginLifecycleState::Installed, $service->record('default', 'sand-hello')->state);
        self::assertSame(1, $executor->installCount);
    }

    public function testUninstallUsesEventPluginAndDataPolicy(): void
    {
        $executor = new FakePackageExecutor();
        $operation = new PackageExecutorOperation(
            $executor,
            PluginLifecycleAction::Uninstall,
            dataPolicy: 'export-delete',
        );

        $operation->run($this->event(PluginLifecycleAction::Uninstall));

        self::assertSame('sand-hello', $executor->app);
        self::assertSame('export-delete', $executor->dataPolicy);
        self::assertSame(1, $executor->uninstallCount);
    }

    public function testFailedPackageResultBecomesLifecycleException(): void
    {
        $executor = new FakePackageExecutor('failed', ['包签名无效']);
        $operation = new PackageExecutorOperation($executor, PluginLifecycleAction::Install, '/tmp/sand-hello.zip');

        try {
            $operation->run($this->event(PluginLifecycleAction::Install));
            self::fail('PackageOps 失败结果没有转成生命周期异常');
        } catch (PluginLifecycleException $error) {
            self::assertSame(['包签名无效'], $error->problems());
        }
    }

    public function testUnsupportedActionRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new PackageExecutorOperation(new FakePackageExecutor(), PluginLifecycleAction::Enable);
    }

    public function testMissingZipRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new PackageExecutorOperation(new FakePackageExecutor(), PluginLifecycleAction::Upgrade);
    }


    public function testAfterHookFailureRestoresPackageFiles(): void
    {
        $root = sys_get_temp_dir() . '/sand-package-rollback-' . bin2hex(random_bytes(6));
        $pluginDir = $root . '/plugin';
        $workDir = $root . '/work';
        mkdir($pluginDir . '/sand-hello/nested', 0700, true);
        mkdir($workDir, 0700, true);
        chmod($pluginDir . '/sand-hello', 0755);
        chmod($pluginDir . '/sand-hello/nested', 0750);
        file_put_contents($pluginDir . '/sand-hello/version.txt', 'old');
        $executor = new FakePackageExecutor();
        $executor->targetFile = $pluginDir . '/sand-hello/version.txt';
        $executor->replacement = 'new';
        $store = new MemoryStateStore();
        $store->save(new PluginLifecycleRecord('default', 'sand-hello', PluginLifecycleState::Installed, '1.0.0'));
        $dispatcher = new PluginHookDispatcher();
        $dispatcher->register('default', 'sand-hello', new AfterHookFailure());
        $service = new PluginLifecycleService($store, $dispatcher);
        $operation = new PackageExecutorOperation(
            $executor,
            PluginLifecycleAction::Upgrade,
            '/tmp/sand-hello.zip',
            pluginDir: $pluginDir,
            workDir: $workDir,
        );

        try {
            $service->upgrade('default', 'sand-hello', '1.1.0', $operation);
            self::fail('后置钩子失败必须让升级进入回滚');
        } catch (PluginLifecycleException) {
            self::assertSame('old', file_get_contents($pluginDir . '/sand-hello/version.txt'));
            self::assertSame(0755, fileperms($pluginDir . '/sand-hello') & 0777);
            self::assertSame(0750, fileperms($pluginDir . '/sand-hello/nested') & 0777);
            self::assertSame(1, $executor->rollbackRegistrationCount);
            self::assertSame('1.0.0', $executor->rollbackVersion);
        }

        self::removeTree($root);
    }

    public function testFailedOperationBeforeMutationKeepsOriginalTreeInPlace(): void
    {
        $root = sys_get_temp_dir() . '/sand-package-unchanged-' . bin2hex(random_bytes(6));
        $pluginDir = $root . '/plugin';
        $workDir = $root . '/work';
        mkdir($pluginDir . '/sand-hello', 0700, true);
        mkdir($workDir, 0700, true);
        file_put_contents($pluginDir . '/sand-hello/version.txt', 'old');
        $inode = fileinode($pluginDir . '/sand-hello');
        self::assertIsInt($inode);
        $executor = new FakePackageExecutor('failed', ['验签前失败']);
        $store = new MemoryStateStore();
        $store->save(new PluginLifecycleRecord('default', 'sand-hello', PluginLifecycleState::Installed, '1.0.0'));
        $service = new PluginLifecycleService($store, new PluginHookDispatcher());
        $operation = new PackageExecutorOperation(
            $executor,
            PluginLifecycleAction::Upgrade,
            '/tmp/sand-hello.zip',
            pluginDir: $pluginDir,
            workDir: $workDir,
        );

        try {
            $service->upgrade('default', 'sand-hello', '1.1.0', $operation);
            self::fail('执行器失败没有进入生命周期回滚');
        } catch (PluginLifecycleException) {
            self::assertSame($inode, fileinode($pluginDir . '/sand-hello'));
            self::assertSame('old', file_get_contents($pluginDir . '/sand-hello/version.txt'));
        }

        self::removeTree($root);
    }

    public function testFailedOperationAlreadyRestoredKeepsOriginalTreeInPlace(): void
    {
        $root = sys_get_temp_dir() . '/sand-package-restored-' . bin2hex(random_bytes(6));
        $pluginDir = $root . '/plugin';
        $workDir = $root . '/work';
        mkdir($pluginDir . '/sand-hello', 0700, true);
        mkdir($workDir, 0700, true);
        file_put_contents($pluginDir . '/sand-hello/manifest.json', json_encode(['version' => '1.0.0']) ?: '');
        file_put_contents($pluginDir . '/sand-hello/version.txt', 'old');
        clearstatcache(true, $pluginDir . '/sand-hello');
        $inode = fileinode($pluginDir . '/sand-hello');
        self::assertIsInt($inode);
        $executor = new FakePackageExecutor('failed', ['契约收集失败'], 'collect');
        $store = new MemoryStateStore();
        $store->save(new PluginLifecycleRecord('default', 'sand-hello', PluginLifecycleState::Installed, '1.0.0'));
        $service = new PluginLifecycleService($store, new PluginHookDispatcher());
        $operation = new PackageExecutorOperation(
            $executor,
            PluginLifecycleAction::Upgrade,
            '/tmp/sand-hello.zip',
            pluginDir: $pluginDir,
            workDir: $workDir,
        );

        try {
            $service->upgrade('default', 'sand-hello', '1.1.0', $operation);
            self::fail('执行器失败没有进入生命周期回滚');
        } catch (PluginLifecycleException) {
            clearstatcache(true, $pluginDir . '/sand-hello');
            self::assertSame($inode, fileinode($pluginDir . '/sand-hello'));
            self::assertSame('old', file_get_contents($pluginDir . '/sand-hello/version.txt'));
            self::assertSame(1, $executor->rollbackRegistrationCount);
        }

        self::removeTree($root);
    }

    private static function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $child = $path . '/' . $entry;
            if (is_dir($child)) {
                self::removeTree($child);
            } elseif (is_file($child)) {
                unlink($child);
            }
        }
        rmdir($path);
    }

    private function event(PluginLifecycleAction $action): PluginLifecycleEvent
    {
        return new PluginLifecycleEvent(
            'default',
            'sand-hello',
            $action,
            PluginLifecyclePhase::Before,
            PluginLifecycleState::Uninstalled,
            PluginLifecycleState::Installed,
            null,
            '1.0.0',
        );
    }
}

final class AfterHookFailure implements PluginLifecycleHook
{
    public function handle(PluginLifecycleEvent $event): void
    {
        if ($event->phase === PluginLifecyclePhase::After) {
            throw new \RuntimeException('after failed');
        }
    }

    public function rollback(PluginLifecycleEvent $event): void
    {
    }
}

final class FakePackageExecutor implements PluginPackageExecutor, PluginPackageRollback
{
    public int $installCount = 0;
    public int $upgradeCount = 0;
    public int $uninstallCount = 0;
    public ?string $zipFile = null;
    public ?string $sha256 = null;
    public ?string $signatureFile = null;
    public bool $allowUnsigned = false;
    public bool $preserveBackup = false;
    public ?string $app = null;
    public ?string $dataPolicy = null;
    public ?string $targetFile = null;
    public ?string $replacement = null;
    public ?string $rollbackVersion = null;
    public int $rollbackRegistrationCount = 0;

    /**
     * @param list<string> $problems
     */
    public function __construct(
        private readonly string $result = 'ok',
        private readonly array $problems = [],
        private readonly string $stage = 'execute',
    ) {
    }

    public function install(
        string $zipFile,
        ?string $sha256,
        ?string $signatureFile = null,
        bool $allowUnsigned = false,
    ): array {
        $this->installCount++;
        $this->zipFile = $zipFile;
        $this->sha256 = $sha256;
        $this->signatureFile = $signatureFile;
        $this->allowUnsigned = $allowUnsigned;
        $this->replaceTarget();

        return $this->result();
    }

    public function upgrade(
        string $zipFile,
        ?string $sha256,
        ?string $signatureFile = null,
        bool $allowUnsigned = false,
        bool $preserveBackup = false,
    ): array {
        $this->upgradeCount++;
        $this->zipFile = $zipFile;
        $this->sha256 = $sha256;
        $this->signatureFile = $signatureFile;
        $this->allowUnsigned = $allowUnsigned;
        $this->preserveBackup = $preserveBackup;
        $this->replaceTarget();

        return $this->result();
    }

    public function uninstall(string $app, string $dataPolicy = 'keep', bool $preserveBackup = false): array
    {
        $this->uninstallCount++;
        $this->app = $app;
        $this->dataPolicy = $dataPolicy;

        return $this->result();
    }

    public function rollbackSuccessfulAction(string $app, ?string $version): void
    {
        $this->rollbackRegistrationCount++;
        $this->rollbackVersion = $version;
    }

    private function replaceTarget(): void
    {
        if ($this->targetFile !== null && $this->replacement !== null) {
            file_put_contents($this->targetFile, $this->replacement, LOCK_EX);
        }
    }

    /** @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string} */
    private function result(): array
    {
        return [
            'result' => $this->result,
            'app' => 'sand-hello',
            'version' => '1.0.0',
            'stage' => $this->stage,
            'problems' => $this->problems,
            'sha256_verified' => true,
            'signature_verified' => true,
            'data_removed' => false,
            'error_code' => null,
        ];
    }
}
