#!/usr/bin/env bash
# SandAdmin 1.x 开发 CRUD MCP 当前实现自举验证。
# 只使用真实 HTTP JSON-RPC 调用；沙盒在退出时自动删除。

set -euo pipefail

ROOT=$(cd "$(dirname "$0")/.." && pwd)
cd "$ROOT"

failures=0
pass_count=0
gap_count=0

pass() {
  pass_count=$((pass_count + 1))
  printf 'PASS %s\n' "$1"
}

gap() {
  gap_count=$((gap_count + 1))
  printf 'GAP %s\n' "$1"
}

fail() {
  failures=$((failures + 1))
  printf 'FAIL %s\n' "$1" >&2
}

step() {
  printf '\n===== %s =====\n' "$1"
}

for cmd in git php python3 curl setsid; do
  if ! command -v "$cmd" >/dev/null 2>&1; then
    echo "缺少命令：$cmd" >&2
    exit 2
  fi
done

sandbox=$(mktemp -d "${TMPDIR:-/tmp}/sandadmin-mcp-selfhost.XXXXXX")
server_pid=""
server_pgid=""

cleanup() {
  if [ -n "$server_pgid" ]; then
    kill -KILL -- "-$server_pgid" 2>/dev/null || true
  fi
  if [ -n "$server_pid" ]; then
    wait "$server_pid" 2>/dev/null || true
  fi
  rm -rf "$sandbox"
}
trap cleanup EXIT INT TERM

step "准备临时沙盒"
mkdir -p "$sandbox/source"
if ! git ls-files -z | tar --null --files-from=- --create --file=- | tar --extract --file=- --directory="$sandbox/source"; then
  echo "无法复制受控源码树" >&2
  exit 2
fi
if [ ! -d server/vendor ]; then
  echo "缺少 server/vendor，请先安装后端依赖" >&2
  exit 2
fi
if ! cp -al server/vendor "$sandbox/source/server/vendor" 2>/dev/null; then
  cp -a server/vendor "$sandbox/source/server/vendor"
fi
# 冒烟只需要 HTTP 进程；关掉插件后台 worker，避免沙盒借用真实 .env 时认领任务或清理外部缓存。
cat >"$sandbox/source/server/plugin/sandadmin/config/process.php" <<'PHP'
<?php

declare(strict_types=1);

return [];
PHP
expect_db=0
if [ "${SAND_MCP_SELFHOST_USE_ENV:-0}" = "1" ]; then
  if [ ! -f server/.env ]; then
    echo "FAIL 已要求真实库只读检查，但 server/.env 不存在" >&2
    exit 2
  fi
  install -m 600 server/.env "$sandbox/source/server/.env"
  expect_db=1
fi
pass "沙盒源码树已隔离，仓库主干不写入生成样例"

pick_port() {
  python3 - <<'PY'
import socket
with socket.socket() as sock:
    sock.bind(("127.0.0.1", 0))
    print(sock.getsockname()[1])
PY
}

start_server() {
  local write_enabled=$1
  local port token log ready i
  port=$(pick_port)
  token=$(python3 - <<'PY'
import secrets
print(secrets.token_hex(16))
PY
)
  log="$sandbox/webman-${write_enabled}.log"
  local previous_dir=$PWD
  cd "$sandbox/source/server"
  setsid env \
    APP_ENV=dev \
    SANDADMIN_SERVER_LISTEN="http://127.0.0.1:${port}" \
    SANDADMIN_SERVER_PORT="$port" \
    SAND_MCP_DEV_TOKEN="$token" \
    SAND_MCP_WRITE_ENABLED="$write_enabled" \
    php webman start >"$log" 2>&1 &
  server_pid=$!
  cd "$previous_dir"
  server_pgid=$server_pid
  ready=0
  for i in $(seq 1 100); do
    if curl -fsS --max-time 1 "http://127.0.0.1:${port}/health/live" >/dev/null 2>&1; then
      ready=1
      break
    fi
    if ! kill -0 "$server_pid" 2>/dev/null; then
      break
    fi
    sleep 0.1
  done
  if [ "$ready" != "1" ]; then
    echo "沙盒后端未能启动，日志如下：" >&2
    tail -80 "$log" >&2 || true
    return 1
  fi
  MCP_PORT="$port"
  MCP_TOKEN_VALUE="$token"
  MCP_LOG="$log"
}

stop_server() {
  if [ -n "$server_pgid" ]; then
    kill -KILL -- "-$server_pgid" 2>/dev/null || true
  fi
  if [ -n "$server_pid" ]; then
    wait "$server_pid" 2>/dev/null || true
  fi
  server_pid=""
  server_pgid=""
}

run_client() {
  local mode=$1
  local extra=()
  if [ "$expect_db" = "1" ]; then
    extra+=(--expect-db)
  fi
  MCP_SELFHOST_TOKEN="$MCP_TOKEN_VALUE" python3 tests/McpSelfhost/bin/mcp-selfhost-client.py \
    --url "http://127.0.0.1:${MCP_PORT}/api/admin/mcp" \
    --mode "$mode" \
    "${extra[@]}"
}

step "真实 MCP 调用：执行档默认关闭"
if start_server false; then
  if run_client readonly; then
    pass "只读档与默认关闭边界验证完成"
  else
    fail "只读档 MCP 验证"
  fi
  stop_server
else
  fail "只读档沙盒后端启动"
fi

step "真实 MCP 调用：显式打开执行档"
if start_server true; then
  if run_client write; then
    pass "写档 dry-run 与高危待确认边界验证完成"
  else
    fail "写档 MCP 验证"
  fi
  stop_server
else
  fail "写档沙盒后端启动"
fi

step "生产剔除验证"
strip_log="$sandbox/strip-dev.log"
if php tools/strip-dev.php "$sandbox/source" >"$strip_log" 2>&1; then
  pass "开发专用清单可在沙盒完整套用"
else
  cat "$strip_log" >&2 || true
  fail "开发专用清单套用"
fi

while IFS= read -r path; do
  [ -z "$path" ] && continue
  if [ -e "$sandbox/source/$path" ]; then
    fail "生产剔除后仍存在：$path"
  fi
done < <(php -r '$j=json_decode(file_get_contents("server/plugin/sandadmin/config/mcp-prod-strip.json"), true, 512, JSON_THROW_ON_ERROR); foreach ($j["production_strip"]["remove_paths"] as $p) { echo $p, "\n"; }')
pass "MCP 端点、协议层、业务目录、三档内核与配置已剔除"

route_file="$sandbox/source/server/plugin/sandadmin/config/route.php"
if [ -f "$route_file" ] && ! grep -q '/api/admin/mcp' "$route_file" && ! grep -q 'McpController' "$route_file"; then
  pass "MCP 路由哨兵块已剔除"
else
  fail "MCP 路由哨兵块剔除"
fi

if [ -f "$sandbox/source/server/plugin/sandadmin/src/Contract/Generated/McpToolRegistry.php" ]; then
  gap "契约生成物 McpToolRegistry.php 仍保留；PR #262 已把它列为 N11 打包联动项，尚未达到字面 100% 剔除"
fi
if grep -q 'deferred_to_n11' server/plugin/sandadmin/config/mcp-prod-strip.json; then
  gap "Composer classmap、前端 bundle、dev trust-store 扫描仍属 N11 联动项，本脚本不冒充已验证"
fi

step "结果"
printf 'SUMMARY pass=%d fail=%d gap=%d\n' "$pass_count" "$failures" "$gap_count"
if [ "$failures" -ne 0 ]; then
  exit 1
fi
printf 'PASS 当前 PR #262 范围内 MCP 自举验证完成；GAP 项已按事实记录\n'
