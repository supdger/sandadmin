<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace App\Tests\Unit\Mcp\Dev;

use App\Mcp\Dev\ConventionInspector;
use App\Mcp\Dev\ProjectInspector;
use App\Mcp\Dev\SchemaInspector;
use PHPUnit\Framework\TestCase;

/** 只读探针输出。 */
final class ProbeOutputTest extends TestCase
{
    public function testProjectProbeReturnsDirectoriesModulesAndRoutes(): void
    {
        $root = dirname(__DIR__, 5);
        $result = (new ProjectInspector($root))->inspect();
        $directoryStandard = $this->arrayAt($result, 'directory_standard');
        $modules = $this->arrayAt($result, 'modules');
        $routes = $this->arrayAt($result, 'routes');
        $database = $this->arrayAt($result, 'database');

        self::assertSame('server/', $directoryStandard['backend'] ?? null);
        $plugins = $modules['plugins'] ?? null;
        self::assertIsArray($plugins);
        self::assertContains('sandadmin', $plugins);
        self::assertGreaterThan(0, $routes['count'] ?? 0);
        self::assertSame('server/plugin/sandadmin/config/route.generated.php', $routes['source'] ?? null);
        self::assertIsString($database['configured_type'] ?? null);
    }

    public function testSchemaProbeReadsMigrationsWithoutSqlExecution(): void
    {
        $root = dirname(__DIR__, 5);
        $result = (new SchemaInspector($root))->inspect();
        $dialects = $this->arrayAt($result, 'dialects');
        $postgres = $this->arrayAt($dialects, 'postgres');
        $tables = $this->arrayAt($postgres, 'tables');

        self::assertSame(true, $postgres['exists'] ?? null);
        self::assertGreaterThan(0, $postgres['migration_count'] ?? 0);
        self::assertGreaterThan(0, $postgres['table_count'] ?? 0);
        self::assertArrayHasKey('sand_system_user', $tables);
        $note = $result['note'] ?? null;
        self::assertIsString($note);
        self::assertStringContainsString('不执行 SQL', $note);
    }

    public function testConventionProbeReturnsBoundaryRules(): void
    {
        $root = dirname(__DIR__, 5);
        $result = (new ConventionInspector($root))->inspect();
        $permissions = $this->arrayAt($result, 'permission_codes');
        $boundary = $this->arrayAt($result, 'generated_vs_manual');

        self::assertSame('<域>:<资源>:<动作>', $permissions['shape'] ?? null);
        $hardRule = $boundary['hard_rule'] ?? null;
        self::assertIsString($hardRule);
        self::assertStringContainsString('严禁手改生成区', $hardRule);
    }

    /**
     * @param array<string, mixed> $source
     *
     * @return array<string, mixed>
     */
    private function arrayAt(array $source, string $key): array
    {
        $value = $source[$key] ?? null;
        if (!is_array($value)) {
            self::fail($key . ' 应是数组');
        }
        $object = [];
        foreach ($value as $childKey => $childValue) {
            if (!is_string($childKey)) {
                self::fail($key . ' 含非字符串键');
            }
            $object[$childKey] = $childValue;
        }

        return $object;
    }
}
