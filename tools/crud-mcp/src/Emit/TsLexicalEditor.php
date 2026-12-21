<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Emit;

use Sandadmin\CrudMcp\Contract\CrudMcpException;
use Sandadmin\CrudMcp\Contract\ErrorCode;

/**
 * 经 TypeScript Compiler API 的 TS/TSX 词法替换客户端。
 */
final readonly class TsLexicalEditor
{
    public function __construct(
        private string $scriptPath = '',
    ) {
    }

    public function replaceOnce(string $source, string $symbol, string $replacement): string
    {
        return $this->run($source, $symbol, $replacement, null);
    }

    public function replaceAt(string $source, string $symbol, string $replacement, int $occurrence): string
    {
        return $this->run($source, $symbol, $replacement, $occurrence);
    }

    public function insertOnce(string $source, string $kind, string $target, string $text, string $guard): string
    {
        $input = [
            'source' => $source,
            'insert' => ['kind' => $kind, 'target' => $target],
            'text' => $text,
            'guard' => $guard,
        ];

        return $this->request($input);
    }

    private function run(string $source, string $symbol, string $replacement, ?int $occurrence): string
    {
        $input = [
            'source' => $source,
            'symbol' => $symbol,
            'replacement' => $replacement,
        ];
        if ($occurrence !== null) {
            $input['occurrence'] = $occurrence;
        }

        return $this->request($input);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function request(array $input): string
    {
        $script = $this->scriptPath !== '' ? $this->scriptPath : dirname(__DIR__, 2) . '/node/ts-lexical.mjs';
        if (!is_file($script)) {
            $this->reject('TypeScript 词法执行程序不存在', ['path' => $script]);
        }
        $json = json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            $this->reject('无法编码 TypeScript 替换请求', []);
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = @proc_open(['node', $script], $descriptors, $pipes);
        if (!is_resource($process)) {
            $this->reject('无法启动 node 子进程', ['script' => $script]);
        }
        fwrite($pipes[0], $json);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        if ($exitCode !== 0 || !is_string($stdout)) {
            $this->reject('TypeScript 词法替换失败', [
                'exit_code' => $exitCode,
                'stderr' => trim(is_string($stderr) ? $stderr : ''),
            ]);
        }
        $decoded = json_decode(trim($stdout), true);
        if (!is_array($decoded) || !isset($decoded['content']) || !is_string($decoded['content'])) {
            $this->reject('TypeScript 词法执行程序返回损坏', ['stdout' => substr($stdout, 0, 200)]);
        }

        return $decoded['content'];
    }

    /**
     * @param array<string, mixed> $context
     */
    private function reject(string $message, array $context): never
    {
        throw new CrudMcpException(ErrorCode::INVALID_ARGUMENT, $message, $context);
    }
}
