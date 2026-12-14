<?php

declare(strict_types=1);

namespace Sandadmin\PluginScaffold;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class PluginChecker
{
    /** @return list<string> */
    public function check(string $root): array
    {
        $root = rtrim($root, '/');
        if (!is_dir($root)) {
            return ['插件目录不存在：' . $root];
        }

        $problems = [];
        $this->checkManifest($root, $problems);
        $this->checkLicense($root, $problems);
        $this->checkLayout($root, $problems);
        $this->checkMigrations($root, $problems);
        $this->checkPhp($root, $problems);
        $this->checkFrontend($root, $problems);
        $this->checkForbidden($root, $problems);

        return $problems;
    }

    /** @param list<string> $problems */
    private function checkManifest(string $root, array &$problems): void
    {
        $pluginFile = $root . '/plugin.json';
        $manifestFile = $root . '/manifest.json';
        foreach ([$pluginFile, $manifestFile] as $file) {
            if (!is_file($file)) {
                $problems[] = '缺少清单：' . basename($file);
            }
        }
        if (!is_file($pluginFile) || !is_file($manifestFile)) {
            return;
        }
        $pluginText = file_get_contents($pluginFile);
        $manifestText = file_get_contents($manifestFile);
        if ($pluginText !== $manifestText) {
            $problems[] = 'plugin.json 与 manifest.json 内容不一致';
        }
        $manifest = json_decode(is_string($manifestText) ? $manifestText : '', true);
        if (!is_array($manifest)) {
            $problems[] = 'manifest.json 不是合法 JSON';
            return;
        }
        foreach (['app', 'version', 'kernel_api_min', 'kernel_api_max'] as $field) {
            if (!isset($manifest[$field]) || !is_string($manifest[$field])) {
                $problems[] = 'manifest 缺少字符串字段：' . $field;
            }
        }
        if (($manifest['license'] ?? null) !== 'MIT') {
            $problems[] = 'manifest.license 必须是 MIT';
        }
        $decodedManifest = json_decode(is_string($manifestText) ? $manifestText : '');
        $databases = $decodedManifest instanceof \stdClass ? ($decodedManifest->databases ?? null) : null;
        if (!is_array($databases) || !in_array('pgsql', $databases, true) || !in_array('mysql', $databases, true)) {
            $problems[] = 'manifest.databases 必须同时声明 pgsql 与 mysql';
        }
    }

    /** @param list<string> $problems */
    private function checkLicense(string $root, array &$problems): void
    {
        $file = $root . '/LICENSE';
        if (!is_file($file)) {
            $problems[] = '缺少 MIT LICENSE';
            return;
        }
        $text = file_get_contents($file);
        if (!is_string($text) || !str_contains($text, 'MIT License') || !str_contains($text, 'Permission is hereby granted')) {
            $problems[] = 'LICENSE 不是 MIT 许可证文本';
        }
    }

    /** @param list<string> $problems */
    private function checkLayout(string $root, array &$problems): void
    {
        foreach (['server/src', 'server/tests', 'web', 'migrations', 'contract/openapi.yaml'] as $path) {
            if (!file_exists($root . '/' . $path)) {
                $problems[] = '缺少标准骨架：' . $path;
            }
        }
        $phpFiles = $this->files($root . '/server/src', 'php');
        $roles = ['Controller' => false, 'Service' => false, 'Repository' => false];
        foreach ($phpFiles as $file) {
            foreach (array_keys($roles) as $role) {
                if (str_contains($file, '/' . $role . '/')) {
                    $roles[$role] = true;
                }
            }
        }
        foreach ($roles as $role => $found) {
            if (!$found) {
                $problems[] = 'server/src 缺少 ' . $role . ' 骨架';
            }
        }
    }

    /** @param list<string> $problems */
    private function checkMigrations(string $root, array &$problems): void
    {
        $pg = $this->migrationSet($root . '/migrations');
        $mysql = $this->migrationSet($root . '/migrations/mysql');
        if ($pg === []) {
            $problems[] = '缺少 PostgreSQL 迁移';
        }
        if ($mysql === []) {
            $problems[] = '缺少 MySQL 迁移';
        }
        foreach ([['PostgreSQL', $pg], ['MySQL', $mysql]] as $pair) {
            [$label, $set] = $pair;
            foreach ($set as $name => $file) {
                if (str_ends_with($name, '.down.sql')) {
                    $up = substr($file, 0, -9) . '.sql';
                    if (!is_file($up)) {
                        $problems[] = $label . ' 回退迁移缺少成对 up：' . $name;
                    }
                    continue;
                }
                $down = substr($file, 0, -4) . '.down.sql';
                if (!is_file($down)) {
                    $problems[] = $label . ' 迁移缺少成对 down：' . $name;
                }
                $this->checkMigrationSql($file, $label, $problems);
            }
        }
        $pgNames = array_values(array_filter(array_keys($pg), static fn (string $name): bool => !str_ends_with($name, '.down.sql')));
        $mysqlNames = array_values(array_filter(array_keys($mysql), static fn (string $name): bool => !str_ends_with($name, '.down.sql')));
        sort($pgNames, SORT_STRING);
        sort($mysqlNames, SORT_STRING);
        if ($pgNames !== [] && $mysqlNames !== [] && $pgNames !== $mysqlNames) {
            $problems[] = 'PostgreSQL 与 MySQL 迁移文件序列不一致';
        }
        $sequenceResult = $this->manifestMigrationSequence($root);
        foreach ($sequenceResult['problems'] as $problem) {
            $problems[] = $problem;
        }
        $sequence = $sequenceResult['sequence'];
        if ($sequence !== null) {
            $declared = array_map(static fn (string $name): string => $name . '.sql', $sequence);
            if ($pgNames !== $declared) {
                $problems[] = 'manifest.migrations.sequence 与 PostgreSQL 迁移文件不一致';
            }
            if ($mysqlNames !== $declared) {
                $problems[] = 'manifest.migrations.sequence 与 MySQL 迁移文件不一致';
            }
        }
    }

    /** @return array{sequence: ?list<string>, problems: list<string>} */
    private function manifestMigrationSequence(string $root): array
    {
        $text = file_get_contents($root . '/manifest.json');
        $manifest = json_decode(is_string($text) ? $text : '');
        if (!$manifest instanceof \stdClass) {
            return ['sequence' => null, 'problems' => []];
        }
        $migrations = $manifest->migrations ?? null;
        if (!$migrations instanceof \stdClass || ($migrations->path ?? null) !== 'migrations') {
            return ['sequence' => null, 'problems' => ['manifest.migrations.path 必须是 migrations']];
        }
        $sequence = $migrations->sequence ?? null;
        if (!is_array($sequence) || $sequence === []) {
            return ['sequence' => null, 'problems' => ['manifest.migrations.sequence 必须是非空 JSON 数组']];
        }
        $names = [];
        foreach ($sequence as $name) {
            if (!is_string($name) || preg_match('/^\d{4}_[a-z0-9_]+$/', $name) !== 1) {
                return ['sequence' => null, 'problems' => ['manifest.migrations.sequence 含非法迁移名']];
            }
            $names[] = $name;
        }
        if (count(array_unique($names)) !== count($names)) {
            return ['sequence' => null, 'problems' => ['manifest.migrations.sequence 含重复迁移名']];
        }

        return ['sequence' => $names, 'problems' => []];
    }

    /** @return array<string, string> */
    private function migrationSet(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $set = [];
        foreach (glob($dir . '/*.sql') ?: [] as $file) {
            $set[basename($file)] = $file;
        }
        ksort($set, SORT_STRING);

        return $set;
    }

    /** @param list<string> $problems */
    private function checkMigrationSql(string $file, string $label, array &$problems): void
    {
        $sql = file_get_contents($file);
        if (!is_string($sql)) {
            $problems[] = $label . ' 迁移无法读取：' . basename($file);
            return;
        }
        $scanSql = $this->stripSqlLiterals($sql, $label === 'MySQL');
        if (preg_match('/\bCREATE\s+(?:UNLOGGED\s+)?TABLE\b/i', $scanSql) === 1) {
            if (!preg_match('/\bid\s+bigint\b/i', $sql)) {
                $problems[] = $label . ' 迁移缺少雪花 bigint 主键列：' . basename($file);
            }
            if (!preg_match('/\borg_id\s+bigint\b/i', $sql)) {
                $problems[] = $label . ' 迁移缺少 bigint org_id：' . basename($file);
            }
            if (!preg_match('/(ix_[a-z0-9_]+_org_id|KEY\s+ix_[a-z0-9_]+_org_id)/i', $sql)) {
                $problems[] = $label . ' 迁移缺少 org_id 索引：' . basename($file);
            }
            foreach (['create_time', 'update_time', 'delete_time'] as $field) {
                if (!str_contains($sql, $field)) {
                    $problems[] = $label . ' 迁移缺少审计字段 ' . $field . '：' . basename($file);
                }
            }
        }
        if (stripos($scanSql, 'sand_system_') !== false) {
            $problems[] = $label . ' 迁移含禁止内容 sand_system_：' . basename($file);
        }
        foreach ([
            'GRANT' => '/(?:^|;)\s*GRANT\b/i',
            'CREATE FUNCTION' => '/(?:^|;)\s*CREATE\s+(?:OR\s+REPLACE\s+|DEFINER\s*=\s*\S+\s+)?FUNCTION\b/i',
            'COPY ... PROGRAM' => '/(?:^|;)\s*COPY\b[^;]*\bPROGRAM\b/is',
            'LOAD DATA' => '/(?:^|;)\s*LOAD\s+DATA\b/i',
        ] as $needle => $pattern) {
            if (preg_match($pattern, $scanSql) === 1) {
                $problems[] = $label . ' 迁移含禁止内容 ' . $needle . '：' . basename($file);
            }
        }
    }

    private function stripSqlLiterals(string $sql, bool $isMysql): string
    {
        $result = '';
        $length = strlen($sql);
        $index = 0;
        while ($index < $length) {
            $char = $sql[$index];
            if ($char === "'" || ($isMysql && $char === '"')) {
                $quote = $char;
                $hasBackslashEscape = $isMysql || ($quote === "'" && $index > 0 && in_array($sql[$index - 1], ['E', 'e'], true));
                $result .= ' ';
                $index++;
                while ($index < $length) {
                    if ($hasBackslashEscape && $sql[$index] === '\\') {
                        $index += 2;
                        continue;
                    }
                    if ($sql[$index] !== $quote) {
                        $index++;
                        continue;
                    }
                    if ($index + 1 < $length && $sql[$index + 1] === $quote) {
                        $index += 2;
                        continue;
                    }
                    $index++;
                    break;
                }
                continue;
            }
            if ($char === '$') {
                $tagEnd = $index + 1;
                while ($tagEnd < $length && preg_match('/[A-Za-z0-9_]/', $sql[$tagEnd]) === 1) {
                    $tagEnd++;
                }
                if ($tagEnd < $length && $sql[$tagEnd] === '$') {
                    $tag = substr($sql, $index, $tagEnd - $index + 1);
                    $close = strpos($sql, $tag, $tagEnd + 1);
                    $result .= ' ';
                    $index = $close === false ? $length : $close + strlen($tag);
                    continue;
                }
            }
            if ($char === '-' && ($sql[$index + 1] ?? '') === '-') {
                $index += 2;
                while ($index < $length && $sql[$index] !== "\n" && $sql[$index] !== "\r") {
                    $index++;
                }
                continue;
            }
            if ($isMysql && $char === '#') {
                $index++;
                while ($index < $length && $sql[$index] !== "\n" && $sql[$index] !== "\r") {
                    $index++;
                }
                continue;
            }
            if ($char === '/' && ($sql[$index + 1] ?? '') === '*') {
                $result .= ' ';
                $index += 2;
                $depth = 1;
                while ($index < $length && $depth > 0) {
                    if (substr($sql, $index, 2) === '/*') {
                        $depth++;
                        $index += 2;
                        continue;
                    }
                    if (substr($sql, $index, 2) === '*/') {
                        $depth--;
                        $index += 2;
                        continue;
                    }
                    $index++;
                }
                continue;
            }
            $result .= $char;
            $index++;
        }

        return $result;
    }

    /** @param list<string> $problems */
    private function checkPhp(string $root, array &$problems): void
    {
        foreach ($this->files($root, 'php') as $file) {
            $text = file_get_contents($file);
            if (!is_string($text)) {
                continue;
            }
            $head = implode("\n", array_slice(explode("\n", $text), 0, 10));
            if (!str_contains($head, 'declare(strict_types=1)')) {
                $problems[] = 'PHP 文件缺少 declare(strict_types=1)：' . $this->relative($root, $file);
            }
        }
    }

    /** @param list<string> $problems */
    private function checkFrontend(string $root, array &$problems): void
    {
        $index = $root . '/web/index.tsx';
        if (!is_file($index)) {
            $problems[] = '缺少 Semi Design 插件入口 web/index.tsx';
            return;
        }
        $text = file_get_contents($index);
        if (!is_string($text) || !str_contains($text, 'PluginModule')) {
            $problems[] = 'web/index.tsx 未按 PluginModule 挂载';
        }
        $foundSemi = false;
        foreach (array_merge($this->files($root . '/web', 'ts'), $this->files($root . '/web', 'tsx')) as $file) {
            $code = file_get_contents($file);
            if (is_string($code) && str_contains($code, '@douyinfe/semi-ui')) {
                $foundSemi = true;
                break;
            }
        }
        if (!$foundSemi) {
            $problems[] = '前端骨架未使用 Semi Design';
        }
    }

    /** @param list<string> $problems */
    private function checkForbidden(string $root, array &$problems): void
    {
        foreach (['install.sql', 'update.sql', 'uninstall.sql'] as $name) {
            if (file_exists($root . '/' . $name)) {
                $problems[] = '插件包禁止携带：' . $name;
            }
        }
        foreach ($this->allFiles($root) as $file) {
            if ($this->isBinary($file)) {
                continue;
            }
            if (str_ends_with($file, '.md')) {
                continue;
            }
            $text = file_get_contents($file);
            if (!is_string($text)) {
                continue;
            }
            foreach (['sand-package', 'CheckLogin', 'CheckAuth'] as $needle) {
                if (str_contains($text, $needle)) {
                    $problems[] = '存在已下线或禁止引用 ' . $needle . '：' . $this->relative($root, $file);
                }
            }
        }
    }

    /** @return list<string> */
    private function files(string $root, string $extension): array
    {
        if (!is_dir($root)) {
            return [];
        }
        $files = [];
        foreach ($this->allFiles($root) as $file) {
            if (str_ends_with($file, '.' . $extension)) {
                $files[] = $file;
            }
        }

        return $files;
    }

    /** @return list<string> */
    private function allFiles(string $root): array
    {
        if (!is_dir($root)) {
            return [];
        }
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo || !$file->isFile()) {
                continue;
            }
            $path = $file->getPathname();
            if (str_contains($path, '/vendor/') || str_contains($path, '/node_modules/') || str_contains($path, '/.git/')) {
                continue;
            }
            $files[] = $path;
        }
        sort($files, SORT_STRING);

        return $files;
    }

    private function isBinary(string $file): bool
    {
        $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));

        return in_array($extension, ['png', 'jpg', 'jpeg', 'gif', 'ico', 'zip', 'pdf'], true);
    }

    private function relative(string $root, string $file): string
    {
        return str_starts_with($file, $root . '/') ? substr($file, strlen($root) + 1) : $file;
    }
}
