<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Contract\Build;

use Composer\Autoload\ClassLoader;
use Sandadmin\Contract\SourceHash;
use Sandadmin\Infra\BuildKind;
use Sandadmin\Module\Package\PluginPackageManifest;

/**
 * 不可变 assembly 候选目录构建器。
 *
 * @phpstan-import-type ParsedDoc from ContractDoc
 * @phpstan-import-type Operation from ContractDoc
 * @phpstan-import-type McpSpec from ContractDoc
 * @phpstan-import-type TreeNode from ContractDoc
 * @phpstan-import-type SidebarMenu from ContractDoc
 * @phpstan-import-type ErrorEntry from ContractDoc
 */
final class AssemblyBuilder
{
    private const HOST_PER_PROCESS = 4;

    /**
     * 构建不可变候选目录（失败自动清理暂存目录，绝不污染现役版本）。
     * @return array{
     *   result: string,
     *   release_id: string,
     *   candidate_dir: string,
     *   source_hash: string,
     *   manifest_sha256: string,
     *   problems: list<string>,
     *   conflicts: list<string>,
     *   artifacts: list<string>,
     * }
     */
    public static function buildCandidate(
        string $repoRoot,
        string $assemblyRoot,
        AssemblyConfig $config,
        ?AssemblyStageObserver $observer = null,
    ): array {
        $releaseId = $config->resolveReleaseId();
        $report = [
            'result' => 'ok',
            'release_id' => $releaseId,
            'candidate_dir' => '',
            'source_hash' => '',
            'manifest_sha256' => '',
            'problems' => [],
            'conflicts' => [],
            'artifacts' => [],
        ];

        $releasesDir = rtrim($assemblyRoot, '/') . '/releases';
        if (is_dir($releasesDir . '/' . $releaseId)) {
            $report['result'] = 'failed';
            $report['problems'][] = "ASSEMBLY_MISMATCH: 代次 {$releaseId} 已存在，不可重复覆盖";
            return $report;
        }

        $serverRoot = rtrim($repoRoot, '/') . '/server';
        $collection = ContractBuild::collectManaged($repoRoot, $serverRoot, $config->managedPlugins);
        $report['problems'] = $collection['problems'];
        if ($collection['problems'] !== []) {
            $report['result'] = 'failed';
            return $report;
        }

        $docs = $collection['docs'];
        $pluginStems = $collection['plugin_stems'];
        $conflicts = ConflictCheck::check($docs, $pluginStems);

        $connectionRows = [];
        $pluginConnSum = 0;
        foreach ($docs as $source => $doc) {
            foreach ($doc['connections'] as $conn) {
                $connectionRows[] = [
                    'plugin' => $source,
                    'name' => $conn['name'],
                    'connections_per_process' => $conn['connections_per_process'],
                ];
                $pluginConnSum += $conn['connections_per_process'];
            }
        }
        $totalPerProcess = self::HOST_PER_PROCESS + $pluginConnSum;
        if ($config->maxConnections !== null) {
            $processes = $config->workerProcesses ?? 1;
            if ($processes < 1) {
                $conflicts[] = 'CONNECTION_BUDGET_EXCEEDED: Worker 进程数必须大于零';
            } else {
                $totalCapacity = $totalPerProcess * $processes;
                if ($totalCapacity > $config->maxConnections) {
                    $conflicts[] = "CONNECTION_BUDGET_EXCEEDED: {$processes} 个进程共需 {$totalCapacity} 个数据库连接，超出容量 {$config->maxConnections}";
                }
            }
        }

        $report['conflicts'] = $conflicts;
        if ($conflicts !== []) {
            $report['result'] = 'failed';
            return $report;
        }

        $sourceHash = SourceHash::compute($collection['sources']);
        $report['source_hash'] = $sourceHash;
        $sourceLabels = array_keys($collection['sources']);
        $hostContractHash = SourceHash::hashFile(rtrim($repoRoot, '/') . '/contract/openapi.yaml');

        $pluginMeta = self::collectPluginMeta($serverRoot, $pluginStems, $config->pluginVersions, $config->hostFileOverrides);
        if ($pluginMeta['problems'] !== []) {
            $report['result'] = 'failed';
            $report['problems'] = $pluginMeta['problems'];
            return $report;
        }

        $hostOps = [];
        $pluginOps = [];
        $routeBindings = [];
        foreach ($docs as $source => $doc) {
            foreach ($doc['operations'] as $op) {
                if ($source === 'host') {
                    $hostOps[] = $op;
                } else {
                    $pluginOps[$source][] = $op;
                    $routeBindings[] = [
                        'plugin' => $source,
                        'method' => strtoupper($op['method']),
                        'path' => $op['path'],
                        'handler' => $op['handler'],
                        'permission_kind' => $op['permission_kind'],
                        'permission_codes' => $op['permission_codes'],
                    ];
                }
            }
        }

        $permissions = ConflictCheck::collectPermissions($docs);
        $catalog = ConflictCheck::collectErrors($docs);
        $tools = ConflictCheck::collectTools($docs);
        $tree = [];
        foreach ($docs as $doc) {
            foreach ($doc['tree'] as $node) {
                $tree[] = $node;
            }
        }
        $sidebar = $docs['host']['sidebar'] ?? [];
        $adminCodes = $docs['host']['admin'] ?? [];

        $members = self::renderMembers(
            $hostOps,
            $pluginOps,
            $collection['route_entries'],
            $routeBindings,
            $permissions,
            $tree,
            $adminCodes,
            $sidebar,
            $catalog,
            $tools,
            $connectionRows,
            $pluginMeta['frontend'],
            $sourceLabels,
            $sourceHash,
        );

        if ($config->runtimeBackup !== null) {
            $runtimeBackup = RuntimeArtifactBackup::fromDocument($repoRoot, $config->runtimeBackup);
            $runtimeBackup->assertComplete();
            $expectedBackupPaths = ContractBuild::runtimeArtifactPaths($config->managedPlugins);
            $actualBackupPaths = $runtimeBackup->paths();
            sort($expectedBackupPaths);
            sort($actualBackupPaths);
            if ($actualBackupPaths !== $expectedBackupPaths) {
                throw new \RuntimeException('运行期契约产物快照路径集合与本次受管插件不一致');
            }
            $members['runtime-backup.json'] = AssemblyManifest::encodeJson($config->runtimeBackup);
        }

        $errorDetail = $serverRoot . '/plugin/sandadmin/resource/translations/zh_CN/error_detail.php';
        if (is_file($errorDetail) && !is_link($errorDetail)) {
            $detailBytes = file_get_contents($errorDetail);
            if (!is_string($detailBytes)) {
                throw new \RuntimeException('错误详情翻译包不可读：' . $errorDetail);
            }
            $members['translations/zh_CN/error_detail.php'] = $detailBytes;
        }

        $candidatesDir = rtrim($assemblyRoot, '/') . '/candidates';
        if (!is_dir($candidatesDir) && !mkdir($candidatesDir, 0o755, true) && !is_dir($candidatesDir)) {
            throw new \RuntimeException('无法创建候选目录根：' . $candidatesDir);
        }

        $candidateDir = $candidatesDir . '/' . $releaseId;
        if (!@mkdir($candidateDir, 0o755)) {
            $report['result'] = 'failed';
            $report['problems'][] = "ASSEMBLY_CANDIDATE_EXISTS: 候选代次 {$releaseId} 已存在，禁止删除或覆盖";
            return $report;
        }
        $stageDir = $candidateDir;

        try {
            $artifactHashes = [];
            ksort($members);
            foreach ($members as $relative => $bytes) {
                $targetPath = $stageDir . '/' . $relative;
                $parentDir = dirname($targetPath);
                if (!is_dir($parentDir) && !mkdir($parentDir, 0o755, true) && !is_dir($parentDir)) {
                    throw new \RuntimeException('无法创建成员目录：' . $parentDir);
                }
                if (file_put_contents($targetPath, $bytes) === false) {
                    throw new \RuntimeException('无法写入装配成员：' . $relative);
                }
                $artifactHashes[$relative] = hash('sha256', $bytes);
                $observer?->onMemberWritten($relative);
            }

            $pluginVersions = $pluginMeta['versions'];
            $manifestHashes = $pluginMeta['manifest_hashes'];
            ksort($pluginVersions);
            ksort($manifestHashes);
            $artifactPaths = array_keys($artifactHashes);
            sort($artifactPaths);
            $hostFileHashes = self::collectHostFileHashes(
                $serverRoot,
                array_keys($pluginStems),
                $assemblyRoot,
                $config->hostFileOverrides,
            );

            $manifestPayload = [
                'contract_version' => AssemblyManifest::CONTRACT_VERSION,
                'release_id' => $releaseId,
                'kernel_version' => $config->kernelVersion,
                'kernel_api_version' => $config->kernelApiVersion,
                'generator_version' => AssemblyManifest::GENERATOR_VERSION,
                'host_contract_sha256' => $hostContractHash,
                'plugin_set_sha256' => SourceHash::hashPluginSet($pluginVersions, $manifestHashes),
                'plugin_set_mode' => $config->pluginSetMode,
                'plugin_versions' => $pluginVersions,
                'plugin_manifest_sha256' => $manifestHashes,
                'source_hash' => $sourceHash,
                'artifact_paths' => $artifactPaths,
                'artifact_sha256' => $artifactHashes,
                'host_file_sha256' => $hostFileHashes,
                'build_kind' => $config->buildKind,
            ];
            if ($config->maxConnections !== null) {
                $manifestPayload['max_connections'] = $config->maxConnections;
            }
            if ($config->signingKey !== null && $config->signingKeyId !== null) {
                $manifestPayload['signature'] = AssemblySignature::signPayload(
                    $manifestPayload,
                    $config->signingKey,
                    $config->signingKeyId,
                );
            } elseif ($config->signingCommand !== null && $config->signingKeyId !== null) {
                $manifestPayload['signature'] = AssemblyExternalSigner::signPayload(
                    $manifestPayload,
                    $config->signingCommand,
                    $config->signingKeyId,
                );
            } elseif ($config->buildKind === 'compiled') {
                throw new \RuntimeException('生产装配必须提供 Ed25519 外部签名接口');
            }

            $manifestJson = AssemblyManifest::encodeJson($manifestPayload);
            $manifestPath = $stageDir . '/' . AssemblyManifest::MANIFEST_FILE;
            if (file_put_contents($manifestPath, $manifestJson) === false) {
                throw new \RuntimeException('无法写入装配清单：' . $manifestPath);
            }

            $observer?->onMemberWritten(AssemblyManifest::MANIFEST_FILE);

            AssemblyManifest::verifyDirectory($stageDir, $config->verification($serverRoot));

            $report['candidate_dir'] = $candidateDir;
            $report['manifest_sha256'] = hash('sha256', $manifestJson);
            $report['artifacts'] = $artifactPaths;

            return $report;
        } catch (\Throwable $error) {
            self::removeTree($stageDir);
            throw $error;
        }
    }

    /**
     * 收集装配启动后要绑定摘要的宿主 PHP 文件。
     * 只登记配置文件、契约生成物、翻译和受管插件登记入口；装配区自身永不纳入。
     *
     * @param list<string> $managedPlugins
     * @param array<string, string>|null $hostFileOverrides 候选构建期内存覆盖字节（server 相对路径 => 字节）
     * @return array<string, string> server 相对路径 => sha256
     */
    private static function collectHostFileHashes(
        string $serverRoot,
        array $managedPlugins,
        string $assemblyRoot,
        ?array $hostFileOverrides = null,
    ): array {
        $rootReal = realpath($serverRoot);
        if (!is_string($rootReal)) {
            return [];
        }
        $rootReal = str_replace('\\', '/', $rootReal);
        $assemblyReal = realpath($assemblyRoot);
        $assemblyPrefix = is_string($assemblyReal) ? str_replace('\\', '/', $assemblyReal) : null;

        $scanRoots = [
            'config',
            'plugin/sandadmin/config',
            'plugin/sandadmin/resource/translations',
            'plugin/sandadmin/src/Contract/Generated',
        ];
        foreach ($managedPlugins as $app) {
            $scanRoots[] = 'plugin/' . $app . '/config';
        }

        $files = [];
        foreach (array_unique($scanRoots) as $scanRoot) {
            $dir = $rootReal . '/' . $scanRoot;
            if (!is_dir($dir)) {
                continue;
            }
            if (is_link($dir)) {
                throw new \RuntimeException('宿主扫描目录禁止符号链接：' . $scanRoot);
            }
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($iterator as $file) {
                if (!$file instanceof \SplFileInfo) {
                    continue;
                }
                if ($file->isLink()) {
                    throw new \RuntimeException('宿主登记文件禁止符号链接：' . $file->getPathname());
                }
                if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') {
                    continue;
                }
                $real = realpath($file->getPathname());
                if (!is_string($real)) {
                    throw new \RuntimeException('宿主登记文件真实路径不可解析：' . $file->getPathname());
                }
                $normalized = str_replace('\\', '/', $real);
                if ($assemblyPrefix !== null && str_starts_with($normalized, $assemblyPrefix . '/')) {
                    continue;
                }
                if (!str_starts_with($normalized, $rootReal . '/')) {
                    throw new \RuntimeException('宿主登记文件真实路径越界：' . $normalized);
                }
                $relative = substr($normalized, strlen($rootReal) + 1);
                $files[$relative] = SourceHash::hashFile($normalized);
            }
        }

        foreach ([
            'support/bootstrap.php',
            'start.php',
            BuildKind::MANIFEST_FILE,
            'plugin/sandadmin/config/plugin-routes.generated.json',
            'plugin/sandadmin/config/connection-budget.generated.json',
        ] as $explicit) {
            $file = $rootReal . '/' . $explicit;
            if (is_file($file) && !is_link($file)) {
                $files[$explicit] = SourceHash::hashFile($file);
            }
        }
        foreach (self::bootEntryHashes($rootReal, $managedPlugins) as $path => $hash) {
            $files[$path] = $hash;
        }
        if ($hostFileOverrides !== null) {
            foreach ($hostFileOverrides as $relative => $bytes) {
                if ($relative === 'plugin/sandadmin/contract/openapi.yaml') {
                    continue;
                }
                $files[$relative] = hash('sha256', $bytes);
            }
        }
        ksort($files, SORT_STRING);

        return $files;
    }

    /**
     * 登记启动前要执行的自动加载文件与启动回调类文件。
     * 装配启动守卫只按这份清单冻结字节；缺一个真实入口都会拒启，所以构建期必须同口径收齐。
     *
     * @param list<string> $managedPlugins
     * @return array<string, string> server 相对路径 => sha256
     */
    private static function bootEntryHashes(string $rootReal, array $managedPlugins): array
    {
        $configFiles = [];
        foreach (['config/autoload.php', 'config/bootstrap.php'] as $entry) {
            if (is_file($rootReal . '/' . $entry)) {
                $configFiles[] = $entry;
            }
        }
        $hostPluginConfig = $rootReal . '/config/plugin';
        if (is_dir($hostPluginConfig)) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($hostPluginConfig, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if (!$file instanceof \SplFileInfo || !$file->isFile()) {
                    continue;
                }
                if (in_array($file->getBasename(), ['autoload.php', 'bootstrap.php'], true)) {
                    $configFiles[] = substr(str_replace('\\', '/', $file->getPathname()), strlen($rootReal) + 1);
                }
            }
        }
        foreach (array_unique(['sandadmin', ...$managedPlugins]) as $app) {
            foreach (['autoload.php', 'bootstrap.php'] as $name) {
                $entry = 'plugin/' . $app . '/config/' . $name;
                if (is_file($rootReal . '/' . $entry)) {
                    $configFiles[] = $entry;
                }
            }
        }

        $autoloadFiles = [];
        $bootstrapClasses = [];
        foreach (array_unique($configFiles) as $entry) {
            $file = $rootReal . '/' . $entry;
            $source = file_get_contents($file);
            if (!is_string($source)) {
                throw new \RuntimeException('启动配置文件不可读：' . $entry);
            }
            if (basename($entry) === 'autoload.php') {
                foreach (self::autoloadFilesIn($source, $rootReal, $entry) as $autoloadFile) {
                    $autoloadFiles[$autoloadFile] = true;
                }
                continue;
            }
            foreach (self::bootstrapClassesIn($source, $entry) as $class) {
                $bootstrapClasses[$class] = true;
            }
        }

        $files = [];
        foreach (array_keys($autoloadFiles) as $path) {
            $relative = self::relativeHostFile($rootReal, $path, '自动加载文件');
            $files[$relative] = SourceHash::hashFile($rootReal . '/' . $relative);
        }
        foreach (array_keys($bootstrapClasses) as $class) {
            $classFile = self::findClassFile($class);
            if ($classFile === null) {
                throw new \RuntimeException('启动回调类无法由 Composer 定位：' . $class);
            }
            $relative = self::relativeHostFile($rootReal, $classFile, '启动回调类文件');
            $files[$relative] = SourceHash::hashFile($rootReal . '/' . $relative);
        }

        return $files;
    }

    /**
     * 构建期只解释 Webman 标准 autoload 写法，不执行配置 PHP。
     *
     * @return list<string>
     */
    private static function autoloadFilesIn(string $source, string $rootReal, string $entry): array
    {
        $body = self::returnedArrayBody($source, $entry);
        if (preg_match('/[\'\"]files[\'\"]\s*=>\s*/', $body, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return [];
        }
        $open = strpos($body, '[', (int) $match[0][1] + strlen($match[0][0]));
        if (!is_int($open)) {
            throw new \RuntimeException('自动加载 files 必须是数组：' . $entry);
        }
        $close = self::arrayEnd($body, $open, $entry);
        $files = [];
        foreach (self::splitTopLevel(substr($body, $open + 1, $close - $open - 1)) as $expression) {
            $path = self::concatenatedPath($expression, $rootReal, $entry);
            if ($path === '') {
                throw new \RuntimeException('自动加载文件必须是字符串：' . $entry);
            }
            $files[$path] = true;
        }

        return array_keys($files);
    }

    /**
     * 构建期只解释 Webman 标准 bootstrap 写法，不执行配置 PHP。
     *
     * @return list<string>
     */
    private static function bootstrapClassesIn(string $source, string $entry): array
    {
        $body = self::returnedArrayBody($source, $entry);
        $classPattern = '/[\\\\A-Za-z_][\\\\A-Za-z0-9_]*::class/i';
        $rest = preg_replace($classPattern, '', $body);
        $rest = preg_replace('/[\s,\[\]]/', '', is_string($rest) ? $rest : '');
        if ($rest !== '') {
            throw new \RuntimeException('启动回调配置只支持类名::class 数组：' . $entry);
        }
        preg_match_all($classPattern, $body, $matches);
        $classes = [];
        foreach ($matches[0] as $classExpression) {
            $class = ltrim(substr($classExpression, 0, -7), '\\');
            if ($class === '') {
                throw new \RuntimeException('启动回调类必须是字符串：' . $entry);
            }
            $classes[$class] = true;
        }

        return array_keys($classes);
    }

    /** 取 return 后的短数组文本；注释先剥离，字符串内容保持原样。 */
    private static function returnedArrayBody(string $source, string $entry): string
    {
        $code = self::withoutPhpComments($source);
        if (preg_match('/\breturn\b/', $code, $match, PREG_OFFSET_CAPTURE) !== 1) {
            throw new \RuntimeException('启动配置文件必须 return 数组：' . $entry);
        }
        $open = strpos($code, '[', (int) $match[0][1] + strlen($match[0][0]));
        if (!is_int($open)) {
            throw new \RuntimeException('启动配置文件必须 return 短数组：' . $entry);
        }
        $close = self::arrayEnd($code, $open, $entry);

        return substr($code, $open, $close - $open + 1);
    }

    /** 扫描短数组配对括号；字符串里的括号不参与计数。 */
    private static function arrayEnd(string $text, int $open, string $entry): int
    {
        $depth = 0;
        $quote = '';
        $escaped = false;
        $length = strlen($text);
        for ($i = $open; $i < $length; $i++) {
            $char = $text[$i];
            if ($quote !== '') {
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === $quote) {
                    $quote = '';
                }
                continue;
            }
            if ($char === '\'' || $char === '"') {
                $quote = $char;
                continue;
            }
            if ($char === '[') {
                $depth++;
            } elseif ($char === ']') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        throw new \RuntimeException('启动配置数组括号不配对：' . $entry);
    }

    /** 去掉 PHP 注释，保留字符串字面量不被误当代码解析。 */
    private static function withoutPhpComments(string $source): string
    {
        $code = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $code .= $token[1];
                continue;
            }
            $code .= $token;
        }

        return $code;
    }

    /**
     * 按顶层逗号拆开数组元素；字符串与嵌套括号里的逗号不拆。
     *
     * @return list<string>
     */
    private static function splitTopLevel(string $list): array
    {
        $items = [];
        $buffer = '';
        $quote = '';
        $escaped = false;
        $depth = 0;
        $length = strlen($list);
        for ($i = 0; $i < $length; $i++) {
            $char = $list[$i];
            if ($quote !== '') {
                $buffer .= $char;
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === $quote) {
                    $quote = '';
                }
                continue;
            }
            if ($char === '\'' || $char === '"') {
                $quote = $char;
                $buffer .= $char;
                continue;
            }
            if ($char === '[') {
                $depth++;
            } elseif ($char === ']') {
                $depth--;
            }
            if ($char === ',' && $depth === 0) {
                $item = trim($buffer);
                if ($item !== '') {
                    $items[] = $item;
                }
                $buffer = '';
                continue;
            }
            $buffer .= $char;
        }
        $item = trim($buffer);
        if ($item !== '') {
            $items[] = $item;
        }

        return $items;
    }

    /** 解释 base_path()、dirname(__DIR__) 与字符串拼接；遇到变量或函数计算就拒绝继续构建。 */
    private static function concatenatedPath(string $expression, string $rootReal, string $entry): string
    {
        $configParent = dirname(dirname($rootReal . '/' . $entry));
        $term = '(?:base_path\s*\(\s*\)|dirname\s*\(\s*__DIR__\s*\)|\'(?:\\\\.|[^\'\\\\])*\'|"(?:\\\\.|[^"\\\\])*")';
        if (preg_match('/^' . $term . '(?:\s*\.\s*' . $term . ')*$/i', $expression) !== 1) {
            throw new \RuntimeException('自动加载文件只支持 base_path()、dirname(__DIR__) 与字符串拼接：' . $entry);
        }
        preg_match_all('/' . $term . '/i', $expression, $matches);
        $path = '';
        foreach ($matches[0] as $part) {
            if (preg_match('/^base_path\s*\(\s*\)$/i', $part) === 1) {
                $path .= $rootReal;
                continue;
            }
            if (preg_match('/^dirname\s*\(\s*__DIR__\s*\)$/i', $part) === 1) {
                $path .= $configParent;
                continue;
            }
            $path .= self::decodePhpString($part);
        }

        return $path;
    }

    /** 还原单双引号 PHP 字符串里的真实路径文本。 */
    private static function decodePhpString(string $text): string
    {
        $inner = substr($text, 1, -1);
        if (str_starts_with($text, '\'')) {
            return strtr($inner, ["\\'" => "'", '\\\\' => '\\']);
        }

        return stripcslashes($inner);
    }

    /** 把绝对或 server 相对路径归一成 server 相对路径；越界、缺失与符号链接都拒绝。 */
    private static function relativeHostFile(string $rootReal, string $path, string $label): string
    {
        $path = str_replace('\\', '/', $path);
        if (!str_starts_with($path, '/') && preg_match('/^[A-Za-z]:\//', $path) !== 1) {
            $path = $rootReal . '/' . $path;
        }
        if (!is_file($path) || is_link($path)) {
            throw new \RuntimeException($label . '缺失或为符号链接：' . $path);
        }
        $real = realpath($path);
        if (!is_string($real)) {
            throw new \RuntimeException($label . '真实路径不可解析：' . $path);
        }
        $normalized = str_replace('\\', '/', $real);
        if (!str_starts_with($normalized, $rootReal . '/')) {
            throw new \RuntimeException($label . '越出 server 根目录：' . $normalized);
        }

        return substr($normalized, strlen($rootReal) + 1);
    }

    private static function findClassFile(string $class): ?string
    {
        if (class_exists($class, false)) {
            $file = (new \ReflectionClass($class))->getFileName();
            if (is_string($file)) {
                return $file;
            }
        }
        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            $file = $loader->findFile($class);
            if (is_string($file)) {
                return $file;
            }
        }

        return null;
    }

    /**
     * 只读收集受管插件的版本、manifest 摘要与前端清单。
     * 缺有效包清单、版本、摘要或登记入口时直接拒绝出包，禁止任何 0.0.0 占位。
     * @param array<string, string> $pluginStems
     * @param array<string, string> $versionOverrides
     * @param array<string, string>|null $hostFileOverrides 候选构建期内存覆盖字节（server 相对路径 => 字节）
     * @return array{versions: array<string, string>, manifest_hashes: array<string, string>, frontend: array<string, array<string, mixed>>, problems: list<string>}
     */
    private static function collectPluginMeta(string $serverRoot, array $pluginStems, array $versionOverrides, ?array $hostFileOverrides = null): array
    {
        $versions = [];
        $manifestHashes = [];
        $frontend = [];
        $problems = [];

        $apps = array_keys($pluginStems);
        sort($apps);
        foreach ($apps as $app) {
            $appDir = $serverRoot . '/plugin/' . $app;
            $manifestFile = $appDir . '/manifest.json';
            if (!is_file($manifestFile) || is_link($manifestFile)) {
                $problems[] = "受管插件 {$app} 缺少有效包清单 manifest.json";
                continue;
            }
            $raw = @file_get_contents($manifestFile);
            if ($raw === false) {
                $problems[] = "受管插件 {$app} 的 manifest.json 不可读";
                continue;
            }
            $parsed = PluginPackageManifest::parse($raw);
            if ($parsed['manifest'] === null) {
                foreach ($parsed['problems'] as $problem) {
                    $problems[] = "受管插件 {$app} 包清单无效：{$problem}";
                }
                continue;
            }
            $package = $parsed['manifest'];
            if ($package->app !== $app) {
                $problems[] = "受管插件 {$app} 包清单 app 字段不符：{$package->app}";
                continue;
            }

            $version = $package->version;
            $override = $versionOverrides[$app] ?? null;
            if ($override !== null && $override !== '' && $override !== $version) {
                $problems[] = "受管插件 {$app} 版本覆盖 {$override} 与包清单 {$version} 不一致";
                continue;
            }
            if ($version === '') {
                $problems[] = "受管插件 {$app} 缺少有效包版本";
                continue;
            }

            foreach (['config/route.php', 'config/route.generated.php'] as $entry) {
                $entryFile = $appDir . '/' . $entry;
                $overrideKey = 'plugin/' . $app . '/' . $entry;
                $hasOverride = $hostFileOverrides !== null
                    && array_key_exists($overrideKey, $hostFileOverrides)
                    && $hostFileOverrides[$overrideKey] !== '';
                if (!$hasOverride && (!is_file($entryFile) || is_link($entryFile))) {
                    $problems[] = "受管插件 {$app} 缺少登记入口：{$entry}";
                }
            }

            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                $problems[] = "受管插件 {$app} 的 manifest.json 不是合法 JSON 对象";
                continue;
            }
            $frontendEntry = [
                'app' => $app,
                'route_prefix' => '/plugin/' . $app,
                'entry' => null,
                'menus' => [],
                'locales' => [],
            ];
            if (isset($decoded['frontend']) && is_array($decoded['frontend'])) {
                $frontendEntry['entry'] = $decoded['frontend']['entry'] ?? null;
                if (isset($decoded['frontend']['route_prefix']) && is_string($decoded['frontend']['route_prefix'])) {
                    $frontendEntry['route_prefix'] = $decoded['frontend']['route_prefix'];
                }
            }
            if (isset($decoded['menus']) && is_array($decoded['menus'])) {
                $frontendEntry['menus'] = $decoded['menus'];
            }
            if (isset($decoded['locales']) && is_array($decoded['locales'])) {
                $frontendEntry['locales'] = $decoded['locales'];
            }

            $manifestHashes[$app] = hash('sha256', $raw);
            $versions[$app] = $version;
            $frontendEntry['version'] = $version;
            $frontend[$app] = $frontendEntry;
        }

        return [
            'versions' => $versions,
            'manifest_hashes' => $manifestHashes,
            'frontend' => $frontend,
            'problems' => $problems,
        ];
    }

    /**
     * 渲染全部必需装配成员。
     * @param list<Operation> $hostOps
     * @param array<string, list<Operation>> $pluginOps
     * @param list<string> $routeEntries
     * @param list<array{plugin: string, method: string, path: string, handler: string, permission_kind: string, permission_codes: list<string>}> $routeBindings
     * @param array<string, string> $permissions
     * @param list<TreeNode> $tree
     * @param list<string> $adminCodes
     * @param list<SidebarMenu> $sidebar
     * @param array<string, ErrorEntry> $catalog
     * @param list<McpSpec> $tools
     * @param list<array{plugin: string, name: string, connections_per_process: int}> $connectionRows
     * @param array<string, array<string, mixed>> $frontend
     * @param list<string> $sourceLabels
     * @return array<string, string> 相对路径 => 字节内容
     */
    private static function renderMembers(
        array $hostOps,
        array $pluginOps,
        array $routeEntries,
        array $routeBindings,
        array $permissions,
        array $tree,
        array $adminCodes,
        array $sidebar,
        array $catalog,
        array $tools,
        array $connectionRows,
        array $frontend,
        array $sourceLabels,
        string $sourceHash,
    ): array {
        $routesPayload = [];
        foreach ($hostOps as $op) {
            $routesPayload[] = [
                'method' => $op['method'],
                'path' => $op['path'],
                'operation_id' => $op['operation_id'],
                'handler' => $op['handler'],
                'permission_kind' => $op['permission_kind'],
                'permission_codes' => $op['permission_codes'],
            ];
        }

        $header = SourceHash::headerLines($sourceLabels, $sourceHash);

        $members = [
            'routes.json' => AssemblyManifest::encodeJson([
                '_comment' => $header,
                'routes' => $routesPayload,
            ]),
            'plugin-routes.json' => PhpEmit::emitPluginRoutes($routeEntries, $routeBindings, $sourceLabels, $sourceHash),
            'host-route.generated.php' => PhpEmit::emitRoutes($hostOps, $sourceLabels, $sourceHash),
            'PermissionRegistry.php' => PhpEmit::emitPermissionRegistry($permissions, $tree, $adminCodes, $sidebar, $sourceLabels, $sourceHash),
            'McpToolRegistry.php' => PhpEmit::emitMcpRegistry($tools, $sourceLabels, $sourceHash),
            'ErrorCodeRegistry.php' => PhpEmit::emitErrorRegistry($catalog, $sourceLabels, $sourceHash),
            'permissions.json' => AssemblyManifest::encodeJson([
                '_comment' => $header,
                'permissions' => $permissions,
            ]),
            'permission-tree.json' => AssemblyManifest::encodeJson([
                '_comment' => $header,
                'tree' => $tree,
                'sidebar' => $sidebar,
                'admin_permissions' => $adminCodes,
            ]),
            'errors.json' => AssemblyManifest::encodeJson([
                '_comment' => $header,
                'errors' => $catalog,
            ]),
            'mcp-tools.json' => AssemblyManifest::encodeJson([
                '_comment' => $header,
                'tools' => $tools,
            ]),
            'connection-budget.json' => PhpEmit::emitConnectionBudget($connectionRows, $sourceLabels, $sourceHash),
            'frontend-manifest.json' => AssemblyManifest::encodeJson([
                '_comment' => $header,
                'plugins' => $frontend,
            ]),
            'translations/zh_CN/error.php' => PhpEmit::emitErrorTranslations($catalog, $sourceLabels, $sourceHash),
            'PluginHttpInvoker.php' => PhpEmit::emitPluginHttpInvoker($routeBindings, $sourceLabels, $sourceHash),
        ];
        foreach ($pluginOps as $app => $ops) {
            $members['plugin-routes/' . $app . '/route.generated.php'] = PhpEmit::emitPluginRouteTable($ops, $sourceLabels, $sourceHash);
            $members['plugin-routes/' . $app . '/route.php'] = PhpEmit::emitPluginRouteShell($app, $sourceLabels, $sourceHash);
        }

        return $members;
    }

    /**
     * 递归清理未完成的暂存目录。
     */
    public static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            if (!$item instanceof \SplFileInfo) {
                continue;
            }
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}
