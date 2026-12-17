#!/usr/bin/env bash
set -u
export PATH="$HOME/.orbstack/bin:/opt/homebrew/bin:/opt/homebrew/sbin:/opt/homebrew/opt/mysql@8.4/bin:/opt/homebrew/opt/mysql/bin:/usr/local/bin:/usr/local/mysql/bin:/usr/bin:/bin:/usr/sbin:/sbin:$PATH"

DEMO_ROOT="/Users/code/htdocs/shenghai/sh-demo"
SRV_DIR="$DEMO_ROOT/sandadmin/server"
ENV_FILE="$SRV_DIR/.env"
DUMP_FILE="$DEMO_ROOT/demo-db-backup-20261216.sql"
PHP_BIN=$(command -v php || echo "/opt/homebrew/bin/php")

# 1. 收集本机 MySQL 进程、端口、数据目录、启动脚本
PS_MYSQL=$(ps aux | grep -iE 'mysql|maria' | grep -v grep || true)
LISTEN_PORTS=$(lsof -iTCP -sTCP:LISTEN -P -n 2>/dev/null | grep -iE '3306|3307|8791|mysql|php' || true)
DEMO_FILES=$(find "$DEMO_ROOT" -maxdepth 3 \( -name '*mysql*' -o -name '*.cnf' -o -name '*.sh' -o -name '*db*' -o -name '*.sql' \) 2>/dev/null || true)
TMP_MYSQL=$(ls -la /tmp/*mysql* /tmp/*sandadmin* "$HOME"/.*mysql* 2>/dev/null | head -n 40 || true)
MYSQLD_PATHS=$(which -a mysqld 2>/dev/null; find /opt/homebrew/opt /usr/local /Applications/FlyEnv* /Applications/PhpWebStudy* "$HOME/Library/Application Support/PhpWebStudy" "$HOME/Library/Application Support/FlyEnv" -maxdepth 4 -name 'mysqld' 2>/dev/null || true)
DATADIR_HITS=$(find "$DEMO_ROOT" /tmp /opt/homebrew/var "$HOME/agent-work" -maxdepth 4 -type d -name 'sandadmin' 2>/dev/null || true)
ENV_SAFE=$(grep -E '^(DB_|MYSQL_)' "$ENV_FILE" 2>/dev/null | sed -E 's/(PASSWORD|PASS)=.*/\1=***REDACTED***/I' || true)

# 2. 如果 3307 没通，尝试找带 3307 的启动脚本或数据目录并拉起
STARTED_NOTE=""
if ! nc -z 127.0.0.1 3307 >/dev/null 2>&1; then
  # 先看 sh-demo 里有没有现成的启动脚本
  START_SH=$(find "$DEMO_ROOT" -maxdepth 3 -name '*.sh' -exec grep -l '3307' {} + 2>/dev/null | head -n 1 || true)
  if [ -n "$START_SH" ]; then
    STARTED_NOTE="FOUND_SCRIPT=$START_SH"
  fi
  # 再找包含 sandadmin 库目录的 MySQL datadir（父目录下有 ibdata1 或 mysql/）
  FOUND_DATADIR=""
  for d in $DATADIR_HITS; do
    parent=$(dirname "$d")
    if [ -f "$parent/ibdata1" ] || [ -f "$parent/mysql.ibd" ]; then
      FOUND_DATADIR="$parent"
      break
    fi
  done
  MYSQLD_BIN=$(echo "$MYSQLD_PATHS" | grep -v '^$' | head -n 1 || true)
  if [ -n "$FOUND_DATADIR" ] && [ -n "$MYSQLD_BIN" ]; then
    STARTED_NOTE="${STARTED_NOTE} LAUNCHING_MYSQLD=$MYSQLD_BIN DATADIR=$FOUND_DATADIR"
    nohup "$MYSQLD_BIN" --datadir="$FOUND_DATADIR" --port=3307 --bind-address=127.0.0.1 --socket=/tmp/mysql-shdemo-3307.sock >/tmp/mysql-shdemo-3307.log 2>&1 &
    for i in $(seq 1 20); do
      nc -z 127.0.0.1 3307 >/dev/null 2>&1 && break
      sleep 1
    done
  fi
fi

# 3. 尝试用 PHP PDO 导出（先连 3307）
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

$host = $vals['DB_HOST'] ?? '127.0.0.1';
$port = $vals['DB_PORT'] ?? '3307';
$db   = $vals['DB_DATABASE'] ?? 'sandadmin';
$user = $vals['DB_USERNAME'] ?? $vals['DB_USER'] ?? 'root';
$pass = $vals['DB_PASSWORD'] ?? '';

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

    echo "STATUS=OK\n";
    echo "MYSQL_VERSION={$ver}\n";
    echo "DATABASE={$db}\n";
    echo "TABLES={$tableCount}\n";
    echo "ROWS={$rowTotal}\n";
    echo "SIZE_BYTES=" . filesize($dumpFile) . "\n";
    echo "DUMP_FILE={$dumpFile}\n";
} catch (Throwable $e) {
    echo "STATUS=FAIL\n";
    echo "ERROR=" . $e->getMessage() . "\n";
}
PHP

OUT=$("$PHP_BIN" dump.php "$ENV_FILE" "$DUMP_FILE" 2>&1)

{
  echo "# 查找 3307 MySQL 并导出 SQL 结果"
  echo ""
  echo "## 导出输出"
  echo '```'
  echo "$OUT"
  echo '```'
  echo ""
  echo "## 启动尝试"
  echo "$STARTED_NOTE"
  echo ""
  echo "## 进程与监听"
  echo '```'
  echo "$PS_MYSQL"
  echo "--- LISTEN ---"
  echo "$LISTEN_PORTS"
  echo '```'
  echo ""
  echo "## 数据目录与 mysqld 路径"
  echo '```'
  echo "DATADIR_HITS:"
  echo "$DATADIR_HITS"
  echo "MYSQLD_PATHS:"
  echo "$MYSQLD_PATHS"
  echo "DEMO_FILES:"
  echo "$DEMO_FILES"
  echo "TMP_MYSQL:"
  echo "$TMP_MYSQL"
  echo "ENV_SAFE:"
  echo "$ENV_SAFE"
  echo '```'
  echo ""
  echo "=== RUN COMPLETE ==="
} > RESULT.md
