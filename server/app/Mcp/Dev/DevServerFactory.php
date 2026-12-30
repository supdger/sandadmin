<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace App\Mcp\Dev;

/** 组装开发 MCP。所有对象都是无请求态的显式构造。 */
final class DevServerFactory
{
    /** @throws ProductionEnvironmentException */
    public static function create(string $serverRoot, string $repoRoot): StdioServer
    {
        EnvironmentGuard::assertFromEnvironment($serverRoot);

        return self::createUnchecked($repoRoot);
    }

    public static function createUnchecked(string $repoRoot): StdioServer
    {
        $repoRoot = rtrim($repoRoot, '/');
        $tools = new ToolRegistry(
            new ProjectInspector($repoRoot),
            new SchemaInspector($repoRoot),
            new ConventionInspector($repoRoot),
        );

        return new StdioServer(new McpDispatcher(
            $tools,
            new ResourceRegistry($repoRoot),
            new PromptRegistry(),
        ));
    }
}
