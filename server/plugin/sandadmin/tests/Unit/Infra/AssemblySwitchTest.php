<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\AssemblySwitch;
use Sandadmin\Infra\KernelLocationException;
use Sandadmin\Infra\KernelPathOptions;
use Sandadmin\Infra\KernelPaths;
use Sandadmin\Tests\Support\HostFixture;

/**
 * 装配开关优先级与字面量解析单测。
 */
final class AssemblySwitchTest extends TestCase
{
    private const HOST_SWITCH = 'config/plugin/sandadmin/assembly.php';
    private const KERNEL_SWITCH = 'plugin/sandadmin/config/assembly.php';

    private HostFixture $host;

    protected function setUp(): void
    {
        $this->host = new HostFixture('sand-switch-');
        $this->host->write('plugin/sandadmin/src/.keep', '');
        $this->host->write('plugin/sandadmin/config/app.php', "<?php\n");
        $this->host->write('config/plugin/sandadmin/assembly/releases/rel-1/.keep', '');
        $this->host->write('config/plugin/sandadmin/assembly/current.json', '{"release_id":"rel-1"}');
    }

    protected function tearDown(): void
    {
        putenv('SAND_ASSEMBLY_ROOT');
        $this->host->remove();
    }

    public function testShippedDefaultIsClosed(): void
    {
        $default = (string) file_get_contents(dirname(__DIR__, 3) . '/config/assembly.php');
        $this->host->write(self::KERNEL_SWITCH, $default);

        $switch = AssemblySwitch::read($this->host->root, $this->host->root . '/plugin/sandadmin');

        self::assertFalse($switch->enabled);
        self::assertNull($switch->root);
        self::assertNull($switch->activeRelease);
        self::assertNull($switch->activePath);
        self::assertFalse($this->paths()->assemblyEnabled());
    }

    public function testHostDisabledWinsOverEveryActivationSource(): void
    {
        $this->host->write(self::KERNEL_SWITCH, "<?php\nreturn ['enabled' => true];\n");
        $this->host->write(
            self::HOST_SWITCH,
            "<?php\nreturn ['enabled' => false, 'active_release' => 'rel-1', 'active_path' => 'config/plugin/sandadmin/assembly/releases/rel-1'];\n",
        );
        putenv('SAND_ASSEMBLY_ROOT=' . $this->host->assemblyDir());

        foreach ([
            new KernelPathOptions(),
            new KernelPathOptions(activeReleaseId: 'rel-1'),
            new KernelPathOptions(activeAssemblyPath: $this->host->assemblyDir() . '/releases/rel-1'),
            new KernelPathOptions(activeReleaseId: 'rel-1', assemblyEnabled: true),
        ] as $options) {
            $paths = $this->paths($options);
            self::assertFalse($paths->assemblyEnabled());
            self::assertNull($paths->activeAssembly());
        }
    }

    public function testActivationPathAloneNeverEnables(): void
    {
        $this->host->write(self::HOST_SWITCH, "<?php\nreturn ['active_release' => 'rel-1'];\n");

        self::assertFalse($this->paths()->assemblyEnabled());
        self::assertFalse($this->paths(new KernelPathOptions(activeReleaseId: 'rel-1'))->assemblyEnabled());
    }

    public function testHostSwitchOverridesKernelDefaultPerKey(): void
    {
        $this->host->write(self::KERNEL_SWITCH, "<?php\nreturn ['enabled' => false, 'active_release' => 'rel-1'];\n");
        $this->host->write(self::HOST_SWITCH, "<?php\n\ndeclare(strict_types=1);\n\nreturn [\n    // on\n    'enabled' => true,\n];\n");

        $paths = $this->paths();

        self::assertTrue($paths->assemblyEnabled());
        self::assertSame($this->host->assemblyDir() . '/releases/rel-1', $paths->activeAssembly());
        self::assertFalse($this->paths(new KernelPathOptions(assemblyEnabled: false))->assemblyEnabled());
    }

    /** @return iterable<string, array{string}> */
    public static function nonLiteralSwitches(): iterable
    {
        yield '环境变量' => ["<?php\nreturn ['enabled' => env('SAND_ASSEMBLY', true)];\n"];
        yield '字符串布尔' => ["<?php\nreturn ['enabled' => 'false'];\n"];
        yield '空启用值' => ["<?php\nreturn ['enabled' => null];\n"];
        yield '前置语句' => ["<?php\nputenv('A=1');\nreturn ['enabled' => true];\n"];
        yield '后置语句' => ["<?php\nreturn ['enabled' => true]; phpinfo();\n"];
        yield '未知键' => ["<?php\nreturn ['enable' => true];\n"];
        yield '重复键' => ["<?php\nreturn ['enabled' => false, 'enabled' => true];\n"];
        yield '缺少逗号' => ["<?php\nreturn ['enabled' => true 'root' => null];\n"];
        yield '残缺条目' => ["<?php\nreturn ['enabled' =>];\n"];
        yield '空文件' => [''];
    }

    #[DataProvider('nonLiteralSwitches')]
    public function testNonLiteralSwitchFailsClosed(string $content): void
    {
        $this->host->write(self::HOST_SWITCH, $content);

        $this->expectException(KernelLocationException::class);
        $this->expectExceptionMessage('装配开关');
        $this->paths();
    }

    private function paths(KernelPathOptions $options = new KernelPathOptions()): KernelPaths
    {
        return KernelPaths::fromHostRoot($this->host->root, options: $options);
    }
}
