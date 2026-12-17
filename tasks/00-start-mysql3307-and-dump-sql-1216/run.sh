#!/usr/bin/env bash
set -u
export PATH="$HOME/.orbstack/bin:/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:/usr/sbin:/sbin:$PATH"

SRV_DIR="/Users/code/htdocs/shenghai/sh-demo/sandadmin/server"
ENV_FILE="$SRV_DIR/.env"
DUMP_FILE="/Users/code/htdocs/shenghai/sh-demo/demo-db-backup-20261216.sql"
PHP_BIN=$(command -v php || echo "/opt/homebrew/bin/php")

# 0. 还原之前 2206 替换误碰的两个非端口文件
git -C "/Users/code/htdocs/shenghai/sh-demo/sandadmin" checkout -- server/database/migrations/schema-contract.json server/resource/security/weak-passwords.txt 2>/dev/null || true

# 1. 查找并拉起 3307 MySQL（先找 docker/orbstack，再查本地 brew mysql）
DOCKER_BIN=$(command -v docker || true)
START_LOG=""
if [ -n "$DOCKER_BIN" ]; then
  # 如 docker daemon 未启，尝试打开 OrbStack
  if ! "$DOCKER_BIN" info >/dev/null 2>&1; then
    open -ga OrbStack 2>/dev/null || true
    for i in $(seq 1 15); do
      "$DOCKER_BIN" info >/dev/null 2>&1 && break
      sleep 2
    done
  fi
  ALL_CONTAINERS=$("$DOCKER_BIN" ps -a --format '{{.Names}}\t{{.Image}}\t{{.Status}}\t{{.Ports}}' 2>/dev/null || true)
  START_LOG="CONTAINERS:\n${ALL_CONTAINERS}\n"
  # 找映射 3307 或名字含 mysql/sandadmin/shdemo 的容器并启动
  TARGET=$("$DOCKER_BIN" ps -a --format '{{.Names}}\t{{.Image}}\t{{.Ports}}' 2>/dev/null | awk 'tolower($0) ~ /3307|sandadmin.*mysql|shdemo.*mysql|mysql/' | head -n 1 | cut -f1)
  if [ -n "$TARGET" ]; then
    "$DOCKER_BIN" start "$TARGET" >/dev/null 2>&1 || true
    START_LOG="${START_LOG}STARTED_CONTAINER=${TARGET}\n"
  fi
else
  START_LOG="NO_DOCKER_BIN\n"
fi

# 等待 3307 就绪（最多 25 秒）
READY=0
for i in $(seq 1 25); do
  if nc -z 127.0.0.1 3307 >/dev/null 2>&1; then
    READY=1
    break
  fi
  sleep 1
done

# 2. 用 PHP PDO 导出完整 SQL（不打印任何密码）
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

{
  echo "# 拉起 3307 MySQL 并导出 SQL 结果"
  echo ""
  echo "- 3307 端口就绪：${READY}"
  echo ""
  echo "## 导出结果"
  echo '```'
  echo "$OUT"
  echo '```'
  echo ""
  echo "## 容器/实例检查"
  echo '```'
  printf "%b" "$START_LOG"
  echo '```'
  echo ""
  echo "=== RUN COMPLETE ==="
} > RESULT.md
