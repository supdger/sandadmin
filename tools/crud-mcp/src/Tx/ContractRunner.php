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
     * 默认执行入口只复制构建脚本本身；vendor 用候选树内的极薄 shim 指向宿主只读 autoload。
     * 这样脚本计算的仓库根仍是隔离候选树，不会把产物写回宿主仓库。
     */
    private function prepareDefaultScript(string $candidateRoot, string $hostRoot): string
    {
        if ($candidateRoot === $hostRoot || str_starts_with($candidateRoot . '/', $hostRoot . '/')) {
            throw new CrudMcpException(
                ErrorCode::TX_CONTRACT_FAILED,
                '隔离候选树不能位于宿主仓库内，拒绝默认 contract-build',
                ['candidate_root' => $candidateRoot, 'host_root' => $hostRoot],
            );
        }
        $toolSource = $hostRoot . '/tools/contract-build';
        $vendorSource = $hostRoot . '/server/vendor/autoload.php';
        if (!is_file($toolSource) || is_link($toolSource) || !is_file($vendorSource) || is_link($vendorSource)) {
            throw new CrudMcpException(
                ErrorCode::TX_CONTRACT_FAILED,
                '宿主仓库缺少只读 contract-build 或 vendor autoload',
                ['tool' => $toolSource, 'vendor' => $vendorSource],
            );
        }

        $script = $candidateRoot . '/tools/contract-build';
        $autoload = $candidateRoot . '/server/vendor/autoload.php';
        foreach ([dirname($script), dirname($autoload)] as $dir) {
            if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new CrudMcpException(
                    ErrorCode::TX_CONTRACT_FAILED,
                    '无法准备隔离 contract-build 目录',
                    ['dir' => $dir],
                );
            }
        }
        if (!@copy($toolSource, $script)) {
            throw new CrudMcpException(
                ErrorCode::TX_CONTRACT_FAILED,
                '无法复制宿主 contract-build 到隔离候选树',
                ['source' => $toolSource, 'target' => $script],
            );
        }
        $shim = "<?php

declare(strict_types=1);

// 只读转接到宿主 vendor；构建输入与输出仍以隔离候选树为根。
return require "
            . var_export($vendorSource, true) . ";
";
        if (@file_put_contents($autoload, $shim) === false) {
            throw new CrudMcpException(
                ErrorCode::TX_CONTRACT_FAILED,
                '无法写入隔离 vendor autoload shim',
                ['target' => $autoload],
            );
        }

        return $script;
    }

    private function cleanupDefaultScript(string $candidateRoot): void
    {
        foreach ([$candidateRoot . '/tools/contract-build', $candidateRoot . '/server/vendor/autoload.php'] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    private function hostRoot(?string $hostRepoRoot): string
    {
        $raw = $hostRepoRoot;
        if ($raw === null || trim($raw) === '') {
            $fromEnv = getenv('SANDADMIN_CRUD_MCP_HOST_ROOT');
            $raw = is_string($fromEnv) && $fromEnv !== '' ? $fromEnv : dirname(__DIR__, 4);
        }
        $resolved = realpath($raw);
        if ($resolved === false || !is_dir($resolved)) {
            throw new CrudMcpException(
                ErrorCode::TX_CONTRACT_FAILED,
                '宿主仓库根目录不存在，无法只读引用构建工具与 vendor',
                ['host_root' => $raw],
            );
        }

        return rtrim(str_replace('\\', '/', $resolved), '/');
    }

    /**
     * @param list<string>|null $customCommand 自定义命令数组（为空时默认调用候选树内 tools/contract-build）
     */
    public function __construct(
        private ?array $customCommand = null,
    ) {
    }

    public function run(string $candidateRoot, ?string $hostRepoRoot = null): ContractRunResult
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
            $script = $this->prepareDefaultScript($resolved, $this->hostRoot($hostRepoRoot));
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
        if ($this->customCommand === null) {
            $this->cleanupDefaultScript($resolved);
        }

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
