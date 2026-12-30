#!/usr/bin/env php
<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

/**
 * 串行、可恢复地提交整套发行制品与登记记录：
 *   - 归档：sandadmin-<版本>.tar.gz
 *   - 元数据：sandadmin-<版本>.sbom.json、sandadmin-<版本>.provenance.json、
 *             sandadmin-<版本>.release-manifest.json
 *   - 登记：previous（若有上一版）与 releases.txt
 *
 * 保证：
 * 1. 全程持有 <dist>/.release.lock 排他锁，同版本/跨版本并发提交严格串行，
 *    绝不出现不同构建的归档与元数据混搭。
 * 2. 提交开始前将所有旧目标文件与旧登记文件完整备份到 <dist>/.release-txn/，
 *    并持久化事务清单 state.json；直到全部制品与登记全部原子落盘后才删除备份。
 * 3. 任意步骤失败或收到终止信号时立即在锁内回滚到提交前一致状态；若被
 *    SIGKILL 强杀留下未完成事务，下一次提交或 --recover 会自动还原旧版本。
 *
 * 用法：
 *   php tools/publish-release.php --dist <制品目录> --stage <暂存目录> --version <版本号>
 *       [--built-at <UTC时间>] [--fail-after <步骤名>] [--crash-after <步骤名>]
 *       [--hold-lock-ms <毫秒>]
 *   php tools/publish-release.php --recover --dist <制品目录>
 */

final class ReleasePublisher
{
    private const LOCK_FILE = '.release.lock';
    private const TXN_DIR = '.release-txn';
    private const TXN_STATE = 'state.json';
    private const TXN_BACKUP = 'backup';

    /** @var list<string> */
    private const VALID_FAIL_POINTS = [
        'after-archive',
        'after-sbom',
        'after-provenance',
        'after-manifest',
        'after-previous',
        'after-releases',
    ];

    /**
     * @param array{
     *   dist: string,
     *   stage: ?string,
     *   version: ?string,
     *   built_at: ?string,
     *   recover: bool,
     *   fail_after: ?string,
     *   crash_after: ?string,
     *   hold_lock_ms: int
     * } $options
     */
    public function run(array $options): int
    {
        $dist = rtrim($options['dist'], '/');
        if ($dist === '') {
            throw new \InvalidArgumentException('缺少 --dist 目录');
        }
        if (!is_dir($dist) && !mkdir($dist, 0755, true) && !is_dir($dist)) {
            throw new \RuntimeException("无法创建制品目录：{$dist}");
        }

        $signalInterrupted = false;
        $installSignalHandlers = function () use (&$signalInterrupted): void {
            if (!function_exists('pcntl_signal')) {
                return;
            }
            if (function_exists('pcntl_async_signals')) {
                pcntl_async_signals(true);
            }
            $handler = static function () use (&$signalInterrupted): void {
                $signalInterrupted = true;
            };
            foreach ([SIGINT, SIGTERM, SIGHUP] as $sig) {
                // 第 3 参数 false 禁用 SA_RESTART，确保阻塞调用不会忽略取消信号
                pcntl_signal($sig, $handler, false);
            }
        };
        // 必须在获取排他锁之前安装信号处理器，避免排队等锁时丢失取消信号
        $installSignalHandlers();

        $lockPath = $dist . '/' . self::LOCK_FILE;
        $lockFp = fopen($lockPath, 'c+');
        if ($lockFp === false) {
            throw new \RuntimeException("无法打开锁文件：{$lockPath}");
        }

        // 非阻塞轮询获取排他锁，排队期间收到 SIGINT/SIGTERM/SIGHUP 立即退出；
        // wouldBlock 为假说明不是被其他进程占用，而是锁调用本身失败，必须立刻 fail-closed。
        while (true) {
            $wouldBlock = false;
            if (flock($lockFp, LOCK_EX | LOCK_NB, $wouldBlock)) {
                break;
            }
            if (!$wouldBlock) {
                fclose($lockFp);
                throw new \RuntimeException("发行目录不支持文件锁，无法安全提交：{$lockPath}");
            }
            if ($signalInterrupted) {
                fclose($lockFp);
                throw new \RuntimeException('等待发行锁期间收到终止信号，取消发行提交');
            }
            usleep(20_000);
        }

        try {
            $this->assertNotInterrupted($signalInterrupted);
            // 先处理任何强杀残留的未完成事务，确保起始状态一致
            $recovered = $this->recoverPendingTransaction($dist);
            if ($options['recover']) {
                echo $recovered
                    ? "OK 已恢复未完成的发行事务：{$dist}\n"
                    : "OK 无未完成的发行事务：{$dist}\n";

                return 0;
            }

            $stage = $options['stage'];
            $version = $options['version'];
            if (!is_string($stage) || $stage === '' || !is_dir($stage)) {
                throw new \InvalidArgumentException('缺少有效的 --stage 目录');
            }
            if (!is_string($version) || $version === '' || strpbrk($version, "/\\\r\n\t ") !== false) {
                throw new \InvalidArgumentException('缺少合法的 --version 版本号');
            }
            $stage = rtrim($stage, '/');

            if ($options['fail_after'] !== null && !in_array($options['fail_after'], self::VALID_FAIL_POINTS, true)) {
                throw new \InvalidArgumentException('未知的 --fail-after 注入点：' . $options['fail_after']);
            }
            if ($options['crash_after'] !== null && !in_array($options['crash_after'], self::VALID_FAIL_POINTS, true)) {
                throw new \InvalidArgumentException('未知的 --crash-after 注入点：' . $options['crash_after']);
            }

            $pkg = 'sandadmin-' . $version;
            $archiveName = $pkg . '.tar.gz';
            $sbomName = $pkg . '.sbom.json';
            $provenanceName = $pkg . '.provenance.json';
            $manifestName = $pkg . '.release-manifest.json';

            // 1. 预检暂存区整套制品与元数据配对（未触碰任何正式文件）
            $archiveSha256 = $this->verifyStageSet($stage, $pkg, $archiveName, $sbomName, $provenanceName, $manifestName);

            if ($options['hold_lock_ms'] > 0) {
                $remainingUs = $options['hold_lock_ms'] * 1000;
                while ($remainingUs > 0) {
                    $this->assertNotInterrupted($signalInterrupted);
                    $chunk = min(20_000, $remainingUs);
                    usleep($chunk);
                    $remainingUs -= $chunk;
                }
            }
            $this->assertNotInterrupted($signalInterrupted);

            // 2. 在锁内基于最新 releases.txt 计算 previous 与下一版 releases.txt
            $releasesPath = $dist . '/releases.txt';
            $existingReleases = is_file($releasesPath) ? (string) file_get_contents($releasesPath) : '';
            $prevVersion = $this->resolvePreviousVersion($existingReleases, $version);
            $builtAt = $options['built_at'] ?? gmdate('Y-m-d\TH:i:s\Z');

            $nextReleasesContent = $existingReleases;
            if ($nextReleasesContent !== '' && !str_ends_with($nextReleasesContent, "\n")) {
                $nextReleasesContent .= "\n";
            }
            $nextReleasesContent .= sprintf("%s\t%s\t%s\t%s\n", $version, $archiveName, $archiveSha256, $builtAt);

            $nextReleasesStage = $stage . '/.releases.txt.next';
            $this->writeFileExact($nextReleasesStage, $nextReleasesContent);

            $nextPreviousStage = null;
            if ($prevVersion !== '') {
                $nextPreviousStage = $stage . '/.previous.next';
                $this->writeFileExact($nextPreviousStage, $prevVersion . "\n");
            }

            // 3. 持久化事务备份（包含 4 个制品 + previous + releases.txt）
            $targets = [$archiveName, $sbomName, $provenanceName, $manifestName];
            if ($nextPreviousStage !== null) {
                $targets[] = 'previous';
            }
            $targets[] = 'releases.txt';

            $this->beginTransaction($dist, $version, $targets);

            // 4. 在事务保护下串行提交整套制品与登记
            try {
                $this->assertNotInterrupted($signalInterrupted);
                $this->installFile($stage . '/' . $archiveName, $dist . '/' . $archiveName);
                $this->maybeInjectFailure('after-archive', $options, $signalInterrupted);

                $this->installFile($stage . '/' . $sbomName, $dist . '/' . $sbomName);
                $this->maybeInjectFailure('after-sbom', $options, $signalInterrupted);

                $this->installFile($stage . '/' . $provenanceName, $dist . '/' . $provenanceName);
                $this->maybeInjectFailure('after-provenance', $options, $signalInterrupted);

                $this->installFile($stage . '/' . $manifestName, $dist . '/' . $manifestName);
                $this->maybeInjectFailure('after-manifest', $options, $signalInterrupted);

                if ($nextPreviousStage !== null) {
                    $this->installFile($nextPreviousStage, $dist . '/previous');
                    $this->maybeInjectFailure('after-previous', $options, $signalInterrupted);
                }

                $this->installFile($nextReleasesStage, $dist . '/releases.txt');
                $this->maybeInjectFailure('after-releases', $options, $signalInterrupted);

                // 5. 全部制品与登记均已原子落盘，此时才结束事务并清理旧备份
                $this->assertNotInterrupted($signalInterrupted);
                $this->commitTransaction($dist);
            } catch (\Throwable $e) {
                $this->recoverPendingTransaction($dist);
                throw $e;
            }

            return 0;
        } finally {
            flock($lockFp, LOCK_UN);
            fclose($lockFp);
        }
    }

    private function verifyStageSet(
        string $stage,
        string $pkg,
        string $archiveName,
        string $sbomName,
        string $provenanceName,
        string $manifestName,
    ): string {
        foreach ([$archiveName, $sbomName, $provenanceName, $manifestName] as $name) {
            $path = $stage . '/' . $name;
            if (!is_file($path) || filesize($path) === 0) {
                throw new \RuntimeException("暂存区缺少发行文件或文件为空：{$name}");
            }
        }

        $archiveSha256 = hash_file('sha256', $stage . '/' . $archiveName);
        $sbomSha256 = hash_file('sha256', $stage . '/' . $sbomName);
        $manifestSha256 = hash_file('sha256', $stage . '/' . $manifestName);
        if (!is_string($archiveSha256) || !is_string($sbomSha256) || !is_string($manifestSha256)) {
            throw new \RuntimeException('无法计算暂存区制品 sha256');
        }

        $provenanceRaw = file_get_contents($stage . '/' . $provenanceName);
        $provenance = is_string($provenanceRaw) ? json_decode($provenanceRaw, true) : null;
        if (!is_array($provenance) || !is_array($provenance['subjects'] ?? null)) {
            throw new \RuntimeException("provenance 形状非法：{$provenanceName}");
        }

        $subjects = [];
        foreach ($provenance['subjects'] as $subject) {
            if (!is_array($subject)) {
                continue;
            }
            $name = $subject['name'] ?? null;
            $digest = is_array($subject['digest'] ?? null) ? ($subject['digest']['sha256'] ?? null) : null;
            if (is_string($name) && is_string($digest)) {
                $subjects[$name] = $digest;
            }
        }

        if (($subjects[$archiveName] ?? null) !== $archiveSha256) {
            throw new \RuntimeException("暂存区 provenance 与归档 sha256 不一致：{$archiveName}");
        }
        if (($subjects[$sbomName] ?? null) !== $sbomSha256) {
            throw new \RuntimeException("暂存区 provenance 与 SBOM sha256 不一致：{$sbomName}");
        }
        if (($subjects[$manifestName] ?? null) !== $manifestSha256) {
            throw new \RuntimeException("暂存区 provenance 与权威发行清单 sha256 不一致：{$manifestName}");
        }

        $manifestRaw = file_get_contents($stage . '/' . $manifestName);
        $manifest = is_string($manifestRaw) ? json_decode($manifestRaw, true) : null;
        if (!is_array($manifest) || ($manifest['package'] ?? null) !== $pkg || !is_array($manifest['files'] ?? null)) {
            throw new \RuntimeException("暂存区权威发行清单 package 或结构非法：{$manifestName}");
        }

        return $archiveSha256;
    }

    private function resolvePreviousVersion(string $releasesContent, string $currentVersion): string
    {
        $last = '';
        foreach (preg_split('/\r?\n/', $releasesContent) ?: [] as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }
            $parts = preg_split('/\s+/', $trimmed);
            $ver = is_array($parts) && isset($parts[0]) ? $parts[0] : '';
            if ($ver !== '' && $ver !== $currentVersion) {
                $last = $ver;
            }
        }

        return $last;
    }

    /** @param list<string> $targets */
    private function beginTransaction(string $dist, string $version, array $targets): void
    {
        $txnDir = $dist . '/' . self::TXN_DIR;
        $backupDir = $txnDir . '/' . self::TXN_BACKUP;
        if (is_dir($txnDir)) {
            $this->removeTree($txnDir);
        }
        if (!mkdir($backupDir, 0755, true) && !is_dir($backupDir)) {
            throw new \RuntimeException("无法创建发行事务备份目录：{$backupDir}");
        }

        $entries = [];
        foreach ($targets as $name) {
            $livePath = $dist . '/' . $name;
            $existed = is_file($livePath);
            if ($existed) {
                // 使用完整副本而非硬链接，防止任何原地写入污染旧备份
                if (!copy($livePath, $backupDir . '/' . $name)) {
                    throw new \RuntimeException("无法备份旧发行文件：{$name}");
                }
            }
            $entries[] = [
                'name' => $name,
                'existed' => $existed,
            ];
        }

        $state = [
            'version' => $version,
            'startedAt' => gmdate('Y-m-d\TH:i:s\Z'),
            'files' => $entries,
        ];
        $encoded = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($encoded)) {
            throw new \RuntimeException('无法编码发行事务状态');
        }

        $stateStaging = $txnDir . '/' . self::TXN_STATE . '.staging';
        $statePath = $txnDir . '/' . self::TXN_STATE;
        $this->writeFileExact($stateStaging, $encoded . "\n");
        if (!rename($stateStaging, $statePath)) {
            throw new \RuntimeException("无法落盘发行事务状态：{$statePath}");
        }
    }

    private function commitTransaction(string $dist): void
    {
        $txnDir = $dist . '/' . self::TXN_DIR;
        $statePath = $txnDir . '/' . self::TXN_STATE;
        if (is_file($statePath)) {
            unlink($statePath);
        }
        if (is_dir($txnDir)) {
            $this->removeTree($txnDir);
        }
    }

    private function recoverPendingTransaction(string $dist): bool
    {
        $txnDir = $dist . '/' . self::TXN_DIR;
        $statePath = $txnDir . '/' . self::TXN_STATE;
        if (!is_file($statePath)) {
            if (is_dir($txnDir)) {
                $this->removeTree($txnDir);
            }

            return false;
        }

        $raw = file_get_contents($statePath);
        $state = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($state) || !is_array($state['files'] ?? null)) {
            throw new \RuntimeException("发行事务状态文件损坏，无法自动恢复：{$statePath}");
        }

        $backupDir = $txnDir . '/' . self::TXN_BACKUP;
        // 逆序恢复，先回滚登记再回滚归档/元数据
        $files = array_reverse($state['files']);
        foreach ($files as $entry) {
            if (!is_array($entry) || !is_string($entry['name'] ?? null)) {
                continue;
            }
            $name = $entry['name'];
            $existed = (bool) ($entry['existed'] ?? false);
            $livePath = $dist . '/' . $name;
            $backupPath = $backupDir . '/' . $name;

            if ($existed) {
                if (!is_file($backupPath)) {
                    throw new \RuntimeException("发行事务备份缺失，无法恢复：{$name}");
                }
                // 恢复过程也必须可重入：备份只复制不搬走，任何一步中断后都能原样重试。
                $this->installFile($backupPath, $livePath, true);
            } elseif (is_file($livePath)) {
                unlink($livePath);
            }
        }

        $this->commitTransaction($dist);

        return true;
    }

    private function installFile(string $src, string $dest, bool $keepSource = false): void
    {
        if (!$keepSource && @rename($src, $dest)) {
            return;
        }

        // 跨文件系统时先复制到目标同目录暂存文件，再原子 rename 覆盖
        $stagedDest = $dest . '.staging.' . getmypid() . '.' . bin2hex(random_bytes(4));
        if (!copy($src, $stagedDest)) {
            @unlink($stagedDest);
            throw new \RuntimeException("无法复制发行文件到目标目录：{$dest}");
        }
        if (!rename($stagedDest, $dest)) {
            @unlink($stagedDest);
            throw new \RuntimeException("无法原子替换发行文件：{$dest}");
        }
        if (!$keepSource) {
            @unlink($src);
        }
    }

    private function writeFileExact(string $path, string $content): void
    {
        $fp = fopen($path, 'wb');
        if ($fp === false) {
            throw new \RuntimeException("无法写入文件：{$path}");
        }
        $written = fwrite($fp, $content);
        fflush($fp);
        fclose($fp);
        if ($written !== strlen($content)) {
            @unlink($path);
            throw new \RuntimeException("写入文件不完整：{$path}");
        }
    }

    /**
     * @param array{
     *   fail_after: ?string,
     *   crash_after: ?string
     * } $options
     */
    private function maybeInjectFailure(string $step, array $options, bool $signalInterrupted): void
    {
        $this->assertNotInterrupted($signalInterrupted);
        if ($options['crash_after'] === $step) {
            // 模拟 SIGKILL 强杀：跳过 PHP catch/finally，留下未完成事务目录供恢复测试
            fwrite(STDERR, "FAIL 模拟发行强杀中断：{$step}\n");
            exit(137);
        }
        if ($options['fail_after'] === $step) {
            throw new \RuntimeException("模拟发行中断：{$step}");
        }
    }

    private function assertNotInterrupted(bool $signalInterrupted): void
    {
        if ($signalInterrupted) {
            throw new \RuntimeException('收到终止信号，回滚未完成的发行提交');
        }
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $item) {
            if ($item instanceof \SplFileInfo) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
        }
        rmdir($dir);
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $options = [
        'dist' => '',
        'stage' => null,
        'version' => null,
        'built_at' => null,
        'recover' => false,
        'fail_after' => null,
        'crash_after' => null,
        'hold_lock_ms' => 0,
    ];

    $argCount = count($argv);
    for ($i = 1; $i < $argCount; $i++) {
        switch ($argv[$i]) {
            case '--dist':
                $options['dist'] = (string) ($argv[++$i] ?? '');
                break;
            case '--stage':
                $options['stage'] = (string) ($argv[++$i] ?? '');
                break;
            case '--version':
                $options['version'] = (string) ($argv[++$i] ?? '');
                break;
            case '--built-at':
                $options['built_at'] = (string) ($argv[++$i] ?? '');
                break;
            case '--recover':
                $options['recover'] = true;
                break;
            case '--fail-after':
                $options['fail_after'] = (string) ($argv[++$i] ?? '');
                break;
            case '--crash-after':
                $options['crash_after'] = (string) ($argv[++$i] ?? '');
                break;
            case '--hold-lock-ms':
                $options['hold_lock_ms'] = max(0, (int) ($argv[++$i] ?? 0));
                break;
            default:
                fwrite(STDERR, "未知参数：{$argv[$i]}\n");
                exit(2);
        }
    }

    try {
        exit((new ReleasePublisher())->run($options));
    } catch (\InvalidArgumentException $e) {
        fwrite(STDERR, 'FAIL ' . $e->getMessage() . "\n");
        exit(2);
    } catch (\Throwable $e) {
        fwrite(STDERR, 'FAIL ' . $e->getMessage() . "\n");
        exit(1);
    }
}
