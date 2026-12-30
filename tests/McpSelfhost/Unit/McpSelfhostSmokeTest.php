<?php

declare(strict_types=1);

namespace Sandadmin\Tests\McpSelfhost;

use PHPUnit\Framework\TestCase;

final class McpSelfhostSmokeTest extends TestCase
{
    public function testSmokeScriptVerifiesCurrentMcpChainEndToEnd(): void
    {
        $root = dirname(__DIR__, 3);
        $script = $root . '/tools/mcp-selfhost-smoke.sh';
        self::assertFileExists($script);
        self::assertTrue(is_executable($script), 'smoke 脚本必须可执行');

        $lines = [];
        $exitCode = 1;
        exec('bash ' . escapeshellarg($script) . ' 2>&1', $lines, $exitCode);
        $output = implode("\n", $lines);

        self::assertSame(0, $exitCode, $output);
        self::assertStringContainsString('server/discover 真实握手', $output);
        self::assertStringContainsString('只读开关下只挂只读工具：total=15 read=15 write=0 high_risk=0', $output);
        self::assertStringContainsString('执行开关打开后三档工具齐备：total=51 read=15 write=32 high_risk=4', $output);
        self::assertStringContainsString('普通写 dry-run 只返回执行计划', $output);
        self::assertStringContainsString('高危写只生成待确认请求', $output);
        self::assertStringContainsString('MCP 路由哨兵块已剔除', $output);
        self::assertStringContainsString('GAP 模块生成器工具未接入当前 PR', $output);
        self::assertStringContainsString('PASS 当前 PR #262 范围内 MCP 自举验证完成', $output);
    }

    public function testSmokeUsesRealHttpAndSandboxWithoutMocks(): void
    {
        $root = dirname(__DIR__, 3);
        $script = file_get_contents($root . '/tools/mcp-selfhost-smoke.sh');
        $client = file_get_contents($root . '/tests/McpSelfhost/bin/mcp-selfhost-client.py');
        self::assertNotFalse($script);
        self::assertNotFalse($client);

        self::assertStringContainsString('mktemp -d', $script);
        self::assertStringContainsString('trap cleanup EXIT INT TERM', $script);
        self::assertStringContainsString('rm -rf "$sandbox"', $script);
        self::assertStringContainsString('config/process.php', $script);
        self::assertStringContainsString('SAND_MCP_SELFHOST_USE_ENV', $script);
        self::assertStringContainsString('已要求真实库只读检查，但 server/.env 不存在', $script);
        self::assertStringContainsString('strip-dev.php', $script);
        self::assertStringContainsString('MCP_SELFHOST_TOKEN="$MCP_TOKEN_VALUE" python3', $script);
        self::assertStringNotContainsString('--token "$MCP_TOKEN_VALUE"', $script);
        self::assertStringContainsString('urllib.request.urlopen', $client);
        self::assertStringContainsString('server/discover', $client);
        self::assertStringContainsString('nextCursor', $client);
        self::assertStringNotContainsString('unittest.mock', $client);
        self::assertStringNotContainsString('MagicMock', $client);
    }
}
