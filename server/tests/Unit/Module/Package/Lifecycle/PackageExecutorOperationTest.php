<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package\Lifecycle;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleAction;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleEvent;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleException;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecyclePhase;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleState;
use Sandadmin\Infra\Plugin\Lifecycle\MemoryStateStore;
use Sandadmin\Module\Package\Lifecycle\PackageExecutorOperation;
use Sandadmin\Module\Package\Lifecycle\PluginHookDispatcher;
use Sandadmin\Module\Package\Lifecycle\PluginLifecycleService;
use Sandadmin\Module\Package\PluginPackageExecutor;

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

final class FakePackageExecutor implements PluginPackageExecutor
{
    public int $installCount = 0;
    public int $upgradeCount = 0;
    public int $uninstallCount = 0;
    public ?string $zipFile = null;
    public ?string $sha256 = null;
    public ?string $signatureFile = null;
    public bool $allowUnsigned = false;
    public ?string $app = null;
    public ?string $dataPolicy = null;

    /**
     * @param list<string> $problems
     */
    public function __construct(
        private readonly string $result = 'ok',
        private readonly array $problems = [],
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

        return $this->result();
    }

    public function upgrade(
        string $zipFile,
        ?string $sha256,
        ?string $signatureFile = null,
        bool $allowUnsigned = false,
    ): array {
        $this->upgradeCount++;
        $this->zipFile = $zipFile;
        $this->sha256 = $sha256;
        $this->signatureFile = $signatureFile;
        $this->allowUnsigned = $allowUnsigned;

        return $this->result();
    }

    public function uninstall(string $app, string $dataPolicy = 'keep'): array
    {
        $this->uninstallCount++;
        $this->app = $app;
        $this->dataPolicy = $dataPolicy;

        return $this->result();
    }

    /** @return array{result: string, app: ?string, version: ?string, stage: string, problems: list<string>, sha256_verified: bool, signature_verified: bool, data_removed: bool, error_code: ?string} */
    private function result(): array
    {
        return [
            'result' => $this->result,
            'app' => 'sand-hello',
            'version' => '1.0.0',
            'stage' => 'execute',
            'problems' => $this->problems,
            'sha256_verified' => true,
            'signature_verified' => true,
            'data_removed' => false,
            'error_code' => null,
        ];
    }
}
