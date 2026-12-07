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
 */
final class MigrationSchema
{
    /** @param array<string, mixed> $document */
    private function __construct(
        private readonly array $document,
        private readonly string $rawBytes,
    ) {
    }

    public static function fromFile(string $path, MigrationDialect $dialect): self
    {
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new MigrationException("结构清单不可读：{$path}");
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new MigrationException("结构清单不是合法 JSON：{$path}");
        }
        if (($decoded['format_version'] ?? null) !== 1
            || ($decoded['dialect'] ?? null) !== $dialect->value
            || !isset($decoded['namespaces']) || !is_array($decoded['namespaces'])) {
            throw new MigrationException('结构清单格式、方言或命名空间根键不符合 format_version=1');
        }

        $document = [];
        foreach ($decoded as $key => $value) {
            if (!is_string($key)) {
                throw new MigrationException('结构清单根键必须是字符串');
            }
            $document[$key] = $value;
        }

        return new self($document, $raw);
    }

    /** @param array<string, mixed> $document */
    public static function fromDocument(array $document): self
    {
        return new self($document, self::encodeCanonical($document));
    }

    public function manifestHash(): string
    {
        return hash('sha256', $this->rawBytes);
    }

    /** @return array<string, mixed> */
    public function document(): array
    {
        return $this->document;
    }

    /**
     * 校验目录文件与清单摘要、覆盖版本及逐项审定标记。
     *
     * @return list<string> 问题清单；空数组表示可作为执行依据
     */
    public function catalogProblems(MigrationCatalog $catalog): array
    {
        $problems = [];
        $namespaces = $this->document['namespaces'] ?? null;
        if (!is_array($namespaces)) {
            return ['结构清单 namespaces 不是对象'];
        }
        foreach ($catalog->all() as $file) {
            $namespace = $namespaces[$file->namespace] ?? null;
            if (!is_array($namespace)) {
                $problems[] = "结构清单缺少命名空间 {$file->namespace}";
                continue;
            }
            $versions = $namespace['versions'] ?? null;
            if (!is_array($versions) || !isset($versions[$file->version]) || !is_array($versions[$file->version])) {
                $problems[] = "结构清单缺少 {$file->namespace}/{$file->version} 的期望结构";
            } elseif (($versions[$file->version]['complete'] ?? false) !== true) {
                $problems[] = "结构清单 {$file->namespace}/{$file->version} 未经参考库审定";
            }
            $files = $namespace['files'] ?? null;
            $entry = is_array($files) ? ($files[$file->version] ?? null) : null;
            if (!is_array($entry)) {
                $problems[] = "结构清单缺少 {$file->namespace}/{$file->version} 的文件摘要";
                continue;
            }
            $up = $entry['up'] ?? null;
            if (!is_array($up)
                || ($up['name'] ?? null) !== $file->name
                || ($up['sha256'] ?? null) !== $file->checksum) {
                $problems[] = "结构清单 {$file->namespace}/{$file->version} 的 up 文件摘要不符";
            }
            $down = $entry['down'] ?? null;
            if ($file->hasDown()) {
                if (!is_array($down)
                    || ($down['name'] ?? null) !== $file->downName
                    || ($down['sha256'] ?? null) !== $file->downChecksum()) {
                    $problems[] = "结构清单 {$file->namespace}/{$file->version} 的 down 文件摘要不符";
                }
            } elseif ($down !== null) {
                $problems[] = "结构清单 {$file->namespace}/{$file->version} 登记了不存在的 down 文件";
            }
        }

        return $problems;
    }

    /**
     * @return array<string, mixed> 对象路径 => 规范化对象
     */
    public function expectedObjects(string $namespace, string $version): array
    {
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
            if (is_string($key)) {
                $objects[$key] = $object;
            }
        }

        return $objects;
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
     *
     * @return array<string, mixed>
     */
    public static function probeObjects(Connection $conn, MigrationDialect $dialect): array
    {
        return $dialect === MigrationDialect::Postgres
            ? self::probePostgres($conn)
            : self::probeMysql($conn);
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
     * @param array<string, mixed> $objects
     * @param list<string> $managedKeys
     * @return array<string, mixed>
     */
    public static function filterManagedObjects(array $objects, array $managedKeys): array
    {
        $result = [];
        foreach ($managedKeys as $key) {
            if (array_key_exists($key, $objects)) {
                $result[$key] = $objects[$key];
            }
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private static function probePostgres(Connection $conn): array
    {
        $objects = [];
        $tables = $conn->fetchAllAssociative(
            "SELECT table_schema, table_name FROM information_schema.tables"
            . " WHERE table_schema = 'public' AND table_type = 'BASE TABLE' ORDER BY table_name"
        );
        foreach ($tables as $row) {
            $schema = self::text($row, 'table_schema');
            $table = self::text($row, 'table_name');
            $objects['table:' . $schema . '.' . $table] = [
                'type' => 'table',
                'columns' => [],
                'constraints' => [],
                'indexes' => [],
                'triggers' => [],
            ];
        }
        $rows = $conn->fetchAllAssociative(
            "SELECT table_schema, table_name, column_name, data_type, is_nullable, column_default"
            . " FROM information_schema.columns WHERE table_schema = 'public' ORDER BY table_name, ordinal_position"
        );
        foreach ($rows as $row) {
            $key = 'table:' . self::text($row, 'table_schema') . '.' . self::text($row, 'table_name');
            if (!isset($objects[$key])) {
                continue;
            }
            $objects[$key]['columns'][self::text($row, 'column_name')] = [
                'type' => self::normalizeExpression(self::text($row, 'data_type')),
                'nullable' => self::text($row, 'is_nullable') === 'YES',
                'default' => self::nullableText($row, 'column_default'),
            ];
        }

        return self::canonicalObjectMap($objects);
    }

    /** @return array<string, mixed> */
    private static function probeMysql(Connection $conn): array
    {
        $objects = [];
        $tables = $conn->fetchAllAssociative(
            'SELECT table_schema, table_name, engine, table_collation, table_comment'
            . ' FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = :type ORDER BY table_name',
            ['type' => 'BASE TABLE'],
        );
        foreach ($tables as $row) {
            $schema = self::text($row, 'table_schema');
            $table = self::text($row, 'table_name');
            $objects['table:' . $schema . '.' . $table] = [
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
        $rows = $conn->fetchAllAssociative(
            'SELECT table_schema, table_name, column_name, column_type, is_nullable, column_default, extra'
            . ' FROM information_schema.columns WHERE table_schema = DATABASE() ORDER BY table_name, ordinal_position'
        );
        foreach ($rows as $row) {
            $key = 'table:' . self::text($row, 'table_schema') . '.' . self::text($row, 'table_name');
            if (!isset($objects[$key])) {
                continue;
            }
            $objects[$key]['columns'][self::text($row, 'column_name')] = [
                'type' => strtolower(self::text($row, 'column_type')),
                'nullable' => self::text($row, 'is_nullable') === 'YES',
                'default' => $row['column_default'] ?? null,
                'extra' => strtolower(self::text($row, 'extra')),
            ];
        }

        return self::canonicalObjectMap($objects);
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
        $isExpectedSequence = array_is_list($expected);
        $isObservedSequence = array_is_list($actual);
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

    /** @param array<string, mixed> $row */
    private static function text(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (!is_string($value)) {
            throw new MigrationException("结构探针 {$key} 读出非字符串值");
        }

        return $value;
    }

    /** @param array<string, mixed> $row */
    private static function nullableText(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new MigrationException("结构探针 {$key} 读出非字符串值");
        }

        return $value;
    }


    private static function normalizeExpression(string $expression): string
    {
        $expression = preg_replace('/\s+/', ' ', trim($expression)) ?? trim($expression);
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
