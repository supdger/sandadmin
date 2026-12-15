<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\File;

/**
 * 公共安全文件操作层（M-03）：受管根内一切写/删/移的收口，口径见
 * server/docs/security/threat-models/file-upload.md 第八节——根内限定
 * （大小写归一）、lstat 逐级拒软链、原子写、显式权限位、失败回收上报。
 * TOCTOU 窗口由调用方独占随机名隔离目录消解；根本身在 open 时 realpath 定型。
 */
final class SafeFs
{
    private const CHUNK_BYTES = 8192;

    /** 编码绕过判定时的最大解码轮次：双重编码之外的层数按可疑对待。 */
    private const MAX_DECODE_PASSES = 4;

    private function __construct(
        private readonly string $root,
    ) {
    }

    /**
     * 登记根：不存在则按显式权限位创建；realpath 定型后沿用，
     * 解析失败一律拒绝。根的创建/打开失败抛 ROOT_INVALID。
     */
    public static function open(string $root, int $perm = 0700): self
    {
        if ($root === '' || str_contains($root, "\0")) {
            throw SafeFsException::of(SafeFsException::ROOT_INVALID, '登记根路径无效');
        }
        if (!is_dir($root)) {
            if (file_exists($root) || is_link($root)) {
                throw SafeFsException::of(SafeFsException::ROOT_INVALID, '登记根路径被非目录占用：' . $root);
            }
            if (!mkdir($root, $perm, true) && !is_dir($root)) {
                throw SafeFsException::of(SafeFsException::ROOT_INVALID, '无法创建登记根：' . $root);
            }
            chmod($root, $perm);
        }
        $resolved = realpath($root);
        if ($resolved === false || !is_dir($resolved)) {
            throw SafeFsException::of(SafeFsException::ROOT_INVALID, '登记根 realpath 解析失败：' . $root);
        }

        return new self($resolved);
    }

    /** 已 realpath 定型的登记根绝对路径。 */
    public function root(): string
    {
        return $this->root;
    }

    /**
     * 规范化相对路径并校验落在根内，返回根内绝对路径。
     * 拒绝：NUL 字节、.. 段、绝对路径、驱动器盘符、反斜杠、
     * 百分号/双重编码绕过，以及任一级（含中间级）已存在组件是符号链接。
     * 允许末尾若干段尚不存在（写入目标），但存在级一律过 lstat 检查。
     */
    public function resolve(string $relative): string
    {
        $segments = self::normalizeSegments($relative);
        $path = $this->root;
        foreach ($segments as $segment) {
            $path .= '/' . $segment;
            // is_link 走 lstat 不跟随链接；不存在的段跳过，存在的任一级是链接即拒
            if (is_link($path)) {
                throw SafeFsException::of(SafeFsException::SYMLINK, '路径组件是符号链接：' . $path);
            }
        }

        return $path;
    }

    /**
     * 安全打开根内普通文件。先打开取得固定句柄，再用句柄 fstat 与路径 lstat
     * 核对同一 dev+ino，并复核逐级链接；路径在打开后被替换也不会影响返回句柄。
     *
     * @return resource
     */
    public function openRead(string $relative): mixed
    {
        $path = $this->resolve($relative);
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw SafeFsException::of(SafeFsException::READ_FAILED, '文件不存在或不可读：' . $path);
        }
        try {
            $opened = fstat($stream);
            $onDisk = lstat($path);
            $this->resolve($relative);
            if ($opened === false || $onDisk === false
                || ($opened['mode'] & 0170000) !== 0100000
                || $opened['dev'] !== $onDisk['dev']
                || $opened['ino'] !== $onDisk['ino']
            ) {
                throw SafeFsException::of(SafeFsException::SYMLINK, '读取目标在打开后未通过同一文件核验：' . $path);
            }
        } catch (\Throwable $error) {
            fclose($stream);
            if ($error instanceof SafeFsException) {
                throw $error;
            }

            throw SafeFsException::of(SafeFsException::READ_FAILED, '文件安全核验失败：' . $path, $error);
        }

        return $stream;
    }

    /** 存在性/类型判断：file|dir，不存在为 null；路径任一级是链接时 resolve 已先拒。 */
    public function kind(string $relative): ?string
    {
        $path = $this->resolve($relative);
        if (!file_exists($path)) {
            return null;
        }

        return is_dir($path) ? 'dir' : 'file';
    }

    /** 显式权限位建目录（含中间级），已存在不报错。 */
    public function makeDir(string $relative, int $perm = 0755): void
    {
        $segments = self::normalizeSegments($relative);
        $path = $this->root;
        foreach ($segments as $segment) {
            $path .= '/' . $segment;
            if (is_dir($path) && !is_link($path)) {
                continue;
            }
            if (file_exists($path) || is_link($path)) {
                throw SafeFsException::of(SafeFsException::MKDIR_FAILED, '目录路径被非目录占用：' . $path);
            }
            if (!mkdir($path, $perm)) {
                throw SafeFsException::of(SafeFsException::MKDIR_FAILED, '无法创建目录：' . $path);
            }
            chmod($path, $perm);
        }
    }

    /**
     * 流式原子写：先写同目录随机唯一名临时文件，chmod 后 rename 落位。
     * 分块复制不整读入内存；任何一步失败回收临时文件，回收失败随异常上报。
     * maxBytes 非空时是实际写出字节的硬切断：再写一块就越限即中止，
     * 不越过上限、不落位，按 SIZE_EXCEEDED 拒绝——调用方不能靠
     * 「源自称的尺寸」预估，只信逐块累计的真实字节。
     *
     * @param resource $stream
     */
    public function writeStream(string $relative, mixed $stream, int $perm = 0644, ?int $maxBytes = null): int
    {
        if (!is_resource($stream)) {
            throw SafeFsException::of(SafeFsException::WRITE_FAILED, '写入源不是可读流');
        }
        $target = $this->resolve($relative);
        $parent = dirname($target);
        if ($parent !== $this->root) {
            $this->makeDir(self::relativeTo($this->root, $parent));
        }
        $staging = tempnam($parent, '.tmp-');
        if ($staging === false) {
            throw SafeFsException::of(SafeFsException::WRITE_FAILED, '无法分配临时文件：' . $parent);
        }
        chmod($staging, $perm);
        $out = fopen($staging, 'wb');
        if ($out === false) {
            $note = $this->discardStaging($staging);
            throw SafeFsException::of(SafeFsException::WRITE_FAILED, '无法写入临时文件：' . $staging . $note);
        }
        $bytes = 0;
        try {
            while (!feof($stream)) {
                $chunk = fread($stream, self::CHUNK_BYTES);
                if ($chunk === false) {
                    throw SafeFsException::of(SafeFsException::WRITE_FAILED, '读取写入源失败');
                }
                if ($chunk === '') {
                    break;
                }
                if ($maxBytes !== null && $bytes + strlen($chunk) > $maxBytes) {
                    throw SafeFsException::of(
                        SafeFsException::SIZE_EXCEEDED,
                        '实际写出字节将超过上限 ' . $maxBytes . '，流式硬切断中止',
                    );
                }
                $this->writeAll($out, $chunk, $staging);
                $bytes += strlen($chunk);
            }
        } catch (\Throwable $error) {
            fclose($out);
            $note = $this->discardStaging($staging);
            if ($error instanceof SafeFsException) {
                throw SafeFsException::of($error->reason, $error->getMessage() . $note, $error);
            }

            throw SafeFsException::of(SafeFsException::WRITE_FAILED, '写入临时文件失败' . $note, $error);
        }
        fclose($out);
        clearstatcache(true, $staging);
        $diskBytes = filesize($staging);
        if ($diskBytes !== $bytes) {
            $note = $this->discardStaging($staging);
            throw SafeFsException::of(
                SafeFsException::WRITE_FAILED,
                '临时文件实际落盘长度不符（预期 ' . $bytes . '，实际 ' . var_export($diskBytes, true) . '）：' . $staging . $note,
            );
        }
        // temp 与目标同目录即同设备，rename 不会跨设备；仍显式报错不降级复制
        if (!rename($staging, $target)) {
            $note = $this->discardStaging($staging);

            throw SafeFsException::of(SafeFsException::MOVE_FAILED, '临时文件落位失败：' . $target . $note);
        }

        return $bytes;
    }

    /**
     * 小字节串原子写；大内容一律走 writeStream。
     * maxBytes 语义同 writeStream 的实际字节硬切断，返回写入字节数。
     */
    public function writeBytes(string $relative, string $bytes, int $perm = 0644, ?int $maxBytes = null): int
    {
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw SafeFsException::of(SafeFsException::WRITE_FAILED, '无法准备写入缓冲');
        }
        fwrite($stream, $bytes);
        rewind($stream);
        try {
            return $this->writeStream($relative, $stream, $perm, $maxBytes);
        } finally {
            fclose($stream);
        }
    }

    /**
     * 根内改名：源与目标都过 resolve 检查，源必须存在且任一级不是链接。
     * rename 失败显式报错，不降级为复制+删除（跨设备语义不同会留半成品）。
     */
    public function moveWithin(string $fromRelative, string $toRelative): void
    {
        $from = $this->resolve($fromRelative);
        $to = $this->resolve($toRelative);
        $this->assertMovable($from);
        $parent = dirname($to);
        if (!is_dir($parent)) {
            throw SafeFsException::of(SafeFsException::MOVE_FAILED, '目标父目录不存在：' . $parent);
        }
        if (!rename($from, $to)) {
            throw SafeFsException::of(SafeFsException::MOVE_FAILED, '改名失败：' . $from . ' → ' . $to);
        }
    }

    /**
     * 跨登记根改名（如暂存根 → 插件根）：两侧各自过根内与链接检查再 rename。
     * 跨设备 rename 失败显式报错，不静默降级复制。
     */
    public function moveTo(SafeFs $target, string $fromRelative, string $toRelative): void
    {
        $from = $this->resolve($fromRelative);
        $to = $target->resolve($toRelative);
        $this->assertMovable($from);
        $parent = dirname($to);
        if (!is_dir($parent)) {
            throw SafeFsException::of(SafeFsException::MOVE_FAILED, '目标父目录不存在：' . $parent);
        }
        if (!rename($from, $to)) {
            throw SafeFsException::of(
                SafeFsException::MOVE_FAILED,
                '跨根改名失败（含跨设备拒绝降级复制）：' . $from . ' → ' . $to,
            );
        }
    }

    /**
     * 递归删除根内目录树：lstat 判定，符号链接只解链本身绝不跟随，
     * 拒绝删除登记根本身。任何一项删除失败汇总抛出，不吞掉。
     */
    public function removeTree(string $relative): void
    {
        $segments = self::normalizeSegments($relative);
        if ($segments === []) {
            throw SafeFsException::of(SafeFsException::REMOVE_FAILED, '拒绝删除登记根本身');
        }
        $path = $this->root;
        foreach ($segments as $index => $segment) {
            $isLastSegment = $index === count($segments) - 1;
            $path .= '/' . $segment;
            if (!$isLastSegment && is_link($path)) {
                throw SafeFsException::of(SafeFsException::SYMLINK, '路径中间级是符号链接：' . $path);
            }
        }
        if (!file_exists($path) && !is_link($path)) {
            return;
        }
        $failures = [];
        $this->removeNode($path, $failures);
        if ($failures !== []) {
            throw SafeFsException::of(
                SafeFsException::REMOVE_FAILED,
                '删除未全部完成：' . implode('；', $failures),
            );
        }
    }

    /** 删除根内单个文件或空链接；目标是目录时拒绝（防误用，目录走 removeTree）。 */
    public function removeFile(string $relative): void
    {
        $path = $this->resolve($relative);
        if (!file_exists($path) && !is_link($path)) {
            return;
        }
        if (!is_link($path) && is_dir($path)) {
            throw SafeFsException::of(SafeFsException::REMOVE_FAILED, '目标是目录，应走 removeTree：' . $path);
        }
        if (!unlink($path)) {
            throw SafeFsException::of(SafeFsException::REMOVE_FAILED, '无法删除文件：' . $path);
        }
    }

    /**
     * 静态守卫入口：按绝对路径删树，路径必须落在某个登记根内。
     * 供 journal/恢复流程等只持绝对路径的调用点使用；根不存在时该根跳过。
     *
     * @param list<string> $roots
     */
    public static function removeTreeGuarded(string $absolute, array $roots): void
    {
        [$safe, $relative] = self::bind($absolute, $roots);
        $safe->removeTree($relative);
    }

    /**
     * 静态守卫入口：跨根改名，两端都必须落在各自登记根内。
     *
     * @param list<string> $fromRoots
     * @param list<string> $toRoots
     */
    public static function moveGuarded(string $from, string $to, array $fromRoots, array $toRoots): void
    {
        [$safeFrom, $fromRelative] = self::bind($from, $fromRoots);
        [$safeTo, $toRelative] = self::bind($to, $toRoots);
        $safeFrom->moveTo($safeTo, $fromRelative, $toRelative);
    }

    /**
     * 规范化入口：zip 条目等不可信相对路径的段级校验，大小写归一在
     * 调用方做名单比较时另行 strtolower——本函数只做结构与编码判定。
     *
     * @return list<string>
     */
    public static function normalizeSegments(string $relative): array
    {
        self::assertCleanName($relative);
        $segments = [];
        foreach (explode('/', $relative) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                throw SafeFsException::of(SafeFsException::TRAVERSAL, '路径含 .. 段：' . $relative);
            }
            $segments[] = $segment;
        }
        if ($segments === []) {
            throw SafeFsException::of(SafeFsException::TRAVERSAL, '路径为空或只有分隔符：' . $relative);
        }

        return $segments;
    }

    /**
     * 结构与编码校验：NUL、反斜杠变体、绝对路径、驱动器盘符、
     * 百分号编码与双重编码绕过。解码后形态与原形态都要过同一套判定。
     */
    public static function assertCleanName(string $name): void
    {
        if ($name === '') {
            throw SafeFsException::of(SafeFsException::TRAVERSAL, '路径为空');
        }
        if (str_contains($name, "\0")) {
            throw SafeFsException::of(SafeFsException::ENCODING_BYPASS, '路径含 NUL 字节');
        }
        if (str_contains($name, '\\')) {
            throw SafeFsException::of(SafeFsException::TRAVERSAL, '路径含反斜杠变体：' . $name);
        }
        if (str_starts_with($name, '/') || preg_match('/^[A-Za-z]:\//', $name) === 1 || preg_match('/^[A-Za-z]:\z/', $name) === 1) {
            throw SafeFsException::of(SafeFsException::TRAVERSAL, '路径是绝对路径或带盘符：' . $name);
        }
        // 编码绕过：原样不含 .. 但解码后含（含双重编码），与正写同罪
        $decoded = $name;
        for ($pass = 0; $pass < self::MAX_DECODE_PASSES; $pass++) {
            $next = rawurldecode($decoded);
            if ($next === $decoded) {
                break;
            }
            $decoded = $next;
        }
        if ($decoded !== $name) {
            if (str_contains($decoded, "\0")) {
                throw SafeFsException::of(SafeFsException::ENCODING_BYPASS, '路径解码后含 NUL 字节：' . $name);
            }
            $decodedSegments = explode('/', str_replace('\\', '/', $decoded));
            foreach ($decodedSegments as $segment) {
                if ($segment === '..' || preg_match('/^[A-Za-z]:\z/', $segment) === 1) {
                    throw SafeFsException::of(
                        SafeFsException::ENCODING_BYPASS,
                        '路径解码后出现穿越段或盘符：' . $name,
                    );
                }
            }
        }
    }

    /**
     * 把绝对路径绑到包含它的登记根上，返回实例与根内相对路径。
     * 根内判定按大小写归一（macOS 开发机与 Linux 生产语义对齐）。
     *
     * @param list<string> $roots
     * @return array{SafeFs, string}
     */
    private static function bind(string $absolute, array $roots): array
    {
        foreach ($roots as $root) {
            if (!is_dir($root)) {
                continue;
            }
            $resolved = realpath($root);
            if ($resolved === false) {
                continue;
            }
            // 根是调用方登记的服务端路径：realpath 定型拼写与传入的原始拼写
            // 指向同一目录（/tmp 与 /private/tmp 这类别名），两种拼写都接受；
            // 根以下的相对部分仍由 resolve 逐级 lstat 拒软链，别名放松到不了根内组件
            $candidate = mb_strtolower($absolute);
            foreach ([$resolved, rtrim($root, '/')] as $spelling) {
                $prefix = mb_strtolower(rtrim($spelling, '/')) . '/';
                if (str_starts_with($candidate, $prefix)) {
                    $safe = new self($resolved);
                    $relative = substr($absolute, strlen(rtrim($spelling, '/')) + 1);

                    return [$safe, $relative];
                }
            }
        }

        throw SafeFsException::of(SafeFsException::OUTSIDE_ROOT, '路径不在任何登记根内：' . $absolute);
    }

    /** 根内绝对路径转相对路径；调用方须保证确在根内。 */
    private static function relativeTo(string $root, string $absolute): string
    {
        $prefix = rtrim($root, '/') . '/';
        if (str_starts_with($absolute, $prefix)) {
            return substr($absolute, strlen($prefix));
        }

        return $absolute;
    }

    private function assertMovable(string $from): void
    {
        if (!file_exists($from) && !is_link($from)) {
            throw SafeFsException::of(SafeFsException::MOVE_FAILED, '源路径不存在：' . $from);
        }
        if (is_link($from)) {
            throw SafeFsException::of(SafeFsException::SYMLINK, '拒绝移动符号链接：' . $from);
        }
    }

    /**
     * lstat 逐级删除：链接只解链不进树；失败记入 failures 不中断，
     * 由调用方汇总抛出——清理失败要上报不吞掉。
     *
     * @param list<string> $failures
     */
    private function removeNode(string $path, array &$failures): void
    {
        if (is_link($path)) {
            if (!unlink($path)) {
                $failures[] = '无法删除符号链接：' . $path;
            }

            return;
        }
        if (!is_dir($path)) {
            if (!unlink($path)) {
                $failures[] = '无法删除文件：' . $path;
            }

            return;
        }
        $items = scandir($path);
        if ($items === false) {
            $failures[] = '无法读取目录：' . $path;

            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $this->removeNode($path . '/' . $item, $failures);
        }
        if (!rmdir($path)) {
            $failures[] = '无法删除目录：' . $path;
        }
    }

    /**
     * fwrite 允许短写；循环写完整块，再按累计长度与磁盘 filesize 双重复核。
     *
     * @param resource $target
     */
    private function writeAll(mixed $target, string $bytes, string $staging): void
    {
        $offset = 0;
        $length = strlen($bytes);
        while ($offset < $length) {
            $written = fwrite($target, substr($bytes, $offset));
            if ($written === false || $written === 0) {
                throw SafeFsException::of(SafeFsException::WRITE_FAILED, '写入临时文件失败：' . $staging);
            }
            $offset += $written;
        }
    }

    /** 回收临时文件；返回空串或「回收失败」说明，由调用方并进异常消息上报。 */
    private function discardStaging(string $staging): string
    {
        if ((file_exists($staging) || is_link($staging)) && !unlink($staging)) {
            return '；临时文件回收失败需人工清理：' . $staging;
        }

        return '';
    }
}
