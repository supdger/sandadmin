<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace App\Mcp\Dev;

/** JSON-RPC 2.0 MCP 方法分发器；stdio 传输层只负责逐行读写。 */
final class McpDispatcher
{
    private const PROTOCOL_VERSION = '2024-11-05';

    public function __construct(
        private readonly ToolRegistry $tools,
        private readonly ResourceRegistry $resources,
        private readonly PromptRegistry $prompts,
    ) {
    }

    public function handleLine(string $line): ?string
    {
        $decoded = json_decode($line, true);
        if (!is_array($decoded)) {
            return $this->encodeError(null, -32700, 'Parse error');
        }
        if (array_is_list($decoded)) {
            return $this->encodeError(null, -32600, 'Invalid Request: batch is not supported');
        }
        $response = $this->handleMessage($this->stringKeyedObject($decoded));
        if ($response === null) {
            return null;
        }
        $json = json_encode($response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            return $this->encodeError(null, -32603, 'Internal error');
        }

        return $json;
    }

    /**
     * @param array<string, mixed> $message
     *
     * @return array<string, mixed>|null
     */
    public function handleMessage(array $message): ?array
    {
        $hasId = array_key_exists('id', $message);
        $id = null;
        if ($hasId) {
            $rawId = $message['id'];
            if (!is_string($rawId) && !is_int($rawId) && $rawId !== null) {
                return $this->error(null, -32600, 'Invalid Request: id must be string, integer or null');
            }
            $id = $rawId;
        }
        if (($message['jsonrpc'] ?? null) !== '2.0' || !is_string($message['method'] ?? null)) {
            return $hasId ? $this->error($id, -32600, 'Invalid Request') : null;
        }
        $method = $message['method'];
        $rawParams = $message['params'] ?? [];
        if (!is_array($rawParams)) {
            return $hasId ? $this->error($id, -32602, 'Invalid params') : null;
        }
        try {
            $params = $this->stringKeyedObject($rawParams);
        } catch (\InvalidArgumentException) {
            return $hasId ? $this->error($id, -32602, 'Invalid params: must be an object') : null;
        }

        try {
            $result = $this->invoke($method, $params);
        } catch (\OutOfBoundsException $error) {
            return $hasId ? $this->error($id, -32601, $error->getMessage()) : null;
        } catch (\InvalidArgumentException $error) {
            return $hasId ? $this->error($id, -32602, $error->getMessage()) : null;
        } catch (\Throwable) {
            return $hasId ? $this->error($id, -32603, 'Internal error') : null;
        }

        if (!$hasId) {
            return null;
        }

        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $result,
        ];
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>|\stdClass
     */
    private function invoke(string $method, array $params): array|\stdClass
    {
        return match ($method) {
            'initialize' => $this->initialize(),
            'ping' => new \stdClass(),
            'tools/list' => ['tools' => $this->tools->list()],
            'tools/call' => $this->callTool($params),
            'resources/list' => ['resources' => $this->resources->list()],
            'resources/read' => $this->readResource($params),
            'prompts/list' => ['prompts' => $this->prompts->list()],
            'prompts/get' => $this->getPrompt($params),
            'notifications/initialized', 'notifications/cancelled' => [],
            default => throw new \OutOfBoundsException('Method not found: ' . $method),
        };
    }

    /** @return array<string, mixed> */
    private function initialize(): array
    {
        return [
            'protocolVersion' => self::PROTOCOL_VERSION,
            'capabilities' => [
                'tools' => ['listChanged' => false],
                'resources' => ['subscribe' => false, 'listChanged' => false],
                'prompts' => ['listChanged' => false],
            ],
            'serverInfo' => [
                'name' => 'sandadmin-dev-mcp',
                'version' => '0.1.0',
            ],
            'instructions' => '只读探查优先；蓝图必须经人工确认后才能落盘。本服务不提供 AI 自批落盘工具。',
        ];
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function callTool(array $params): array
    {
        $name = $params['name'] ?? null;
        if (!is_string($name) || trim($name) === '') {
            throw new \InvalidArgumentException('tools/call params.name 必填');
        }
        $arguments = $params['arguments'] ?? [];
        if (!is_array($arguments)) {
            throw new \InvalidArgumentException('tools/call params.arguments 必须是对象');
        }
        $structured = $this->tools->call($name, $this->stringKeyedObject($arguments));
        $json = json_encode($structured, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            throw new \RuntimeException('工具结果编码失败');
        }

        return [
            'content' => [
                [
                    'type' => 'text',
                    'text' => $json,
                ],
            ],
            'structuredContent' => $structured,
            'isError' => false,
        ];
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function readResource(array $params): array
    {
        $uri = $params['uri'] ?? null;
        if (!is_string($uri) || trim($uri) === '') {
            throw new \InvalidArgumentException('resources/read params.uri 必填');
        }

        return ['contents' => [$this->resources->read($uri)]];
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function getPrompt(array $params): array
    {
        $name = $params['name'] ?? null;
        if (!is_string($name) || trim($name) === '') {
            throw new \InvalidArgumentException('prompts/get params.name 必填');
        }
        $rawArguments = $params['arguments'] ?? [];
        if (!is_array($rawArguments)) {
            throw new \InvalidArgumentException('prompts/get params.arguments 必须是对象');
        }
        $arguments = [];
        foreach ($rawArguments as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $arguments[$key] = $value;
            }
        }

        return $this->prompts->get($name, $arguments);
    }

    /**
     * @param array<mixed, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function stringKeyedObject(array $input): array
    {
        $object = [];
        foreach ($input as $key => $value) {
            if (!is_string($key)) {
                throw new \InvalidArgumentException('JSON object contains a non-string key');
            }
            $object[$key] = $value;
        }

        return $object;
    }

    /** @return array<string, mixed> */
    private function error(string|int|null $id, int $code, string $message): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ];
    }

    private function encodeError(string|int|null $id, int $code, string $message): string
    {
        $json = json_encode($this->error($id, $code, $message), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return is_string($json) ? $json : '{"jsonrpc":"2.0","id":null,"error":{"code":-32603,"message":"Internal error"}}';
    }
}
