<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace App\Mcp\Dev;

/** 只读结构与迁移探针：只解析仓内 SQL 文本，不连接数据库、不执行 SQL。 */
final class SchemaInspector
{
    public function __construct(private readonly string $repoRoot)
    {
    }

    /** @return array<string, mixed> */
    public function inspect(): array
    {
        $base = $this->repoRoot . '/server/plugin/sandadmin/database/migrations';

        return [
            'note' => '只读解析迁移文本与 schema-contract.json；不连接数据库、不执行 SQL。',
            'dialects' => [
                'postgres' => $this->inspectDirectory($base),
                'mysql' => $this->inspectDirectory($base . '/mysql'),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function inspectDirectory(string $directory): array
    {
        if (!is_dir($directory)) {
            return ['exists' => false];
        }
        $files = glob($directory . '/*.sql') ?: [];
        sort($files);
        $upFiles = [];
        $downFiles = [];
        foreach ($files as $file) {
            $base = basename($file);
            if (str_ends_with($base, '.down.sql')) {
                $downFiles[] = $base;
            } else {
                $upFiles[] = $base;
            }
        }
        $tables = [];
        $columnState = [];
        $steps = [];
        foreach ($upFiles as $file) {
            $content = file_get_contents($directory . '/' . $file);
            if (!is_string($content)) {
                continue;
            }
            $steps[$file] = [
                'create_table' => preg_match_all('/\bCREATE\s+(?:UNLOGGED\s+)?TABLE\b/i', $content),
                'alter_table' => preg_match_all('/\bALTER\s+TABLE\b/i', $content),
                'create_index' => preg_match_all('/\bCREATE\s+(?:UNIQUE\s+)?INDEX\b/i', $content),
            ];
            foreach ($this->extractCreateTables($content) as $table => $columns) {
                if (!isset($tables[$table])) {
                    $tables[$table] = [
                        'columns' => $columns,
                        'first_seen_in' => $file,
                    ];
                }
                if (!isset($columnState[$table])) {
                    $columnState[$table] = $columns;
                }
            }
            $columnState = $this->applyAlterTables($content, $columnState);
        }
        foreach ($tables as $table => $entry) {
            $entry['columns'] = $columnState[$table] ?? [];
            $tables[$table] = $entry;
        }
        ksort($tables);
        $upNames = array_map(
            static fn (string $file): string => preg_replace('/\.sql$/', '', $file) ?: $file,
            $upFiles,
        );
        $downNames = array_map(
            static fn (string $file): string => preg_replace('/\.down\.sql$/', '', $file) ?: $file,
            $downFiles,
        );
        $missingDown = array_values(array_diff($upNames, $downNames));
        sort($missingDown);

        return [
            'exists' => true,
            'directory' => $this->relative($directory),
            'migration_count' => count($upFiles),
            'migration_files' => $upFiles,
            'latest_migration' => $upFiles === [] ? null : end($upFiles),
            'missing_down_migrations' => $missingDown,
            'table_count' => count($tables),
            'tables' => $tables,
            'step_summary' => $steps,
            'schema_contract' => $this->schemaContractSummary($directory . '/schema-contract.json'),
        ];
    }

    /** @return array<string, list<string>> */
    private function extractCreateTables(string $sql): array
    {
        $tables = [];
        $cursor = 0;
        $pattern = '/\bCREATE\s+(?:UNLOGGED\s+)?TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?["`]?([A-Za-z0-9_.]+)["`]?\s*\(/i';
        while (preg_match($pattern, $sql, $match, PREG_OFFSET_CAPTURE, $cursor) === 1) {
            $found = $match[0][0];
            $foundAt = $match[0][1];
            $table = $match[1][0];
            $openAt = $foundAt + strlen($found) - 1;
            $section = $this->tableBody($sql, $openAt);
            if ($section !== null) {
                $tables[$table] = $this->extractColumns($section['body']);
                $cursor = $section['end'] + 1;
            } else {
                $cursor = $openAt + 1;
            }
        }

        return $tables;
    }

    /** @return array{body: string, end: int}|null */
    private function tableBody(string $sql, int $openAt): ?array
    {
        $depth = 0;
        $quote = null;
        $length = strlen($sql);
        for ($index = $openAt; $index < $length; $index++) {
            $char = $sql[$index];
            if ($quote !== null) {
                if ($char === $quote) {
                    if (($sql[$index + 1] ?? '') === $quote) {
                        $index++;
                    } else {
                        $quote = null;
                    }
                }
                continue;
            }
            if ($char === "'" || $char === '"' || $char === '`') {
                $quote = $char;
                continue;
            }
            if ($char === '(') {
                $depth++;
                continue;
            }
            if ($char !== ')') {
                continue;
            }
            $depth--;
            if ($depth === 0) {
                return ['body' => substr($sql, $openAt + 1, $index - $openAt - 1), 'end' => $index];
            }
        }

        return null;
    }

    /** @return list<string> */
    private function extractColumns(string $body): array
    {
        $withoutComments = preg_replace('/--[^\r\n]*/', '', $body);
        $clean = is_string($withoutComments) ? $withoutComments : $body;
        $columns = [];
        foreach ($this->splitDefinitions($clean) as $definition) {
            $definition = trim($definition, " \t\n\r,");
            $isIndexDefinition = preg_match(
                '/^(?:key|index)\s+(?:["`]?[A-Za-z0-9_]+["`]?\s+)?(?:using\s+[A-Za-z]+\s+)?\(/i',
                $definition,
            ) === 1;
            if (
                $definition === ''
                || $isIndexDefinition
                || preg_match('/^(constraint|primary|unique|foreign|check|exclude|fulltext|spatial)\b/i', $definition) === 1
            ) {
                continue;
            }
            if (preg_match('/^["`]?([A-Za-z0-9_]+)["`]?\s+/', $definition, $match) === 1) {
                $columns[] = $match[1];
            }
        }

        return array_values(array_unique($columns));
    }

    /** @return list<string> */
    private function splitDefinitions(string $body): array
    {
        $parts = [];
        $start = 0;
        $depth = 0;
        $quote = null;
        $length = strlen($body);
        for ($index = 0; $index < $length; $index++) {
            $char = $body[$index];
            if ($quote !== null) {
                if ($char === $quote) {
                    if (($body[$index + 1] ?? '') === $quote) {
                        $index++;
                    } else {
                        $quote = null;
                    }
                }
                continue;
            }
            if ($char === "'" || $char === '"' || $char === '`') {
                $quote = $char;
                continue;
            }
            if ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth--;
            } elseif ($char === ',' && $depth === 0) {
                $parts[] = trim(substr($body, $start, $index - $start));
                $start = $index + 1;
            }
        }
        $parts[] = trim(substr($body, $start));

        return array_values(array_filter($parts, static fn (string $part): bool => $part !== ''));
    }

    /**
     * @param array<string, list<string>> $tables
     *
     * @return array<string, list<string>>
     */
    private function applyAlterTables(string $sql, array $tables): array
    {
        $count = preg_match_all(
            '/\bALTER\s+TABLE\s+(?:IF\s+EXISTS\s+)?["`]?([A-Za-z0-9_.]+)["`]?\s+(.*?);/is',
            $sql,
            $statements,
            PREG_SET_ORDER,
        );
        if (!is_int($count) || $count < 1) {
            return $tables;
        }
        foreach ($statements as $statement) {
            $table = $statement[1];
            $body = $statement[2];
            if (!isset($tables[$table])) {
                continue;
            }
            $columns = $tables[$table];
            $operationCount = preg_match_all(
                '/\bADD\s+COLUMN\s+(?:IF\s+NOT\s+EXISTS\s+)?["`]?([A-Za-z0-9_]+)["`]?'
                . '|\bDROP\s+COLUMN\s+(?:IF\s+EXISTS\s+)?["`]?([A-Za-z0-9_]+)["`]?'
                . '|\bRENAME\s+COLUMN\s+["`]?([A-Za-z0-9_]+)["`]?\s+TO\s+["`]?([A-Za-z0-9_]+)["`]?/i',
                $body,
                $operations,
                PREG_SET_ORDER | PREG_OFFSET_CAPTURE,
            );
            if (!is_int($operationCount) || $operationCount < 1) {
                continue;
            }
            foreach ($operations as $operationIndex => $operation) {
                $fullMatch = $operation[0];
                $added = self::capturedName($operation, 1);
                $dropped = self::capturedName($operation, 2);
                $oldName = self::capturedName($operation, 3);
                $nextName = self::capturedName($operation, 4);
                if ($added !== '' && !in_array($added, $columns, true)) {
                    $insertAt = null;
                    $afterColumn = '';
                    $tailStart = $fullMatch[1] + strlen($fullMatch[0]);
                    $nextFullMatch = $operations[$operationIndex + 1][0] ?? null;
                    $tailEnd = is_array($nextFullMatch) ? $nextFullMatch[1] : strlen($body);
                    $tail = substr($body, $tailStart, max(0, $tailEnd - $tailStart));
                    if (preg_match('/\bAFTER\s+["`]?([A-Za-z0-9_]+)["`]?/i', $tail, $afterMatch) === 1) {
                        $afterColumn = $afterMatch[1];
                    }
                    if ($afterColumn !== '') {
                        $afterPosition = array_search($afterColumn, $columns, true);
                        if (is_int($afterPosition)) {
                            $insertAt = $afterPosition + 1;
                        }
                    }
                    if ($insertAt === null) {
                        $columns[] = $added;
                    } else {
                        array_splice($columns, $insertAt, 0, [$added]);
                    }
                } elseif ($dropped !== '') {
                    $columns = array_values(array_filter(
                        $columns,
                        static fn (string $column): bool => $column !== $dropped,
                    ));
                } elseif ($oldName !== '' && $nextName !== '') {
                    $position = array_search($oldName, $columns, true);
                    if (is_int($position)) {
                        $columns[$position] = $nextName;
                    }
                }
            }
            $tables[$table] = array_values(array_unique($columns));
        }

        return $tables;
    }

    /** @param array<int, mixed> $operation */
    private static function capturedName(array $operation, int $index): string
    {
        $part = $operation[$index] ?? null;
        if (!is_array($part) || !isset($part[0]) || !is_string($part[0])) {
            return '';
        }

        return $part[0];
    }

    /** @return array<string, mixed> */
    private function schemaContractSummary(string $file): array
    {
        if (!is_file($file)) {
            return ['exists' => false];
        }
        $size = filesize($file);
        if (is_int($size) && $size > 1_048_576) {
            return $this->streamSchemaContractSummary($file);
        }
        $content = file_get_contents($file);
        $decoded = is_string($content) ? json_decode($content, true) : null;
        if (!is_array($decoded)) {
            return ['exists' => false];
        }
        $namespaces = isset($decoded['namespaces']) && is_array($decoded['namespaces']) ? array_keys($decoded['namespaces']) : [];
        sort($namespaces);

        return [
            'exists' => true,
            'dialect' => is_string($decoded['dialect'] ?? null) ? $decoded['dialect'] : 'unknown',
            'format_version' => $decoded['format_version'] ?? null,
            'namespaces' => $namespaces,
        ];
    }

    /**
     * 大文件 schema-contract.json 流式摘要：仅提取顶层 dialect/format_version 与 namespaces 一级键，
     * 避免把数十 MB 的完整 JSON 树一次性解码进内存。
     *
     * @return array<string, mixed>
     */
    private function streamSchemaContractSummary(string $file): array
    {
        $handle = fopen($file, 'rb');
        if ($handle === false) {
            return ['exists' => false];
        }

        $dialect = 'unknown';
        $formatVersion = null;
        /** @var list<string> $namespaces */
        $namespaces = [];
        /** @var list<string> $stack */
        $stack = [];
        $started = false;
        $inString = false;
        $escaped = false;
        $capturingString = false;
        $stringBuf = '';
        $expectKey = false;
        $pendingKey = null;
        $pendingNamespaceKey = null;
        $topKey = null;
        $readingTopValue = false;
        $readingScalar = false;
        $scalarBuf = '';
        $inNamespacesObject = false;

        try {
            while (!feof($handle)) {
                $chunk = fread($handle, 65536);
                if (!is_string($chunk) || $chunk === '') {
                    break;
                }
                $len = strlen($chunk);
                $i = 0;
                while ($i < $len) {
                    if ($inString) {
                        if ($escaped) {
                            if ($capturingString) {
                                $stringBuf .= $chunk[$i];
                            }
                            $escaped = false;
                            $i++;
                            continue;
                        }
                        $span = strcspn($chunk, '"\\', $i);
                        if ($span > 0) {
                            if ($capturingString) {
                                $stringBuf .= substr($chunk, $i, $span);
                            }
                            $i += $span;
                            if ($i >= $len) {
                                break;
                            }
                        }
                        $ch = $chunk[$i];
                        $i++;
                        if ($ch === '\\') {
                            if ($capturingString) {
                                $stringBuf .= $ch;
                            }
                            $escaped = true;
                            continue;
                        }
                        $inString = false;
                        if ($capturingString) {
                            $decoded = json_decode('"' . $stringBuf . '"', true);
                            $decodedStr = is_string($decoded) ? $decoded : '';
                            $depth = count($stack);
                            if ($depth === 1 && $expectKey) {
                                $pendingKey = $decodedStr;
                            } elseif ($depth === 1 && $readingTopValue) {
                                if ($topKey === 'dialect') {
                                    $dialect = $decodedStr;
                                } elseif ($topKey === 'format_version') {
                                    $formatVersion = $decodedStr;
                                }
                                $readingTopValue = false;
                            } elseif ($depth === 2 && $inNamespacesObject && $expectKey) {
                                $pendingNamespaceKey = $decodedStr;
                            }
                            $stringBuf = '';
                            $capturingString = false;
                        }
                        continue;
                    }

                    $depth = count($stack);
                    if ($depth >= 3) {
                        $span = strcspn($chunk, '"{}[]', $i);
                        $i += $span;
                        if ($i >= $len) {
                            break;
                        }
                    }

                    $ch = $chunk[$i];
                    if ($readingScalar) {
                        if ($ch === ',' || $ch === '}' || $ch === ']' || $ch === ' ' || $ch === "\t" || $ch === "\r" || $ch === "\n") {
                            $formatVersion = json_decode($scalarBuf, true);
                            $scalarBuf = '';
                            $readingScalar = false;
                        } else {
                            $scalarBuf .= $ch;
                            $i++;
                            continue;
                        }
                    }

                    $i++;
                    if ($ch === ' ' || $ch === "\t" || $ch === "\r" || $ch === "\n") {
                        continue;
                    }

                    if (!$started) {
                        if ($ch !== '{') {
                            return ['exists' => false];
                        }
                        $started = true;
                        $stack[] = '{';
                        $expectKey = true;
                        continue;
                    }

                    if ($depth === 0) {
                        return ['exists' => false];
                    }

                    if ($ch === '"') {
                        $inString = true;
                        $escaped = false;
                        $stringBuf = '';
                        $capturingString = ($depth === 1 && ($expectKey || ($readingTopValue && ($topKey === 'dialect' || $topKey === 'format_version'))))
                            || ($depth === 2 && $inNamespacesObject && $expectKey);
                        continue;
                    }

                    if ($ch === ':') {
                        if ($depth === 1 && $expectKey && $pendingKey !== null) {
                            $topKey = $pendingKey;
                            $pendingKey = null;
                            $expectKey = false;
                            $readingTopValue = true;
                        } elseif ($depth === 2 && $inNamespacesObject && $expectKey && $pendingNamespaceKey !== null) {
                            $namespaces[] = $pendingNamespaceKey;
                            $pendingNamespaceKey = null;
                            $expectKey = false;
                        }
                        continue;
                    }

                    if ($ch === '{') {
                        if ($depth === 1 && $readingTopValue && $topKey === 'namespaces') {
                            $inNamespacesObject = true;
                            $readingTopValue = false;
                        } elseif ($depth === 1) {
                            $readingTopValue = false;
                        }
                        $stack[] = '{';
                        if (count($stack) === 2 && $inNamespacesObject) {
                            $expectKey = true;
                        }
                        continue;
                    }

                    if ($ch === '[') {
                        if ($depth === 1) {
                            $readingTopValue = false;
                        }
                        $stack[] = '[';
                        continue;
                    }

                    if ($ch === '}') {
                        if ($stack[$depth - 1] !== '{') {
                            return ['exists' => false];
                        }
                        if ($depth === 2 && $inNamespacesObject) {
                            $inNamespacesObject = false;
                        }
                        array_pop($stack);
                        continue;
                    }

                    if ($ch === ']') {
                        if ($stack[$depth - 1] !== '[') {
                            return ['exists' => false];
                        }
                        array_pop($stack);
                        continue;
                    }

                    if ($ch === ',') {
                        if ($depth === 1) {
                            $expectKey = true;
                            $topKey = null;
                            $readingTopValue = false;
                        } elseif ($depth === 2 && $inNamespacesObject) {
                            $expectKey = true;
                        }
                        continue;
                    }

                    if ($depth === 1 && $readingTopValue && $topKey === 'format_version') {
                        $readingScalar = true;
                        $scalarBuf = $ch;
                        $readingTopValue = false;
                    }
                }
            }
        } finally {
            fclose($handle);
        }

        if (!$started || $inString || $stack !== []) {
            return ['exists' => false];
        }

        $namespaces = array_values(array_unique($namespaces));
        sort($namespaces);

        return [
            'exists' => true,
            'dialect' => $dialect,
            'format_version' => $formatVersion,
            'namespaces' => $namespaces,
        ];
    }

    private function relative(string $path): string
    {
        $prefix = rtrim($this->repoRoot, '/') . '/';

        return str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path;
    }
}
