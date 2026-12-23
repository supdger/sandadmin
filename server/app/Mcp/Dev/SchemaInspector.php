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
        $steps = [];
        foreach ($upFiles as $file) {
            $content = file_get_contents($directory . '/' . $file);
            if (!is_string($content)) {
                continue;
            }
            $steps[$file] = [
                'create_table' => preg_match_all('/\bCREATE\s+TABLE\b/i', $content),
                'alter_table' => preg_match_all('/\bALTER\s+TABLE\b/i', $content),
                'create_index' => preg_match_all('/\bCREATE\s+(?:UNIQUE\s+)?INDEX\b/i', $content),
            ];
            foreach ($this->extractTables($content) as $table => $columns) {
                $tables[$table] = [
                    'columns' => $columns,
                    'first_seen_in' => $file,
                ];
            }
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
    private function extractTables(string $sql): array
    {
        $tables = [];
        $count = preg_match_all(
            '/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?["`]?([A-Za-z0-9_.]+)["`]?\s*\((.*?)\)\s*;/is',
            $sql,
            $matches,
            PREG_SET_ORDER,
        );
        if (!is_int($count) || $count < 1) {
            return [];
        }
        foreach ($matches as $match) {
            $columns = [];
            foreach (preg_split('/\r?\n/', $match[2]) ?: [] as $line) {
                $line = trim($line, " \t,");
                if ($line === '' || preg_match('/^(constraint|primary|unique|foreign|check|exclude)\b/i', $line) === 1) {
                    continue;
                }
                if (preg_match('/^["`]?([A-Za-z0-9_]+)["`]?\s+/', $line, $columnMatch) === 1) {
                    $columns[] = $columnMatch[1];
                }
            }
            $tables[$match[1]] = array_values(array_unique($columns));
        }

        return $tables;
    }

    /** @return array<string, mixed> */
    private function schemaContractSummary(string $file): array
    {
        $content = is_file($file) ? file_get_contents($file) : false;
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

    private function relative(string $path): string
    {
        $prefix = rtrim($this->repoRoot, '/') . '/';

        return str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path;
    }
}
