<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Tx;

use Sandadmin\CrudMcp\Contract\CrudMcpException;
use Sandadmin\CrudMcp\Contract\ErrorCode;

/**
 * 受控调用隔离候选树中的 tools/contract-build 并收集执行报告。
 */
final readonly class ContractRunner implements ContractRunnerInterface
{
    /**
     * @param list<string>|null $customCommand 自定义命令数组（为空时默认调用候选树内 tools/contract-build）
     */
    public function __construct(
        private ?array $customCommand = null,
    ) {
    }

    public function run(string $candidateRoot): ContractRunResult
    {
        $resolved = realpath($candidateRoot);
        if ($resolved === false || !is_dir($resolved)) {
            throw new CrudMcpException(
                ErrorCode::TX_CONTRACT_FAILED,
                '隔离候选树根目录不存在',
                ['candidate_root' => $candidateRoot],
            );
        }

        $reportFile = $resolved . '/.crud-mcp-contract-report.json';
        if ($this->customCommand !== null) {
            $command = $this->customCommand;
        } else {
            $script = $resolved . '/tools/contract-build';
            if (!is_file($script)) {
                throw new CrudMcpException(
                    ErrorCode::TX_CONTRACT_FAILED,
                    '候选树中缺少 tools/contract-build',
                    ['script' => $script],
                );
            }
            $command = [PHP_BINARY, $script, '--report', $reportFile];
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = @proc_open($command, $descriptors, $pipes, $resolved);
        if (!is_resource($process)) {
            throw new CrudMcpException(
                ErrorCode::TX_CONTRACT_FAILED,
                '无法启动 contract-build 子进程',
                ['candidate_root' => $resolved],
            );
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        $report = [];
        if (is_file($reportFile)) {
            $raw = @file_get_contents($reportFile);
            @unlink($reportFile);
            if (is_string($raw)) {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    /** @var array<string, mixed> $decoded */
                    $report = $decoded;
                }
            }
        }

        if ($exitCode !== 0) {
            throw new CrudMcpException(
                ErrorCode::TX_CONTRACT_FAILED,
                'contract-build 执行失败',
                [
                    'exit_code' => $exitCode,
                    'stdout' => trim($stdout === false ? '' : $stdout),
                    'stderr' => trim($stderr === false ? '' : $stderr),
                ],
            );
        }

        return new ContractRunResult(
            exitCode: $exitCode,
            stdout: $stdout === false ? '' : $stdout,
            stderr: $stderr === false ? '' : $stderr,
            report: $report,
        );
    }
}
