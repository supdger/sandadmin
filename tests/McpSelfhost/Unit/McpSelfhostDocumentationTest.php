<?php

declare(strict_types=1);

namespace Sandadmin\Tests\McpSelfhost;

use PHPUnit\Framework\TestCase;

final class McpSelfhostDocumentationTest extends TestCase
{
    public function testGuideCoversClientSetupWorkflowsAndTroubleshooting(): void
    {
        $guide = self::readRepoFile('docs/mcp/crud-mcp-guide.md');
        foreach ([
            'Devin',
            'Claude Code',
            'Codex CLI',
            'server/discover',
            'SAND_MCP_WRITE_ENABLED=true',
            'idempotency_key',
            'dry_run=true',
            'pending_request.state=pending',
            '常见报错自查',
            '当前不要这样用',
        ] as $needle) {
            self::assertStringContainsString($needle, $guide);
        }
    }

    public function testFindingsRecordGeneratorAndProductionStripGaps(): void
    {
        $findings = self::readRepoFile('docs/mcp/selfhost-findings.md');
        foreach ([
            'inspect_project',
            'plan_crud',
            'apply_crud',
            'verify_crud',
            'rollback_crud',
            'PR #243 / #246',
            'tools/list` 共 51 个工具：15 个只读、32 个普通写、4 个高危写',
            'McpToolRegistry.php` 仍保留',
            '尚未达到字面 100%',
        ] as $needle) {
            self::assertStringContainsString($needle, $findings);
        }
    }

    private static function readRepoFile(string $path): string
    {
        $root = dirname(__DIR__, 3);
        $content = file_get_contents($root . '/' . $path);
        self::assertNotFalse($content, $path);

        return $content;
    }
}
