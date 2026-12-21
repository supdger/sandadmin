<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Tx;

use Sandadmin\CrudMcp\Contract\CrudMcpException;
use Sandadmin\CrudMcp\Contract\ErrorCode;

/**
 * 单文件原子替换写入器（同目录临时文件 + rename）。
 */
final readonly class AtomicWriter
{
    public function write(string $absPath, string $content): void
    {
        $dir = dirname($absPath);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new CrudMcpException(
                ErrorCode::TX_APPLY_FAILED,
                '无法创建目标文件目录',
                ['dir' => $dir],
            );
        }

        $suffix = bin2hex(random_bytes(8));
        $stagePath = $dir . '/.crud-mcp-stage-' . $suffix;

        $handle = @fopen($stagePath, 'wb');
        if ($handle === false) {
            throw new CrudMcpException(
                ErrorCode::TX_APPLY_FAILED,
                '无法创建原子写入暂存文件',
                ['stage_path' => $stagePath],
            );
        }

        $expected = strlen($content);
        $written = fwrite($handle, $content);
        $flushed = fflush($handle);
        fclose($handle);

        if ($written === false || $written !== $expected || !$flushed) {
            @unlink($stagePath);
            throw new CrudMcpException(
                ErrorCode::TX_APPLY_FAILED,
                '原子写入暂存文件字节不完整',
                ['target' => $absPath, 'expected' => $expected, 'written' => $written],
            );
        }

        if (is_file($absPath)) {
            $perms = @fileperms($absPath);
            if ($perms !== false) {
                @chmod($stagePath, $perms & 0777);
            }
        }

        if (!@rename($stagePath, $absPath)) {
            @unlink($stagePath);
            throw new CrudMcpException(
                ErrorCode::TX_APPLY_FAILED,
                '原子替换目标文件失败',
                ['target' => $absPath],
            );
        }
    }

    /**
     * 删除文件并向上清理空目录（止步于可信仓库根目录）。
     */
    public function remove(string $absPath, string $stopRoot): void
    {
        if (is_file($absPath)) {
            if (!@unlink($absPath)) {
                throw new CrudMcpException(
                    ErrorCode::TX_APPLY_FAILED,
                    '删除目标文件失败',
                    ['target' => $absPath],
                );
            }
        }

        $cleanStop = rtrim(str_replace('\\', '/', $stopRoot), '/');
        $parent = dirname($absPath);
        while ($parent !== '' && $parent !== '.' && $parent !== '/') {
            $cleanParent = rtrim(str_replace('\\', '/', $parent), '/');
            if ($cleanParent === $cleanStop || !str_starts_with($cleanParent, $cleanStop . '/')) {
                break;
            }
            $entries = @scandir($parent);
            if ($entries === false || count($entries) > 2) {
                break;
            }
            if (!@rmdir($parent)) {
                break;
            }
            $parent = dirname($parent);
        }
    }
}
