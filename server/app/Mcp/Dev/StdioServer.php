<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace App\Mcp\Dev;

/** 换行分隔 JSON-RPC 2.0 stdio 服务循环。 */
final class StdioServer
{
    public function __construct(private readonly McpDispatcher $dispatcher)
    {
    }

    public function handleLine(string $line): ?string
    {
        return $this->dispatcher->handleLine($line);
    }

    public function run(): int
    {
        while (($line = fgets(STDIN)) !== false) {
            $response = $this->dispatcher->handleLine($line);
            if ($response === null) {
                continue;
            }
            fwrite(STDOUT, $response . "\n");
            fflush(STDOUT);
        }

        return 0;
    }
}
