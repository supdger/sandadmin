#!/usr/bin/env bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:/usr/sbin:/sbin:$PATH"

DEMO="/Users/code/htdocs/shenghai/sh-demo"
LOG=""

# 1. 仅停掉 3307 端口的独立 mysqld（绝不碰 3306 或其他实例）
PIDS_3307=$(lsof -tiTCP:3307 -sTCP:LISTEN 2>/dev/null || true)
DATADIR_3307=""
if [ -n "$PIDS_3307" ]; then
  for p in $PIDS_3307; do
    CMD=$(ps -p "$p" -o command= 2>/dev/null || true)
    LOG="${LOG}FOUND_3307_PID=$p CMD=$CMD\n"
    DD=$(echo "$CMD" | sed -nE 's/.*--datadir=([^ ]+).*/\1/p')
    [ -n "$DD" ] && DATADIR_3307="$DD"
    kill -TERM "$p" 2>/dev/null || true
  done
  sleep 2
  # 确认已退出
  STILL=$(lsof -tiTCP:3307 -sTCP:LISTEN 2>/dev/null || true)
  [ -n "$STILL" ] && kill -KILL $STILL 2>/dev/null || true
fi

# 2. 仅删除属于 sh-demo/3307 的临时数据目录（安全白名单：必须在 sh-demo 或 /tmp 下）
REMOVED=""
for cand in "$DATADIR_3307" "$DEMO/.mysql3307" "$DEMO/mysql3307" "$DEMO/mysql-data" /tmp/sandadmin-mysql-3307 /tmp/shdemo-mysql-3307; do
  [ -z "$cand" ] && continue
  case "$cand" in
    /Users/code/htdocs/shenghai/sh-demo/*|/tmp/*)
      if [ -e "$cand" ]; then
        rm -rf "$cand"
        REMOVED="${REMOVED}- $cand\n"
      fi
      ;;
  esac
done

# 3. 清理 /tmp 下的 shdemo 临时日志和 socket
for f in /tmp/mysql-shdemo-3307.* /tmp/shdemo-webman-8791.log /tmp/shdemo-vite-5174.log; do
  if [ -e "$f" ]; then
    rm -rf "$f"
    REMOVED="${REMOVED}- $f\n"
  fi
done

# 4. 清理 sh-demo 内外两层验收垃圾目录（保留 demo-db-backup-20261216.sql 和代码）
for trash in \
  "$DEMO/output" \
  "$DEMO/install-logs" \
  "$DEMO/RESULT.md" \
  "$DEMO/1x-install-bugs.md" \
  "$DEMO/sandadmin/output" \
  "$DEMO/sandadmin/RESULT.md" \
  "$DEMO/sandadmin/web/output" \
  "$DEMO/sandadmin/server/output"
do
  if [ -e "$trash" ]; then
    rm -rf "$trash"
    REMOVED="${REMOVED}- $trash\n"
  fi
done

PORT_3307_AFTER=$(lsof -iTCP:3307 -sTCP:LISTEN -P -n 2>/dev/null || echo "CLEAN_NOT_LISTENING")
REMAIN_DEMO=$(ls -la "$DEMO" 2>/dev/null || true)

{
  echo "# 清理 3307 独立 MySQL 与 sh-demo 验收垃圾结果"
  echo ""
  echo "## 3307 进程处理"
  echo '```'
  printf "%b" "${LOG:-NO_3307_PROCESS_RUNNING\n}"
  echo "AFTER_3307: $PORT_3307_AFTER"
  echo '```'
  echo ""
  echo "## 已清理项"
  printf "%b" "${REMOVED:-（无残留可删）\n}"
  echo ""
  echo "## sh-demo 目录现况"
  echo '```'
  echo "$REMAIN_DEMO"
  echo '```'
  echo ""
  echo "=== RUN COMPLETE ==="
} > RESULT.md
