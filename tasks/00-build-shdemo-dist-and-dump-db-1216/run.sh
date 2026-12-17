#!/usr/bin/env bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:$HOME/.local/bin:$HOME/.nvm/versions/node/$(ls "$HOME/.nvm/versions/node" 2>/dev/null | tail -n1)/bin:$PATH"

DEMO_ROOT="/Users/code/htdocs/shenghai/sh-demo"
APP_ROOT="$DEMO_ROOT/sandadmin"
WEB_DIR="$APP_ROOT/web"
SRV_DIR="$APP_ROOT/server"
ENV_FILE="$SRV_DIR/.env"
DUMP_FILE="$DEMO_ROOT/demo-db-backup-20261216.sql"

# 1. 前端打包（只执行 pnpm build，不改源码、不停 5174/8791）
BUILD_STATUS="FAIL"
DIST_PATH="$WEB_DIR/dist"
DIST_INFO="无"
if [ -d "$WEB_DIR" ]; then
  if (cd "$WEB_DIR" && pnpm build) > build.log 2>&1; then
    BUILD_STATUS="OK"
    if [ -d "$DIST_PATH" ]; then
      FCOUNT=$(find "$DIST_PATH" -type f | wc -l | tr -d ' ')
      DSIZE=$(du -sh "$DIST_PATH" | awk '{print $1}')
      DIST_INFO="${FCOUNT} 个文件，总大小 ${DSIZE}"
    fi
  else
    DIST_INFO="构建失败（见 build.log 末尾）"
  fi
fi

# 2. 安全解析数据库非敏感信息 + 导出 SQL 备份（绝不打印密码）
DB_SUMMARY=$(python3 - "$ENV_FILE" "$DUMP_FILE" <<'PY'
import os, re, subprocess, sys

env_file, dump_file = sys.argv[1], sys.argv[2]
vals = {}
if os.path.isfile(env_file):
    with open(env_file, 'r', encoding='utf-8', errors='ignore') as f:
        for line in f:
            line = line.strip()
            if not line or line.startswith('#') or '=' not in line:
                continue
            k, v = line.split('=', 1)
            k = k.strip()
            v = v.strip().strip('"').strip("'")
            vals[k] = v

host = vals.get('DB_HOST') or vals.get('MYSQL_HOST') or '127.0.0.1'
port = vals.get('DB_PORT') or vals.get('MYSQL_PORT') or '3307'
db   = vals.get('DB_DATABASE') or vals.get('MYSQL_DATABASE') or vals.get('DB_NAME') or 'UNKNOWN'
user = vals.get('DB_USERNAME') or vals.get('MYSQL_USER') or 'root'
pwd  = vals.get('DB_PASSWORD') or vals.get('MYSQL_PASSWORD') or ''
conn = vals.get('DB_CONNECTION') or vals.get('DB_DRIVER') or 'mysql'

# 查 3307 监听进程或容器
proc_info = ""
try:
    p = subprocess.run(["docker", "ps", "--format", "{{.Names}} ({{.Image}}) {{.Ports}}"], capture_output=True, text=True, timeout=10)
    matches = [l for l in p.stdout.splitlines() if f":{port}->" in l or "mysql" in l.lower()]
    if matches:
        proc_info = "; ".join(matches)
except Exception:
    pass
if not proc_info:
    try:
        p = subprocess.run(["lsof", "-nP", f"-iTCP:{port}", "-sTCP:LISTEN"], capture_output=True, text=True, timeout=10)
        lines = [l for l in p.stdout.splitlines()[1:] if l.strip()]
        if lines:
            proc_info = lines[0]
    except Exception:
        pass

dump_ok = False
dump_note = ""

# 方式 A：直接用本机 mysqldump
env = os.environ.copy()
if pwd:
    env['MYSQL_PWD'] = pwd

for bin_path in ["mysqldump", "/opt/homebrew/bin/mysqldump", "/opt/homebrew/opt/mysql-client/bin/mysqldump", "/usr/local/bin/mysqldump"]:
    if db == 'UNKNOWN':
        break
    try:
        with open(dump_file, 'wb') as out:
            r = subprocess.run(
                [bin_path, f"-h{host}", f"-P{port}", f"-u{user}", "--single-transaction", "--routines", "--triggers", "--set-gtid-purged=OFF", db],
                stdout=out, stderr=subprocess.PIPE, env=env, timeout=60
            )
        if r.returncode == 0 and os.path.getsize(dump_file) > 100:
            dump_ok = True
            dump_note = f"本机 {bin_path} 导出成功"
            break
    except FileNotFoundError:
        continue
    except Exception as e:
        dump_note = f"本机 mysqldump 异常: {type(e).__name__}"

# 方式 B：如果容器在跑，用 docker exec mysqldump
if not dump_ok and db != 'UNKNOWN':
    try:
        p = subprocess.run(["docker", "ps", "--format", "{{.Names}}\t{{.Ports}}"], capture_output=True, text=True, timeout=10)
        cname = None
        for l in p.stdout.splitlines():
            parts = l.split('\t')
            if len(parts) == 2 and f":{port}->" in parts[1]:
                cname = parts[0]
                break
        if cname:
            with open(dump_file, 'wb') as out:
                cmd = ["docker", "exec", "-e", f"MYSQL_PWD={pwd}", cname, "mysqldump", f"-u{user}", "--single-transaction", "--routines", "--triggers", "--set-gtid-purged=OFF", db]
                r = subprocess.run(cmd, stdout=out, stderr=subprocess.PIPE, timeout=60)
            if r.returncode == 0 and os.path.getsize(dump_file) > 100:
                dump_ok = True
                dump_note = f"容器 {cname} 内 mysqldump 导出成功"
            else:
                dump_note = f"容器 {cname} 导出失败 rc={r.returncode}"
    except Exception as e:
        dump_note = f"docker exec 异常: {type(e).__name__}"

if dump_ok:
    sz = os.path.getsize(dump_file)
    with open(dump_file, 'r', encoding='utf-8', errors='ignore') as f:
        tcnt = sum(1 for l in f if l.startswith('CREATE TABLE'))
    dump_status = f"OK ({sz} bytes, {tcnt} 张表, {dump_note})"
else:
    if os.path.exists(dump_file) and os.path.getsize(dump_file) < 100:
        os.remove(dump_file)
    dump_status = f"FAIL ({dump_note or '未找到可用 mysqldump'})"

print(f"DB_DRIVER={conn}")
print(f"DB_HOST={host}")
print(f"DB_PORT={port}")
print(f"DB_DATABASE={db}")
print(f"DB_USER={user}")
print(f"DB_INSTANCE={proc_info or '未识别'}")
print(f"DUMP_STATUS={dump_status}")
PY
)

{
  echo "# sh-demo 前端打包与数据库核查/导出结果"
  echo ""
  echo "- 前端构建状态：${BUILD_STATUS}"
  echo "- 前端静态包路径：${DIST_PATH}（${DIST_INFO}）"
  echo "- 后端运行目录：${SRV_DIR}"
  echo "- SQL 备份路径：${DUMP_FILE}"
  echo ""
  echo "## 数据库详情（已脱敏，不含密码）"
  echo '```'
  echo "$DB_SUMMARY"
  echo '```'
  if [ "$BUILD_STATUS" != "OK" ] && [ -f build.log ]; then
    echo ""
    echo "## 构建日志末尾"
    echo '```'
    tail -n 30 build.log
    echo '```'
  fi
  echo ""
  echo "=== RUN COMPLETE ==="
} > RESULT.md
