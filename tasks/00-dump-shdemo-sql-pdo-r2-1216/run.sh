#!/usr/bin/env bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:/usr/sbin:/sbin:$PATH"

ENV_FILE="/Users/code/htdocs/shenghai/sh-demo/sandadmin/server/.env"
DUMP_FILE="/Users/code/htdocs/shenghai/sh-demo/demo-db-backup-20261216.sql"
PHP_BIN=$(command -v php || echo "/opt/homebrew/bin/php")

cat <<'PHP' > dump.php
<?php
$envFile = $argv[1];
$dumpFile = $argv[2];

$vals = [];
if (is_file($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
        [$k, $v] = explode('=', $line, 2);
        $vals[trim($k)] = trim($v, " \t\n\r\0\x0B\"'");
    }
}

$host = $vals['DB_HOST'] ?? $vals['MYSQL_HOST'] ?? '127.0.0.1';
$port = $vals['DB_PORT'] ?? $vals['MYSQL_PORT'] ?? '3307';
$db   = $vals['DB_DATABASE'] ?? $vals['MYSQL_DATABASE'] ?? 'sandadmin';
$user = $vals['DB_USERNAME'] ?? $vals['MYSQL_USER'] ?? 'root';
$pass = $vals['DB_PASSWORD'] ?? $vals['MYSQL_PASSWORD'] ?? '';

try {
    $pdo = new PDO(
        "mysql:host={$host};port={$port};dbname={$db};charset=utf8mb4",
        $user,
        $pass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $ver = $pdo->query("SELECT VERSION()")->fetchColumn();

    $fp = fopen($dumpFile, 'wb');
    if (!$fp) throw new RuntimeException("Cannot open dump file");

    fwrite($fp, "-- SandAdmin sh-demo MySQL Dump\n");
    fwrite($fp, "-- Database: `{$db}` | MySQL Version: {$ver}\n");
    fwrite($fp, "-- Generated: " . date('Y-m-d H:i:s T') . "\n\n");
    fwrite($fp, "SET NAMES utf8mb4;\n");
    fwrite($fp, "SET FOREIGN_KEY_CHECKS = 0;\n\n");

    $tables = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM);
    $tableCount = 0;
    $rowTotal = 0;

    foreach ($tables as $trow) {
        $table = $trow[0];
        $tableCount++;
        $create = $pdo->query("SHOW CREATE TABLE `{$table}`")->fetch(PDO::FETCH_NUM)[1];
        fwrite($fp, "-- Table: `{$table}`\n");
        fwrite($fp, "DROP TABLE IF EXISTS `{$table}`;\n");
        fwrite($fp, $create . ";\n\n");

        $stmt = $pdo->query("SELECT * FROM `{$table}`");
        $cols = null;
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $rowTotal++;
            if ($cols === null) {
                $cols = implode(', ', array_map(fn($c) => "`{$c}`", array_keys($row)));
            }
            $valsSql = [];
            foreach ($row as $v) {
                $valsSql[] = ($v === null) ? 'NULL' : $pdo->quote((string)$v);
            }
            fwrite($fp, "INSERT INTO `{$table}` ({$cols}) VALUES (" . implode(', ', $valsSql) . ");\n");
        }
        fwrite($fp, "\n");
    }

    fwrite($fp, "SET FOREIGN_KEY_CHECKS = 1;\n");
    fclose($fp);

    $size = filesize($dumpFile);
    echo "STATUS=OK\n";
    echo "MYSQL_VERSION={$ver}\n";
    echo "DATABASE={$db}\n";
    echo "TABLES={$tableCount}\n";
    echo "ROWS={$rowTotal}\n";
    echo "SIZE_BYTES={$size}\n";
    echo "DUMP_FILE={$dumpFile}\n";
} catch (Throwable $e) {
    echo "STATUS=FAIL\n";
    echo "ERROR=" . $e->getMessage() . "\n";
}
PHP

OUT=$("$PHP_BIN" dump.php "$ENV_FILE" "$DUMP_FILE" 2>&1)

# 顺手核对 vite.config.ts 里的代理前缀，确保 Nginx 配置无遗漏
VITE_PROXY=$(grep -n -C 5 "proxy" /Users/code/htdocs/shenghai/sh-demo/sandadmin/web/vite.config.ts 2>/dev/null || true)

{
  echo "# sh-demo 数据库 SQL 导出结果（修正版）"
  echo ""
  echo '```'
  echo "$OUT"
  echo '```'
  echo ""
  echo "## vite.config.ts proxy 核对"
  echo '```'
  echo "${VITE_PROXY:-无}"
  echo '```'
  echo ""
  echo "=== RUN COMPLETE ==="
} > RESULT.md
