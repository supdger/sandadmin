<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace App\Tests\Unit\Mcp\Dev;

use App\Mcp\Dev\DevServerFactory;
use App\Mcp\Dev\StdioServer;
use PHPUnit\Framework\TestCase;

/** stdio JSON-RPC 协议交互。 */
final class StdioProtocolTest extends TestCase
{
    private StdioServer $server;

    protected function setUp(): void
    {
        $this->server = DevServerFactory::createUnchecked(dirname(__DIR__, 5));
    }

    public function testInitializeAndCapabilityLists(): void
    {
        $initialize = $this->request(1, 'initialize');
        self::assertSame('2.0', $initialize['jsonrpc'] ?? null);
        self::assertSame(1, $initialize['id'] ?? null);
        $result = $initialize['result'] ?? null;
        self::assertIsArray($result);
        self::assertSame('sandadmin-dev-mcp', is_array($result['serverInfo'] ?? null) ? ($result['serverInfo']['name'] ?? null) : null);

        $tools = $this->request(2, 'tools/list');
        $toolsResult = $tools['result'] ?? null;
        self::assertIsArray($toolsResult);
        $toolEntries = $toolsResult['tools'] ?? null;
        self::assertIsArray($toolEntries);
        $names = [];
        foreach ($toolEntries as $tool) {
            if (is_array($tool) && is_string($tool['name'] ?? null)) {
                $names[] = $tool['name'];
            }
        }
        sort($names);
        self::assertSame([
            'sand_dev_inspect_conventions',
            'sand_dev_inspect_project',
            'sand_dev_inspect_schema',
        ], $names);

        $resources = $this->request(3, 'resources/list');
        self::assertIsArray($resources['result'] ?? null);
        $prompts = $this->request(4, 'prompts/list');
        self::assertIsArray($prompts['result'] ?? null);
    }

    public function testToolResourceAndPromptCalls(): void
    {
        $tool = $this->request(10, 'tools/call', [
            'name' => 'sand_dev_inspect_conventions',
            'arguments' => [],
        ]);
        $result = $tool['result'] ?? null;
        self::assertIsArray($result);
        self::assertSame(false, $result['isError'] ?? null);
        self::assertIsArray($result['structuredContent'] ?? null);

        $resource = $this->request(11, 'resources/read', ['uri' => 'sanddev://spec/generated-manual-boundary']);
        $resourceResult = $resource['result'] ?? null;
        self::assertIsArray($resourceResult);
        $contents = $resourceResult['contents'] ?? null;
        self::assertIsArray($contents);
        $first = $contents[0] ?? null;
        self::assertIsArray($first);
        self::assertIsString($first['text'] ?? null);
        self::assertStringContainsString('生成区', (string) $first['text']);

        $prompt = $this->request(12, 'prompts/get', [
            'name' => 'sand_dev_blueprint_flow',
            'arguments' => ['goal' => '补一个只读示例模块'],
        ]);
        $promptResult = $prompt['result'] ?? null;
        self::assertIsArray($promptResult);
        self::assertIsArray($promptResult['messages'] ?? null);
    }

    public function testPingResultIsJsonObject(): void
    {
        self::assertSame(
            '{"jsonrpc":"2.0","id":30,"result":{}}',
            $this->server->handleLine('{"jsonrpc":"2.0","id":30,"method":"ping","params":{}}'),
        );
    }

    public function testNotificationsAndErrorsFollowJsonRpc(): void
    {
        self::assertNull($this->server->handleLine('{"jsonrpc":"2.0","method":"notifications/initialized","params":{}}'));

        $unknown = $this->request(20, 'no/such-method');
        $error = $unknown['error'] ?? null;
        self::assertIsArray($error);
        self::assertSame(-32601, $error['code'] ?? null);

        $parseError = $this->server->handleLine('{not-json');
        self::assertNotNull($parseError);
        $decoded = $this->decodeObject($parseError);
        $errorDetails = $decoded['error'] ?? null;
        self::assertIsArray($errorDetails);
        self::assertSame(-32700, $errorDetails['code'] ?? null);
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function request(int $id, string $method, array $params = []): array
    {
        $encodedParams = json_encode($params, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        self::assertIsString($encodedParams);
        $line = '{"jsonrpc":"2.0","id":' . $id . ',"method":"' . $method . '","params":' . $encodedParams . '}';
        $response = $this->server->handleLine($line);
        self::assertNotNull($response);

        return $this->decodeObject($response);
    }

    /** @return array<string, mixed> */
    private function decodeObject(string $json): array
    {
        $decoded = json_decode($json, true);
        self::assertIsArray($decoded);
        $object = [];
        foreach ($decoded as $key => $value) {
            self::assertIsString($key);
            $object[$key] = $value;
        }

        return $object;
    }
}
