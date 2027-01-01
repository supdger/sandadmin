<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Migration\Exception\MigrationException;

/**
 * 结构清单与差异核验。清单是随制品分发的只读期望，不在运行时从目标库学习；
 * 导出器和执行器共用同一套规范化探针，保证候选清单与线上核验口径一致。
 *
 * @phpstan-import-type NamespaceIndex from SchemaStreamParser
 */
final class MigrationSchema
{
    /**
     * @param array<string, mixed>|null $document 内存文档模式（fromDocument）持有完整数组；文件模式为 null
     * @param array<string, NamespaceIndex|null> $namespaceIndex 文件模式持有的流式元数据索引
     */
    private function __construct(
        private readonly ?array $document,
        private readonly string $manifestHash,
        private readonly MigrationDialect $dialect,
        private readonly ?string $sourcePath = null,
        private readonly array $namespaceIndex = [],
    ) {
    }

    public static function fromFile(string $path, ?MigrationDialect $dialect = null): self
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new MigrationException("结构清单不可读：{$path}");
        }
        $manifestHash = hash_file('sha256', $path);
        if (!is_string($manifestHash)) {
            throw new MigrationException("结构清单不可读：{$path}");
        }
        $parsed = SchemaStreamParser::parseFile($path);
        $dialectValue = $parsed['dialect'];
        $fileDialect = is_string($dialectValue) ? MigrationDialect::tryFrom($dialectValue) : null;
        if ($parsed['format_version'] !== 1
            || !$fileDialect instanceof MigrationDialect
            || ($dialect instanceof MigrationDialect && $fileDialect !== $dialect)
            || !is_array($parsed['namespaces'])) {
            throw new MigrationException('结构清单格式、方言或命名空间根键不符合 format_version=1');
        }

        return new self(null, $manifestHash, $fileDialect, $path, $parsed['namespaces']);
    }

    /** @param array<string, mixed> $document */
    public static function fromDocument(array $document): self
    {
        $dialectValue = $document['dialect'] ?? null;
        if (!is_string($dialectValue)) {
            throw new MigrationException('结构清单缺少 dialect');
        }
        $dialect = MigrationDialect::tryFrom($dialectValue);
        if (!$dialect instanceof MigrationDialect) {
            throw new MigrationException('结构清单 dialect 不受支持');
        }

        return new self($document, hash('sha256', self::encodeCanonical($document)), $dialect);
    }

    public function manifestHash(): string
    {
        return $this->manifestHash;
    }

    public function dialect(): MigrationDialect
    {
        return $this->dialect;
    }

    /** @return array<string, mixed> */
    public function document(): array
    {
        if ($this->document !== null) {
            return $this->document;
        }
        if ($this->sourcePath === null) {
            return [];
        }
        $raw = file_get_contents($this->sourcePath);
        if ($raw === false) {
            throw new MigrationException("结构清单不可读：{$this->sourcePath}");
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new MigrationException("结构清单不是合法 JSON：{$this->sourcePath}");
        }
        $document = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $document[$key] = $value;
            }
        }

        return $document;
    }

    /**
     * 校验目录文件与清单摘要、覆盖版本、步骤清单及逐项审定标记。
     * 指定 $targetNamespace 时仅核对单个命名空间；插件命名空间额外强校验对象所有权与 SQL 许可范围。
     *
     * @return list<string> 问题清单；空数组表示可作为执行依据
     */
    public function catalogProblems(
        MigrationCatalog $catalog,
        ?string $targetNamespace = null,
        ?MigrationOwnershipScope $ownershipScope = null,
    ): array {
        if ($this->document === null) {
            return $this->catalogProblemsFromIndex($catalog, $targetNamespace, $ownershipScope);
        }
        $problems = [];
        $namespaces = $this->document['namespaces'] ?? null;
        if (!is_array($namespaces)) {
            return ['结构清单 namespaces 不是对象'];
        }
        $filesToCheck = $targetNamespace !== null
            ? $catalog->forNamespace($targetNamespace)
            : $catalog->all();
        $checkedOwnership = [];
        foreach ($filesToCheck as $file) {
            $namespace = $namespaces[$file->namespace] ?? null;
            if (!is_array($namespace)) {
                $problems[] = "结构清单缺少命名空间 {$file->namespace}";
                continue;
            }
            $scope = $ownershipScope !== null && $ownershipScope->namespace === $file->namespace
                ? $ownershipScope
                : ($file->namespace === 'host'
                    ? MigrationOwnershipScope::forHost()
                    : MigrationOwnershipScope::forPlugin($file->namespace));
            $managedObjects = $namespace['managed_objects'] ?? null;
            if (!is_array($managedObjects) || $managedObjects === []) {
                $problems[] = "结构清单缺少 {$file->namespace} 的受管对象清单";
            } elseif ($scope->isPlugin()) {
                $scope = $scope->withOwnedObjects($this->ownershipObjectKeys($file->namespace));
                if (!isset($checkedOwnership[$file->namespace])) {
                    $checkedOwnership[$file->namespace] = true;
                    foreach ($managedObjects as $key) {
                        if (!is_string($key) || self::isControlObjectKey($key)) {
                            continue;
                        }
                        if (!$scope->allowsObjectKey($key)) {
                            $problems[] = "插件结构清单 {$file->namespace} 越界声明非所属对象：{$key}";
                        }
                    }
                }
            }
            $versions = $namespace['versions'] ?? null;
            if (!is_array($versions) || !isset($versions[$file->version]) || !is_array($versions[$file->version])) {
                $problems[] = "结构清单缺少 {$file->namespace}/{$file->version} 的期望结构";
            } elseif (($versions[$file->version]['complete'] ?? false) !== true) {
                $problems[] = "结构清单 {$file->namespace}/{$file->version} 未经参考库审定";
            }
            $this->checkRetiredHistory($file, $namespace['historical_variants'] ?? null, $problems);
            $this->checkFileManifestEntries(
                $file,
                $namespace['files'] ?? null,
                $namespace['down_terminal'] ?? null,
                $problems,
                $catalog,
                $scope,
            );
        }

        return $problems;
    }

    /** @return list<string> */
    private function catalogProblemsFromIndex(
        MigrationCatalog $catalog,
        ?string $targetNamespace,
        ?MigrationOwnershipScope $ownershipScope,
    ): array {
        $problems = [];
        $filesToCheck = $targetNamespace !== null
            ? $catalog->forNamespace($targetNamespace)
            : $catalog->all();
        $checkedOwnership = [];
        foreach ($filesToCheck as $file) {
            $namespace = $this->namespaceIndex[$file->namespace] ?? null;
            if (!is_array($namespace)) {
                $problems[] = "结构清单缺少命名空间 {$file->namespace}";
                continue;
            }
            $scope = $ownershipScope !== null && $ownershipScope->namespace === $file->namespace
                ? $ownershipScope
                : ($file->namespace === 'host'
                    ? MigrationOwnershipScope::forHost()
                    : MigrationOwnershipScope::forPlugin($file->namespace));
            $managedObjects = $namespace['managed_objects'];
            if (!is_array($managedObjects) || $managedObjects === []) {
                $problems[] = "结构清单缺少 {$file->namespace} 的受管对象清单";
            } elseif ($scope->isPlugin()) {
                $scope = $scope->withOwnedObjects($this->ownershipObjectKeys($file->namespace));
                if (!isset($checkedOwnership[$file->namespace])) {
                    $checkedOwnership[$file->namespace] = true;
                    foreach ($managedObjects as $key) {
                        if (!is_string($key) || self::isControlObjectKey($key)) {
                            continue;
                        }
                        if (!$scope->allowsObjectKey($key)) {
                            $problems[] = "插件结构清单 {$file->namespace} 越界声明非所属对象：{$key}";
                        }
                    }
                }
            }
            $versionEntry = $namespace['versions_valid'] ? ($namespace['versions'][$file->version] ?? null) : null;
            if (!is_array($versionEntry)) {
                $problems[] = "结构清单缺少 {$file->namespace}/{$file->version} 的期望结构";
            } elseif (!$versionEntry['complete']) {
                $problems[] = "结构清单 {$file->namespace}/{$file->version} 未经参考库审定";
            }
            $this->checkRetiredHistory($file, $namespace['historical_variants'], $problems);
            $this->checkFileManifestEntries(
                $file,
                $namespace['files'],
                $namespace['down_terminal'],
                $problems,
                $catalog,
                $scope,
            );
        }

        return $problems;
    }

    /** @param list<string> $problems */
    private function checkRetiredHistory(MigrationFile $file, mixed $historicalVariants, array &$problems): void
    {
        if (!MigrationRetirement::isRetired($file)) {
            return;
        }
        $retiredVariant = is_array($historicalVariants) ? ($historicalVariants['d01_retired'] ?? null) : null;
        $retiredManaged = is_array($retiredVariant) ? ($retiredVariant['managed_objects'] ?? null) : null;
        $retiredVersions = is_array($retiredVariant) ? ($retiredVariant['versions'] ?? null) : null;
        if (!is_array($retiredManaged) || $retiredManaged === []) {
            $problems[] = "结构清单缺少 {$file->namespace} 的历史受管对象清单";
        }
        if (!is_array($retiredVersions) || !isset($retiredVersions[$file->version]) || !is_array($retiredVersions[$file->version])) {
            $problems[] = "结构清单缺少历史 {$file->namespace}/{$file->version} 的期望结构";
        } elseif (($retiredVersions[$file->version]['complete'] ?? false) !== true
            || !isset($retiredVersions[$file->version]['added_objects'])
            || !is_array($retiredVersions[$file->version]['added_objects'])) {
            $problems[] = "结构清单历史 {$file->namespace}/{$file->version} 未经参考库审定";
        }
    }

    private function retiredVariant(string $namespace): mixed
    {
        if ($this->document === null) {
            $historicalVariants = $this->namespaceIndex[$namespace]['historical_variants'] ?? null;
        } else {
            $namespaces = $this->document['namespaces'] ?? null;
            $entry = is_array($namespaces) ? ($namespaces[$namespace] ?? null) : null;
            $historicalVariants = is_array($entry) ? ($entry['historical_variants'] ?? null) : null;
        }

        return is_array($historicalVariants) ? ($historicalVariants['d01_retired'] ?? null) : null;
    }

    /** @param list<string> $problems */
    private function checkFileManifestEntries(
        MigrationFile $file,
        mixed $files,
        mixed $downTerminal,
        array &$problems,
        MigrationCatalog $catalog,
        MigrationOwnershipScope $scope,
    ): void {
        if ($scope->isPlugin()) {
            try {
                PluginMigrationSqlValidator::assertAllowed($file->sql(), $scope, $this->dialect);
            } catch (MigrationException $error) {
                $problems[] = "插件 {$file->namespace}/{$file->version} up SQL 违规：{$error->getMessage()}";
            }
            if ($file->hasDown()) {
                try {
                    PluginMigrationSqlValidator::assertAllowed($file->downSql(), $scope, $this->dialect);
                } catch (MigrationException $error) {
                    $problems[] = "插件 {$file->namespace}/{$file->version} down SQL 违规：{$error->getMessage()}";
                }
            }
        }

        $entry = is_array($files) ? ($files[$file->version] ?? null) : null;
        if (!is_array($entry)) {
            $problems[] = "结构清单缺少 {$file->namespace}/{$file->version} 的文件摘要";

            return;
        }
        $up = $entry['up'] ?? null;
        if (!is_array($up)
            || ($up['name'] ?? null) !== $file->name
            || ($up['sha256'] ?? null) !== $file->checksum) {
            $problems[] = "结构清单 {$file->namespace}/{$file->version} 的 up 文件摘要不符";
        } elseif (!is_array($up['steps'] ?? null)
            || self::canonicalize($up['steps']) !== self::canonicalize(self::stepsForSql($file->sql(), $file->version, 'up', $this->dialect, $file->namespace))) {
            $problems[] = "结构清单 {$file->namespace}/{$file->version} 的 up 步骤清单不符";
        }
        $down = $entry['down'] ?? null;
        if ($file->hasDown()) {
            if (!is_array($down)
                || ($down['name'] ?? null) !== $file->downName
                || ($down['sha256'] ?? null) !== $file->downChecksum()) {
                $problems[] = "结构清单 {$file->namespace}/{$file->version} 的 down 文件摘要不符";
            } elseif (!is_array($down['steps'] ?? null)
                || self::canonicalize($down['steps']) !== self::canonicalize(self::stepsForSql($file->downSql(), $file->version, 'down', $this->dialect, $file->namespace))) {
                $problems[] = "结构清单 {$file->namespace}/{$file->version} 的 down 步骤清单不符";
            }
            $expectedPrev = $catalog->previousVersion($file->namespace, $file->version);
            $acceptedPrev = [$expectedPrev => true];
            foreach ($catalog->retiredRangesForNamespace($file->namespace) as $retiredRange) {
                $retiredEnd = str_pad((string) $retiredRange->to, 4, '0', STR_PAD_LEFT);
                if ((int) $file->version > $retiredRange->to && (int) $expectedPrev < $retiredRange->to) {
                    // 既有审定清单按原始历史序列记录退役终点；执行器在接管后按活动序列回到退役前版本。
                    $acceptedPrev[$retiredEnd] = true;
                }
            }
            $recordedPrev = is_array($downTerminal) ? ($downTerminal[$file->version] ?? null) : null;
            if (!is_string($recordedPrev) || !isset($acceptedPrev[$recordedPrev])) {
                $problems[] = "结构清单缺少 {$file->namespace}/{$file->version} 的期望 down 终态";
            }
        } elseif ($down !== null) {
            $problems[] = "结构清单 {$file->namespace}/{$file->version} 登记了不存在的 down 文件";
        }
        $backfill = $entry['backfill'] ?? null;
        if ($file->hasBackfill()) {
            if (!is_array($backfill)
                || ($backfill['name'] ?? null) !== $file->backfillName
                || ($backfill['sha256'] ?? null) !== $file->backfillChecksum()) {
                $problems[] = "结构清单 {$file->namespace}/{$file->version} 的回填文件摘要不符";
            } elseif (!is_array($backfill['steps'] ?? null)
                || self::canonicalize($backfill['steps']) !== self::canonicalize(self::stepsForSql(
                    $file->backfillSql(),
                    $file->version,
                    $file->backfillDirection ?? 'up',
                    $this->dialect,
                    $file->namespace,
                    true,
                ))) {
                $problems[] = "结构清单 {$file->namespace}/{$file->version} 的回填步骤清单不符";
            }
        } elseif ($backfill !== null) {
            $problems[] = "结构清单 {$file->namespace}/{$file->version} 登记了不存在的回填文件";
        }
    }

    /**
     * @return array<string, mixed> 对象路径 => 规范化对象
     */
    public function expectedObjects(string $namespace, string $version): array
    {
        if ($this->document === null) {
            $namespaceEntry = $this->namespaceIndex[$namespace] ?? null;
            if (!is_array($namespaceEntry)) {
                throw new MigrationException("结构清单缺少命名空间 {$namespace}");
            }
            $entry = $namespaceEntry['versions_valid'] ? ($namespaceEntry['versions'][$version] ?? null) : null;
            if (!is_array($entry)
                || !$entry['complete']
                || !$entry['has_objects']
                || $entry['objects_offset'] === null
                || $entry['objects_length'] === null
                || $this->sourcePath === null) {
                throw new MigrationException("结构清单缺少已审定的 {$namespace}/{$version} 期望结构");
            }
            $rawObjects = SchemaStreamParser::readObjectsSlice(
                $this->sourcePath,
                $entry['objects_offset'],
                $entry['objects_length'],
            );
            $objects = [];
            foreach ($rawObjects as $key => $object) {
                if (is_string($key) && !self::isControlObjectKey($key)) {
                    $objects[$key] = $object;
                }
            }

            return $objects;
        }
        $namespaces = $this->document['namespaces'] ?? null;
        if (!is_array($namespaces)) {
            throw new MigrationException('结构清单 namespaces 不是对象');
        }
        $namespaceEntry = $namespaces[$namespace] ?? null;
        if (!is_array($namespaceEntry)) {
            throw new MigrationException("结构清单缺少命名空间 {$namespace}");
        }
        $versions = $namespaceEntry['versions'] ?? null;
        $entry = is_array($versions) ? ($versions[$version] ?? null) : null;
        if (!is_array($entry) || ($entry['complete'] ?? false) !== true || !isset($entry['objects']) || !is_array($entry['objects'])) {
            throw new MigrationException("结构清单缺少已审定的 {$namespace}/{$version} 期望结构");
        }
        $objects = [];
        foreach ($entry['objects'] as $key => $object) {
            if (is_string($key) && !self::isControlObjectKey($key)) {
                $objects[$key] = $object;
            }
        }

        return $objects;
    }

    /**
     * 历史退役区间（D01 0015–0040）的可信期望结构：退役版本从 historical_variants.d01_retired 读取，
     * 其余边界沿用主 versions。
     *
     * @return array<string, mixed> 对象路径 => 规范化对象
     */
    public function historicalExpectedObjects(string $namespace, string $version): array
    {
        if (!MigrationRetirement::isRetiredHostVersion($namespace, $version)) {
            return $this->expectedObjects($namespace, $version);
        }
        $retiredVariant = $this->retiredVariant($namespace);
        $versions = is_array($retiredVariant) ? ($retiredVariant['versions'] ?? null) : null;
        $entry = is_array($versions) ? ($versions[$version] ?? null) : null;
        if (!is_array($entry)
            || ($entry['complete'] ?? false) !== true
            || !isset($entry['added_objects'])
            || !is_array($entry['added_objects'])) {
            throw new MigrationException("结构清单缺少已审定的历史 {$namespace}/{$version} 期望结构");
        }
        $objects = $this->expectedObjects($namespace, $version);
        foreach ($entry['added_objects'] as $key => $object) {
            if (is_string($key) && !self::isControlObjectKey($key)) {
                $objects[$key] = $object;
            }
        }

        return self::canonicalObjectMap($objects);
    }

    /**
     * 历史退役区间核验使用的受管对象全集：合并当前受管对象与历史退役对象，
     * 确保 abort 原态能捕获残留的历史对象，finalize 终态能完整校验历史对象。
     *
     * @return list<string>
     */
    public function historicalManagedObjectKeys(string $namespace): array
    {
        $retiredVariant = $this->retiredVariant($namespace);
        $retiredManaged = is_array($retiredVariant) ? ($retiredVariant['managed_objects'] ?? null) : null;
        if (!is_array($retiredManaged) || $retiredManaged === []) {
            throw new MigrationException("结构清单缺少 {$namespace} 的历史受管对象清单");
        }
        $keys = $this->managedObjectKeys($namespace);
        foreach ($retiredManaged as $key) {
            if (is_string($key) && !self::isControlObjectKey($key)) {
                $keys[] = $key;
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * 受管对象全集：用于发现「未来版本对象提前存在」与未登记的宿主对象。
     *
     * @return list<string>
     */
    public function managedObjectKeys(string $namespace): array
    {
        if ($this->document === null) {
            $entry = $this->namespaceIndex[$namespace] ?? null;
            if (!is_array($entry)) {
                return [];
            }
            $managed = $entry['managed_objects'];
            if (is_array($managed) && $managed !== []) {
                $keys = [];
                foreach ($managed as $key) {
                    if (is_string($key) && !self::isControlObjectKey($key)) {
                        $keys[] = $key;
                    }
                }

                return array_values(array_unique($keys));
            }
            $keys = [];
            if ($entry['versions_valid'] && $this->sourcePath !== null) {
                foreach ($entry['versions'] as $versionEntry) {
                    if (!is_array($versionEntry)
                        || !$versionEntry['has_objects']
                        || $versionEntry['objects_offset'] === null
                        || $versionEntry['objects_length'] === null) {
                        continue;
                    }
                    $rawObjects = SchemaStreamParser::readObjectsSlice(
                        $this->sourcePath,
                        $versionEntry['objects_offset'],
                        $versionEntry['objects_length'],
                    );
                    foreach (array_keys($rawObjects) as $key) {
                        if (is_string($key) && !self::isControlObjectKey($key)) {
                            $keys[] = $key;
                        }
                    }
                    foreach (self::indexKeysOf($rawObjects) as $key) {
                        $keys[] = $key;
                    }
                }
            }

            return array_values(array_unique($keys));
        }
        $namespaces = $this->document['namespaces'] ?? null;
        $entry = is_array($namespaces) ? ($namespaces[$namespace] ?? null) : null;
        if (!is_array($entry)) {
            return [];
        }
        $managed = $entry['managed_objects'] ?? null;
        if (is_array($managed) && $managed !== []) {
            $keys = [];
            foreach ($managed as $key) {
                if (is_string($key) && !self::isControlObjectKey($key)) {
                    $keys[] = $key;
                }
            }

            return array_values(array_unique($keys));
        }
        $keys = [];
        $versions = $entry['versions'] ?? null;
        if (is_array($versions)) {
            foreach ($versions as $versionEntry) {
                if (!is_array($versionEntry) || !isset($versionEntry['objects']) || !is_array($versionEntry['objects'])) {
                    continue;
                }
                foreach (array_keys($versionEntry['objects']) as $key) {
                    if (is_string($key) && !self::isControlObjectKey($key)) {
                        $keys[] = $key;
                    }
                }
                foreach (self::indexKeysOf($versionEntry['objects']) as $key) {
                    $keys[] = $key;
                }
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * 迁移语句可以触碰的对象全集：受管对象加上各版本表内索引。
     * 清单通常只登记表，索引键要从版本快照补出来。
     *
     * @return list<string>
     */
    public function ownedObjectKeys(string $namespace): array
    {
        $keys = $this->managedObjectKeys($namespace);
        if ($this->document === null) {
            $versions = $this->namespaceIndex[$namespace]['versions'] ?? [];
        } else {
            $namespaces = $this->document['namespaces'] ?? null;
            $entry = is_array($namespaces) ? ($namespaces[$namespace] ?? null) : null;
            $versions = is_array($entry) ? ($entry['versions'] ?? null) : null;
        }
        foreach (is_array($versions) ? array_keys($versions) : [] as $version) {
            foreach (self::indexKeysOf($this->expectedObjects($namespace, (string) $version)) as $key) {
                $keys[] = $key;
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * 表对象下嵌套的索引也占 index: 登记键；验包与执行前核验共用这一份口径。
     *
     * @param array<array-key, mixed> $objects
     * @return list<string>
     */
    public static function indexKeysOf(array $objects): array
    {
        $keys = [];
        foreach ($objects as $objectKey => $object) {
            if (!is_string($objectKey) || !str_starts_with($objectKey, 'table:') || !is_array($object)) {
                continue;
            }
            $schemaPart = substr($objectKey, strlen('table:'));
            $schemaDot = strrpos($schemaPart, '.');
            $objectSchema = $schemaDot === false ? $schemaPart : substr($schemaPart, 0, $schemaDot);
            $indexes = $object['indexes'] ?? null;
            if (!is_array($indexes)) {
                continue;
            }
            foreach (array_keys($indexes) as $indexName) {
                if (is_string($indexName) && preg_match('/^[a-z_][a-z0-9_]*$/', strtolower($indexName)) === 1) {
                    $keys[] = 'index:' . strtolower($objectSchema) . '.' . strtolower($indexName);
                }
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * 插件对象所有权登记：受管表/序列加上各审定版本快照里真实出现过的索引。
     * 索引随表嵌套探测，不落独立顶层键；这里按类型显式展开供 SQL 执行前核验。
     *
     * @return list<string>
     */
    public function ownershipObjectKeys(string $namespace): array
    {
        $keys = $this->managedObjectKeys($namespace);
        foreach ($this->versionObjectsSequence($namespace) as $objects) {
            foreach ($objects as $objectKey => $object) {
                if (!is_string($objectKey) || !str_starts_with($objectKey, 'table:') || !is_array($object)) {
                    continue;
                }
                $indexes = $object['indexes'] ?? null;
                if (!is_array($indexes)) {
                    continue;
                }
                $schemaPart = substr($objectKey, strlen('table:'));
                $dot = strrpos($schemaPart, '.');
                $schema = $dot === false ? $schemaPart : substr($schemaPart, 0, $dot);
                foreach (array_keys($indexes) as $indexName) {
                    if (is_string($indexName) && $indexName !== '') {
                        $keys[] = 'index:' . $schema . '.' . strtolower($indexName);
                    }
                }
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * 找出首次出现版本落在退役区间内的对象。 active 续编边界不能无条件要求这些
     * 历史对象存在：全新安装没有它们，接管库只保留已记账退役版本引入的部分。
     *
     * @param list<RetiredVersionRange> $retiredRanges
     * @return array<string, array{version: string, retired_end: string}> 对象键 => 首次出现版本与所属退役区间终点
     */
    public function retiredObjectIntroductions(string $namespace, array $retiredRanges): array
    {
        if ($retiredRanges === []) {
            return [];
        }
        $seen = [];
        $introductions = [];
        foreach ($this->versionObjectsSequence($namespace) as $version => $objects) {
            foreach (array_keys($objects) as $objectKey) {
                if (!is_string($objectKey) || isset($seen[$objectKey])) {
                    continue;
                }
                $seen[$objectKey] = true;
                foreach ($retiredRanges as $range) {
                    if ($range->containsVersion($version)) {
                        $introductions[$objectKey] = [
                            'version' => $version,
                            'retired_end' => str_pad((string) $range->to, 4, '0', STR_PAD_LEFT),
                        ];
                        break;
                    }
                }
            }
        }

        return $introductions;
    }

    /**
     * 按版本顺序逐个读取对象快照。文件模式只保留当前版本切片，避免为扫描索引把整份大清单读进内存。
     *
     * @return iterable<string, array<array-key, mixed>> 版本 => 对象快照
     */
    private function versionObjectsSequence(string $namespace): iterable
    {
        if ($this->document === null) {
            $entry = $this->namespaceIndex[$namespace] ?? null;
            if (!is_array($entry) || !$entry['versions_valid'] || $this->sourcePath === null) {
                return;
            }
            $versionNames = array_keys($entry['versions']);
            sort($versionNames, SORT_STRING);
            foreach ($versionNames as $version) {
                $versionEntry = $entry['versions'][$version] ?? null;
                if (!is_array($versionEntry)
                    || !$versionEntry['has_objects']
                    || $versionEntry['objects_offset'] === null
                    || $versionEntry['objects_length'] === null) {
                    continue;
                }
                yield $version => SchemaStreamParser::readObjectsSlice(
                    $this->sourcePath,
                    $versionEntry['objects_offset'],
                    $versionEntry['objects_length'],
                );
            }

            return;
        }

        $namespaces = $this->document['namespaces'] ?? null;
        $entry = is_array($namespaces) ? ($namespaces[$namespace] ?? null) : null;
        $versions = is_array($entry) ? ($entry['versions'] ?? null) : null;
        if (!is_array($versions)) {
            return;
        }
        $versionNames = [];
        foreach (array_keys($versions) as $version) {
            if (is_string($version) && preg_match('/^\d{4}$/', $version) === 1) {
                $versionNames[] = $version;
            }
        }
        sort($versionNames, SORT_STRING);
        foreach ($versionNames as $version) {
            $versionEntry = $versions[$version] ?? null;
            $objects = is_array($versionEntry) ? ($versionEntry['objects'] ?? null) : null;
            if (is_array($objects)) {
                yield $version => $objects;
            }
        }
    }

    /**
     * 递归比较规范化结构。数组保留语义顺序；对象路径精确到属性，返回值 code 恒为 4。
     *
     * @param array<string|int, mixed> $expected
     * @param array<string|int, mixed> $actual
     * @return list<array{path: string, code: int, expected: mixed, actual: mixed}>
     */
    public static function diff(array $expected, array $actual, string $basePath = ''): array
    {
        $differences = [];
        self::diffValue($expected, $actual, $basePath, $differences);

        return $differences;
    }

    /**
     * 以与导出器相同的规范化器读取当前库结构。该结果只在内存中比对，不写回清单。
     * PG 支持按目标 schema 探测（默认 public），禁止写死单一 schema。
     *
     * @return array<string, mixed>
     */
    public static function probeObjects(Connection $conn, MigrationDialect $dialect, ?string $schemaName = null): array
    {
        if ($dialect === MigrationDialect::Postgres) {
            $resolvedSchema = $schemaName ?? 'public';
            if (!MigrationTarget::isValidPgSchema($resolvedSchema)) {
                throw new MigrationException("PostgreSQL 结构探针 schema 非法：{$resolvedSchema}");
            }

            return self::probePostgres($conn, $resolvedSchema);
        }

        return self::probeMysql($conn);
    }

    /**
     * @param array<string, mixed> $document
     */
    public static function encodeCanonical(array $document): string
    {
        $normalized = self::canonicalize($document);
        $json = json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if (!is_string($json)) {
            throw new MigrationException('结构清单 JSON 编码失败');
        }

        return $json . "\n";
    }

    /**
     * 旧调用只保留显式受管键；控制表始终不参与业务结构契约比对。
     *
     * @param array<string, mixed> $objects
     * @param list<string> $managedKeys
     * @return array<string, mixed>
     */
    public static function filterManagedObjects(array $objects, array $managedKeys): array
    {
        $result = [];
        foreach ($managedKeys as $key) {
            if (array_key_exists($key, $objects) && !self::isControlObjectKey($key)) {
                $result[$key] = $objects[$key];
            }
        }

        return $result;
    }

    /**
     * 选出本次边界必须纳入比对的对象：
     * - 宿主范围：受管对象、未登记 sand_system_* 对象，以及通过外键指向受管对象的未登记对象；
     * - 插件范围：受管对象、归属本插件前缀的未登记对象，以及通过外键指向本插件受管对象的对象（绝不混入宿主 sand_system_* 表）。
     *
     * @param array<string, mixed> $objects
     * @param list<string> $managedKeys
     * @return array<string, mixed>
     */
    public static function filterRelevantObjects(
        array $objects,
        array $managedKeys,
        ?MigrationOwnershipScope $ownershipScope = null,
    ): array {
        $isPlugin = $ownershipScope !== null && $ownershipScope->isPlugin();
        $managed = [];
        foreach ($managedKeys as $key) {
            $managed[$key] = true;
        }
        $managedTables = [];
        foreach ($managedKeys as $key) {
            if (str_starts_with($key, 'table:')) {
                $managedTables[self::tableNameFromKey($key)] = true;
            }
        }
        $result = [];
        foreach ($objects as $key => $object) {
            if (self::isControlObjectKey($key)) {
                continue;
            }
            $include = isset($managed[$key]);
            if (!$include && str_starts_with($key, 'table:')) {
                $table = self::tableNameFromKey($key);
                if (!$isPlugin && preg_match('/^sand_system_[a-z0-9_]+$/', $table) === 1) {
                    $include = true;
                } elseif ($isPlugin && $ownershipScope->allowsTableName($table)) {
                    $include = true;
                }
                if (!$include && is_array($object) && isset($object['constraints']) && is_array($object['constraints'])) {
                    foreach ($object['constraints'] as $constraint) {
                        if (!is_array($constraint) || ($constraint['type'] ?? null) !== 'foreign_key') {
                            continue;
                        }
                        $referenced = $constraint['referenced_table'] ?? null;
                        if (is_string($referenced) && isset($managedTables[$referenced])) {
                            $include = true;
                            break;
                        }
                    }
                }
            }
            if (!$include && str_starts_with($key, 'sequence:')) {
                $owner = is_array($object) ? ($object['owned_by_table'] ?? null) : null;
                $include = is_string($owner) && isset($managedTables[$owner]);
            }
            if ($include) {
                $result[$key] = $object;
            }
        }

        return self::canonicalObjectMap($result);
    }

    /**
     * 生成文件步骤清单。每步记录顺序、类型与规范化语句摘要；历史 host/0007 的
     * MySQL UPDATE 与 0042 down 配套逆回填的 plugin UPDATE 是仅有的数据步骤，其它显式事务、动态 SQL、会话切换均拒绝。
     *
     * @param 'up'|'down' $direction
     * @return list<array{seq: int, kind: string, sha256: string}>
     */
    public static function stepsForSql(
        string $sql,
        string $version,
        string $direction,
        MigrationDialect $dialect,
        string $namespace = 'host',
        bool $allowPluginBackfill = false,
    ): array {
        $steps = [];
        foreach (SqlStatementSplitter::split($sql, $dialect) as $index => $statement) {
            $steps[] = [
                'seq' => $index + 1,
                'kind' => self::statementKind($statement, $version, $direction, $dialect, $namespace, $allowPluginBackfill),
                'sha256' => hash('sha256', self::normalizeStatementBytes($statement)),
            ];
        }

        return $steps;
    }

    /** @param 'up'|'down' $direction */
    private static function statementKind(
        string $statement,
        string $version,
        string $direction,
        MigrationDialect $dialect,
        string $namespace = 'host',
        bool $allowPluginBackfill = false,
    ): string {
        $normalized = SqlStatementSplitter::withoutLeadingComments($statement, $dialect);
        $upper = strtoupper(preg_replace('/\s+/', ' ', trim($normalized)) ?? trim($normalized));
        if (preg_match('/^(BEGIN|START\s+TRANSACTION|COMMIT|ROLLBACK|USE\s|SET\s+SESSION|LOAD\s|EXECUTE\s|DO\s|CALL\s)/', $upper) === 1) {
            throw new MigrationException('迁移 SQL 包含禁止的事务、会话切换或动态执行语句');
        }
        if (preg_match('/^CREATE\s+(UNLOGGED\s+)?TABLE\b/', $upper) === 1) {
            return 'create_table';
        }
        if (preg_match('/^ALTER\s+TABLE\b/', $upper) === 1) {
            return 'alter_table';
        }
        if (preg_match('/^CREATE\s+(UNIQUE\s+)?INDEX\b/', $upper) === 1) {
            return 'create_index';
        }
        if (preg_match('/^COMMENT\s+ON\s+(TABLE|COLUMN|INDEX)\b/', $upper) === 1) {
            return 'comment';
        }
        if (preg_match('/^DROP\s+TABLE\b/', $upper) === 1) {
            return 'drop_table';
        }
        if (preg_match('/^DROP\s+INDEX\b/', $upper) === 1) {
            return 'drop_index';
        }
        if ($namespace === 'host'
            && $dialect === MigrationDialect::Mysql
            && $version === '0007'
            && preg_match('/^UPDATE\s+sand_system_metric_sample\b/i', $normalized) === 1) {
            return $direction === 'up' ? 'data_update_up' : 'data_update_down';
        }
        if ($allowPluginBackfill
            && $direction === 'down'
            && $version === '0042'
            && preg_match('/^UPDATE\s+sand_system_plugin\b/i', $normalized) === 1) {
            return 'data_update_down';
        }

        throw new MigrationException('迁移 SQL 包含未编目或不支持的语句类型：' . substr($upper, 0, 48));
    }

    private static function normalizeStatementBytes(string $statement): string
    {
        return trim($statement);
    }

    /** @return array<string, mixed> */
    private static function probePostgres(Connection $conn, string $schemaName = 'public'): array
    {
        $objects = [];
        $tables = $conn->fetchAllAssociative(
            'SELECT n.nspname AS schema_name, c.relname AS table_name, c.relkind, c.relpersistence,'
            . " obj_description(c.oid, 'pg_class') AS table_comment"
            . ' FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace'
            . " WHERE n.nspname = :schema AND c.relkind IN ('r','p') ORDER BY c.relname",
            ['schema' => $schemaName],
        );
        foreach ($tables as $row) {
            $schema = self::text($row, 'schema_name');
            $table = self::text($row, 'table_name');
            $objects['table:' . $schema . '.' . $table] = [
                'type' => 'table',
                'relation_kind' => self::text($row, 'relkind'),
                'persistence' => self::text($row, 'relpersistence'),
                'comment' => self::nullableText($row, 'table_comment'),
                'columns' => [],
                'constraints' => [],
                'indexes' => [],
                'triggers' => [],
            ];
        }

        self::probePostgresColumns($conn, $objects, $schemaName);
        self::probePostgresConstraints($conn, $objects, $schemaName);
        self::probePostgresIndexes($conn, $objects, $schemaName);
        self::probePostgresTriggers($conn, $objects, $schemaName);
        self::probePostgresSequences($conn, $objects, $schemaName);

        return self::canonicalObjectMap($objects);
    }

    /** @param array<string, array{columns: array<string, mixed>, constraints: array<string, mixed>, indexes: array<string, mixed>, triggers: array<string, mixed>}> $objects */
    private static function probePostgresColumns(Connection $conn, array &$objects, string $schemaName = 'public'): void
    {
        $rows = $conn->fetchAllAssociative(
            'SELECT n.nspname AS schema_name, c.relname AS table_name, a.attname AS column_name,'
            . ' format_type(a.atttypid, a.atttypmod) AS formatted_type, a.attnotnull,'
            . ' a.attidentity, a.attgenerated, pg_get_expr(ad.adbin, ad.adrelid) AS column_default,'
            . ' coll.collname AS collation_name, col_description(c.oid, a.attnum) AS column_comment'
            . ' FROM pg_attribute a'
            . ' JOIN pg_class c ON c.oid = a.attrelid'
            . ' JOIN pg_namespace n ON n.oid = c.relnamespace'
            . ' JOIN pg_type t ON t.oid = a.atttypid'
            . ' LEFT JOIN pg_attrdef ad ON ad.adrelid = a.attrelid AND ad.adnum = a.attnum'
            . ' LEFT JOIN pg_collation coll ON coll.oid = a.attcollation'
            . ' WHERE n.nspname = :schema AND a.attnum > 0 AND NOT a.attisdropped'
            . ' ORDER BY c.relname, a.attnum',
            ['schema' => $schemaName],
        );
        foreach ($rows as $row) {
            $key = 'table:' . self::text($row, 'schema_name') . '.' . self::text($row, 'table_name');
            if (!isset($objects[$key])) {
                continue;
            }
            $default = self::nullableText($row, 'column_default');
            $objects[$key]['columns'][self::text($row, 'column_name')] = [
                'type' => self::normalizeExpression(self::text($row, 'formatted_type')),
                'nullable' => !self::truthy($row['attnotnull'] ?? null),
                'default' => $default === null ? null : self::normalizeExpression($default),
                'identity' => self::text($row, 'attidentity'),
                'generated' => self::text($row, 'attgenerated'),
                'collation' => self::nullableText($row, 'collation_name'),
                'comment' => self::nullableText($row, 'column_comment'),
            ];
        }
    }

    /** @param array<string, array{columns: array<string, mixed>, constraints: array<string, mixed>, indexes: array<string, mixed>, triggers: array<string, mixed>}> $objects */
    private static function probePostgresConstraints(Connection $conn, array &$objects, string $schemaName = 'public'): void
    {
        $rows = $conn->fetchAllAssociative(
            'SELECT n.nspname AS schema_name, c.relname AS table_name, con.conname, con.contype,'
            . ' pg_get_constraintdef(con.oid, true) AS definition, con.convalidated,'
            . ' con.condeferrable, con.condeferred,'
            . ' CASE WHEN con.confrelid = 0 THEN NULL ELSE con.confrelid::regclass::text END AS referenced_table'
            . ' FROM pg_constraint con'
            . ' JOIN pg_class c ON c.oid = con.conrelid'
            . ' JOIN pg_namespace n ON n.oid = c.relnamespace'
            . " WHERE n.nspname = :schema AND con.contype <> 'n' ORDER BY c.relname, con.conname",
            ['schema' => $schemaName],
        );
        foreach ($rows as $row) {
            $key = 'table:' . self::text($row, 'schema_name') . '.' . self::text($row, 'table_name');
            if (!isset($objects[$key])) {
                continue;
            }
            $type = match (self::text($row, 'contype')) {
                'p' => 'primary_key',
                'u' => 'unique',
                'f' => 'foreign_key',
                'c' => 'check',
                default => 'other',
            };
            $referenced = self::nullableText($row, 'referenced_table');
            $objects[$key]['constraints'][self::text($row, 'conname')] = [
                'type' => $type,
                'definition' => self::normalizeExpression(self::text($row, 'definition')),
                'validated' => self::truthy($row['convalidated'] ?? null),
                'deferrable' => self::truthy($row['condeferrable'] ?? null),
                'initially_deferred' => self::truthy($row['condeferred'] ?? null),
                'referenced_table' => $referenced === null ? null : self::stripSchemaName($referenced),
            ];
        }
    }

    /** @param array<string, array{columns: array<string, mixed>, constraints: array<string, mixed>, indexes: array<string, mixed>, triggers: array<string, mixed>}> $objects */
    private static function probePostgresIndexes(Connection $conn, array &$objects, string $schemaName = 'public'): void
    {
        $rows = $conn->fetchAllAssociative(
            'SELECT tn.nspname AS schema_name, t.relname AS table_name, i.relname AS index_name,'
            . ' am.amname AS method, ix.indisunique, ix.indisprimary, ix.indisvalid, ix.indisready,'
            . ' pg_get_indexdef(ix.indexrelid) AS definition,'
            . ' pg_get_expr(ix.indpred, ix.indrelid) AS predicate'
            . ' FROM pg_index ix'
            . ' JOIN pg_class i ON i.oid = ix.indexrelid'
            . ' JOIN pg_class t ON t.oid = ix.indrelid'
            . ' JOIN pg_namespace tn ON tn.oid = t.relnamespace'
            . ' JOIN pg_am am ON am.oid = i.relam'
            . ' WHERE tn.nspname = :schema ORDER BY t.relname, i.relname',
            ['schema' => $schemaName],
        );
        foreach ($rows as $row) {
            $key = 'table:' . self::text($row, 'schema_name') . '.' . self::text($row, 'table_name');
            if (!isset($objects[$key])) {
                continue;
            }
            $objects[$key]['indexes'][self::text($row, 'index_name')] = [
                'method' => self::text($row, 'method'),
                'unique' => self::truthy($row['indisunique'] ?? null),
                'primary' => self::truthy($row['indisprimary'] ?? null),
                'valid' => self::truthy($row['indisvalid'] ?? null),
                'ready' => self::truthy($row['indisready'] ?? null),
                'definition' => self::normalizeExpression(self::text($row, 'definition')),
                'predicate' => self::nullableText($row, 'predicate') === null
                    ? null
                    : self::normalizeExpression((string) self::nullableText($row, 'predicate')),
            ];
        }
    }

    /** @param array<string, array{columns: array<string, mixed>, constraints: array<string, mixed>, indexes: array<string, mixed>, triggers: array<string, mixed>}> $objects */
    private static function probePostgresTriggers(Connection $conn, array &$objects, string $schemaName = 'public'): void
    {
        $rows = $conn->fetchAllAssociative(
            'SELECT n.nspname AS schema_name, c.relname AS table_name, t.tgname,'
            . ' pg_get_triggerdef(t.oid, true) AS definition, t.tgenabled'
            . ' FROM pg_trigger t'
            . ' JOIN pg_class c ON c.oid = t.tgrelid'
            . ' JOIN pg_namespace n ON n.oid = c.relnamespace'
            . ' WHERE n.nspname = :schema AND NOT t.tgisinternal ORDER BY c.relname, t.tgname',
            ['schema' => $schemaName],
        );
        foreach ($rows as $row) {
            $key = 'table:' . self::text($row, 'schema_name') . '.' . self::text($row, 'table_name');
            if (!isset($objects[$key])) {
                continue;
            }
            $objects[$key]['triggers'][self::text($row, 'tgname')] = [
                'enabled' => self::text($row, 'tgenabled'),
                'definition' => self::normalizeExpression(self::text($row, 'definition')),
            ];
        }
    }

    /** @param array<string, mixed> $objects */
    private static function probePostgresSequences(Connection $conn, array &$objects, string $schemaName = 'public'): void
    {
        $rows = $conn->fetchAllAssociative(
            'SELECT n.nspname AS schema_name, c.relname AS sequence_name,'
            . ' s.seqstart, s.seqincrement, s.seqmin, s.seqmax, s.seqcache, s.seqcycle,'
            . ' owned.relname AS owned_by_table, ownedattr.attname AS owned_by_column'
            . ' FROM pg_class c'
            . ' JOIN pg_namespace n ON n.oid = c.relnamespace'
            . ' JOIN pg_sequence s ON s.seqrelid = c.oid'
            . " LEFT JOIN pg_depend dep ON dep.objid = c.oid AND dep.deptype IN ('a', 'i')"
            . ' LEFT JOIN pg_class owned ON owned.oid = dep.refobjid'
            . ' LEFT JOIN pg_attribute ownedattr ON ownedattr.attrelid = dep.refobjid AND ownedattr.attnum = dep.refobjsubid'
            . " WHERE n.nspname = :schema AND c.relkind = 'S' ORDER BY c.relname",
            ['schema' => $schemaName],
        );
        foreach ($rows as $row) {
            $objects['sequence:' . self::text($row, 'schema_name') . '.' . self::text($row, 'sequence_name')] = [
                'type' => 'sequence',
                'start' => self::integerString($row['seqstart'] ?? null),
                'increment' => self::integerString($row['seqincrement'] ?? null),
                'min' => self::integerString($row['seqmin'] ?? null),
                'max' => self::integerString($row['seqmax'] ?? null),
                'cache' => self::integerString($row['seqcache'] ?? null),
                'cycle' => self::truthy($row['seqcycle'] ?? null),
                'owned_by_table' => self::nullableText($row, 'owned_by_table'),
                'owned_by_column' => self::nullableText($row, 'owned_by_column'),
            ];
        }
    }

    /** @return array<string, mixed> */
    private static function probeMysql(Connection $conn): array
    {
        $objects = [];
        $tables = $conn->fetchAllAssociative(
            'SELECT table_name, engine, table_collation, table_comment'
            . ' FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = :type ORDER BY table_name',
            ['type' => 'BASE TABLE'],
        );
        $tables = self::lowerKeyRows($tables);
        foreach ($tables as $row) {
            $table = self::text($row, 'table_name');
            $objects['table:mysql.' . $table] = [
                'type' => 'table',
                'engine' => self::nullableText($row, 'engine'),
                'collation' => self::nullableText($row, 'table_collation'),
                'comment' => self::nullableText($row, 'table_comment'),
                'columns' => [],
                'constraints' => [],
                'indexes' => [],
                'triggers' => [],
            ];
        }

        self::probeMysqlColumns($conn, $objects);
        self::probeMysqlConstraints($conn, $objects);
        self::probeMysqlIndexes($conn, $objects);
        self::probeMysqlTriggers($conn, $objects);

        return self::canonicalObjectMap($objects);
    }

    /** @param array<string, array{columns: array<string, mixed>, constraints: array<string, mixed>, indexes: array<string, mixed>, triggers: array<string, mixed>}> $objects */
    private static function probeMysqlColumns(Connection $conn, array &$objects): void
    {
        $rows = $conn->fetchAllAssociative(
            'SELECT table_name, column_name, column_type, is_nullable, column_default, extra,'
            . ' collation_name, generation_expression, column_comment'
            . ' FROM information_schema.columns WHERE table_schema = DATABASE()'
            . ' ORDER BY table_name, ordinal_position'
        );
        $rows = self::lowerKeyRows($rows);
        foreach ($rows as $row) {
            $key = 'table:mysql.' . self::text($row, 'table_name');
            if (!isset($objects[$key])) {
                continue;
            }
            $objects[$key]['columns'][self::text($row, 'column_name')] = [
                'type' => strtolower(self::text($row, 'column_type')),
                'nullable' => self::text($row, 'is_nullable') === 'YES',
                'default' => self::scalarText($row['column_default'] ?? null),
                'extra' => strtolower(self::text($row, 'extra')),
                'collation' => self::nullableText($row, 'collation_name'),
                'generation' => self::scalarText($row['generation_expression'] ?? null),
                'comment' => self::nullableText($row, 'column_comment'),
            ];
        }
    }

    /** @param array<string, array{columns: array<string, mixed>, constraints: array<string, mixed>, indexes: array<string, mixed>, triggers: array<string, mixed>}> $objects */
    private static function probeMysqlConstraints(Connection $conn, array &$objects): void
    {
        $constraints = $conn->fetchAllAssociative(
            'SELECT constraint_name, table_name, constraint_type, enforced'
            . ' FROM information_schema.table_constraints WHERE table_schema = DATABASE()'
            . ' ORDER BY table_name, constraint_name'
        );
        $constraints = self::lowerKeyRows($constraints);
        foreach ($constraints as $row) {
            $tableKey = 'table:mysql.' . self::text($row, 'table_name');
            if (!isset($objects[$tableKey])) {
                continue;
            }
            $type = strtolower(self::text($row, 'constraint_type'));
            $type = match ($type) {
                'primary key' => 'primary_key',
                'foreign key' => 'foreign_key',
                default => $type,
            };
            $objects[$tableKey]['constraints'][self::text($row, 'constraint_name')] = [
                'type' => $type,
                'enforced' => self::text($row, 'enforced') === 'YES',
                'columns' => [],
                'referenced_table' => null,
                'referenced_columns' => [],
                'update_rule' => null,
                'delete_rule' => null,
                'check_clause' => null,
            ];
        }
        $keyRows = $conn->fetchAllAssociative(
            'SELECT constraint_name, table_name, column_name, ordinal_position,'
            . ' referenced_table_name, referenced_column_name'
            . ' FROM information_schema.key_column_usage WHERE table_schema = DATABASE()'
            . ' ORDER BY table_name, constraint_name, ordinal_position'
        );
        $keyRows = self::lowerKeyRows($keyRows);
        foreach ($keyRows as $row) {
            $tableKey = 'table:mysql.' . self::text($row, 'table_name');
            $name = self::text($row, 'constraint_name');
            if (!isset($objects[$tableKey]['constraints'][$name])) {
                continue;
            }
            $constraint = $objects[$tableKey]['constraints'][$name];
            if (!is_array($constraint)) {
                continue;
            }
            $columns = $constraint['columns'] ?? [];
            if (is_array($columns)) {
                $columns[] = self::text($row, 'column_name');
                $constraint['columns'] = $columns;
            }
            $referencedTable = self::nullableText($row, 'referenced_table_name');
            $referencedColumn = self::nullableText($row, 'referenced_column_name');
            if ($referencedTable !== null) {
                $constraint['referenced_table'] = $referencedTable;
            }
            if ($referencedColumn !== null) {
                $referencedColumns = $constraint['referenced_columns'] ?? [];
                if (is_array($referencedColumns)) {
                    $referencedColumns[] = $referencedColumn;
                    $constraint['referenced_columns'] = $referencedColumns;
                }
            }
            $objects[$tableKey]['constraints'][$name] = $constraint;
        }
        $references = $conn->fetchAllAssociative(
            'SELECT constraint_name, table_name, update_rule, delete_rule'
            . ' FROM information_schema.referential_constraints WHERE constraint_schema = DATABASE()'
        );
        $references = self::lowerKeyRows($references);
        foreach ($references as $row) {
            $tableKey = 'table:mysql.' . self::text($row, 'table_name');
            $name = self::text($row, 'constraint_name');
            if (!isset($objects[$tableKey]['constraints'][$name])) {
                continue;
            }
            $constraint = $objects[$tableKey]['constraints'][$name];
            if (!is_array($constraint)) {
                continue;
            }
            $constraint['update_rule'] = self::nullableText($row, 'update_rule');
            $constraint['delete_rule'] = self::nullableText($row, 'delete_rule');
            $objects[$tableKey]['constraints'][$name] = $constraint;
        }
        $checks = $conn->fetchAllAssociative(
            'SELECT cc.constraint_name, tc.table_name, cc.check_clause'
            . ' FROM information_schema.check_constraints cc'
            . ' JOIN information_schema.table_constraints tc'
            . '  ON tc.constraint_schema = cc.constraint_schema AND tc.constraint_name = cc.constraint_name'
            . ' WHERE cc.constraint_schema = DATABASE()'
        );
        $checks = self::lowerKeyRows($checks);
        foreach ($checks as $row) {
            $tableKey = 'table:mysql.' . self::text($row, 'table_name');
            $name = self::text($row, 'constraint_name');
            if (!isset($objects[$tableKey]['constraints'][$name])) {
                continue;
            }
            $constraint = $objects[$tableKey]['constraints'][$name];
            if (!is_array($constraint)) {
                continue;
            }
            $constraint['check_clause'] = self::normalizeExpression(self::text($row, 'check_clause'));
            $objects[$tableKey]['constraints'][$name] = $constraint;
        }
    }

    /** @param array<string, array{columns: array<string, mixed>, constraints: array<string, mixed>, indexes: array<string, mixed>, triggers: array<string, mixed>}> $objects */
    private static function probeMysqlIndexes(Connection $conn, array &$objects): void
    {
        $rows = $conn->fetchAllAssociative(
            'SELECT table_name, index_name, non_unique, seq_in_index, column_name, expression,'
            . ' collation, sub_part, index_type, is_visible'
            . ' FROM information_schema.statistics WHERE table_schema = DATABASE()'
            . ' ORDER BY table_name, index_name, seq_in_index'
        );
        $rows = self::lowerKeyRows($rows);
        foreach ($rows as $row) {
            $tableKey = 'table:mysql.' . self::text($row, 'table_name');
            if (!isset($objects[$tableKey])) {
                continue;
            }
            $name = self::text($row, 'index_name');
            if (!isset($objects[$tableKey]['indexes'][$name])) {
                $objects[$tableKey]['indexes'][$name] = [
                    'type' => strtolower(self::text($row, 'index_type')),
                    'unique' => !self::truthy($row['non_unique'] ?? null),
                    'visible' => self::text($row, 'is_visible') === 'YES',
                    'keys' => [],
                ];
            }
            $index = $objects[$tableKey]['indexes'][$name];
            if (!is_array($index)) {
                continue;
            }
            $keys = $index['keys'] ?? [];
            if (!is_array($keys)) {
                continue;
            }
            $keys[] = [
                'column' => self::nullableText($row, 'column_name'),
                'expression' => self::scalarText($row['expression'] ?? null),
                'direction' => self::nullableText($row, 'collation'),
                'prefix_length' => self::nullableIntString($row['sub_part'] ?? null),
            ];
            $index['keys'] = $keys;
            $objects[$tableKey]['indexes'][$name] = $index;
        }
    }

    /** @param array<string, array{columns: array<string, mixed>, constraints: array<string, mixed>, indexes: array<string, mixed>, triggers: array<string, mixed>}> $objects */
    private static function probeMysqlTriggers(Connection $conn, array &$objects): void
    {
        $rows = $conn->fetchAllAssociative(
            'SELECT trigger_name, event_object_table, action_timing, event_manipulation, action_statement'
            . ' FROM information_schema.triggers WHERE trigger_schema = DATABASE()'
            . ' ORDER BY event_object_table, trigger_name'
        );
        $rows = self::lowerKeyRows($rows);
        foreach ($rows as $row) {
            $tableKey = 'table:mysql.' . self::text($row, 'event_object_table');
            if (!isset($objects[$tableKey])) {
                continue;
            }
            $objects[$tableKey]['triggers'][self::text($row, 'trigger_name')] = [
                'timing' => self::text($row, 'action_timing'),
                'event' => self::text($row, 'event_manipulation'),
                'statement' => self::normalizeExpression(self::text($row, 'action_statement')),
            ];
        }
    }

    /**
     * @param array<string, mixed> $objects
     * @return array<string, mixed>
     */
    private static function canonicalObjectMap(array $objects): array
    {
        $normalized = self::canonicalize($objects);
        if (!is_array($normalized)) {
            throw new MigrationException('结构规范化结果不是对象');
        }
        $result = [];
        foreach ($normalized as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /** @param list<array{path: string, code: int, expected: mixed, actual: mixed}> $differences */
    private static function diffValue(mixed $expected, mixed $actual, string $path, array &$differences): void
    {
        if (!is_array($expected) || !is_array($actual)) {
            if ($expected !== $actual) {
                $differences[] = ['path' => $path, 'code' => 4, 'expected' => $expected, 'actual' => $actual];
            }

            return;
        }
        $isExpectedSequence = array_is_list($expected) && $expected !== [];
        $isObservedSequence = array_is_list($actual) && $actual !== [];
        if ($expected === [] && $actual !== []) {
            $isExpectedSequence = $isObservedSequence;
        }
        if ($actual === [] && $expected !== []) {
            $isObservedSequence = $isExpectedSequence;
        }
        if ($isExpectedSequence !== $isObservedSequence) {
            $differences[] = ['path' => $path, 'code' => 4, 'expected' => $expected, 'actual' => $actual];

            return;
        }
        if ($isExpectedSequence) {
            if (count($expected) !== count($actual)) {
                $differences[] = ['path' => $path, 'code' => 4, 'expected' => count($expected), 'actual' => count($actual)];
            }
            $count = min(count($expected), count($actual));
            for ($index = 0; $index < $count; ++$index) {
                self::diffValue($expected[$index], $actual[$index], $path . '/' . $index, $differences);
            }

            return;
        }
        $keys = array_keys($expected + $actual);
        usort($keys, static fn (string|int $left, string|int $right): int => strcmp((string) $left, (string) $right));
        foreach ($keys as $key) {
            if (!array_key_exists($key, $expected) || !array_key_exists($key, $actual)) {
                $differences[] = [
                    'path' => $path . '/' . self::escapePath((string) $key),
                    'code' => 4,
                    'expected' => $expected[$key] ?? null,
                    'actual' => $actual[$key] ?? null,
                ];
                continue;
            }
            self::diffValue(
                $expected[$key],
                $actual[$key],
                $path . '/' . self::escapePath((string) $key),
                $differences,
            );
        }
    }

    private static function escapePath(string $key): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $key);
    }

    private static function isControlObjectKey(string $key): bool
    {
        return preg_match(
            '/^(table|sequence):[^.]*\.' . preg_quote(MigrationLedger::TABLE, '/') . '(_id_seq)?$'
                . '|^(table|sequence):[^.]*\.' . preg_quote(MigrationJournal::TABLE, '/') . '$/',
            $key,
        ) === 1;
    }

    private static function tableNameFromKey(string $key): string
    {
        $pos = strrpos($key, '.');
        if ($pos === false) {
            return $key;
        }

        return substr($key, $pos + 1);
    }

    private static function stripSchemaName(string $relation): string
    {
        $pos = strrpos($relation, '.');
        if ($pos === false) {
            return $relation;
        }

        return substr($relation, $pos + 1);
    }

    /** @param array<string, mixed> $row */
    private static function text(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (!is_string($value) && !is_int($value)) {
            throw new MigrationException("结构探针 {$key} 读出非字符串值");
        }

        return (string) $value;
    }

    /** @param array<string, mixed> $row */
    private static function nullableText(array $row, string $key): ?string
    {
        return self::scalarText($row[$key] ?? null);
    }

    private static function scalarText(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_string($value)) {
            return $value === '' ? null : $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return null;
    }

    private static function integerString(mixed $value): string
    {
        if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/', $value) === 1)) {
            throw new MigrationException('结构探针整数字段读出非整数值');
        }

        return (string) $value;
    }

    private static function nullableIntString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/', $value) === 1)) {
            return null;
        }

        return (string) $value;
    }

    private static function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }


    /**
     * MySQL PDO 在部分平台把 information_schema 列名返回成大写；统一转小写，
     * PG 驱动的原生小写键不受影响。
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function lowerKeyRows(array $rows): array
    {
        $normalized = [];
        foreach ($rows as $row) {
            $item = [];
            foreach ($row as $key => $value) {
                $item[strtolower((string) $key)] = $value;
            }
            $normalized[] = $item;
        }

        return $normalized;
    }

    private static function normalizeExpression(string $expression): string
    {
        $expression = preg_replace('/\s+/', ' ', trim($expression)) ?? trim($expression);
        // PostgreSQL 对同一 CHECK 会按原始类型解析路径输出不同但等价的 varchar/text 强制转换；
        // 结构指纹按语义规范化掉这类字符串类型转换，避免 down 净结构被 deparsing 噪音误判。
        $expression = preg_replace('/::character varying(?:::text)?/i', '', $expression) ?? $expression;
        $expression = preg_replace('/::text(?:\[\])?/i', '', $expression) ?? $expression;
        $expression = preg_replace('/\(\s+/', '(', $expression) ?? $expression;

        return preg_replace('/\s+\)/', ')', $expression) ?? $expression;
    }

    /** @return mixed */
    private static function canonicalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        foreach ($value as $key => $item) {
            $value[$key] = self::canonicalize($item);
        }
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }
}
