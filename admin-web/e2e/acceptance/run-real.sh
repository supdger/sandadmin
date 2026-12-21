#!/usr/bin/env bash
set -euo pipefail

# 针对真实 8791 后端跑验收。用法：
#   bash admin-web/e2e/acceptance/run-real.sh
#   SAND_ACCEPTANCE_PASSWORD='真实口令' bash admin-web/e2e/acceptance/run-real.sh --grep @core
# 可选账号/对象用 SAND_ACCEPTANCE_* 环境变量传入；脚本不会写仓库内测试产物。
# 高危或有夹具前提的用例默认条件跳过：
#   SAND_ACCEPTANCE_INSTALLABLE=1                  允许真实安装向导写系统
#   SAND_ACCEPTANCE_PLUGIN_MUTATION=1              允许真实启停/卸载/重装插件
#   SAND_ACCEPTANCE_BROKEN_PLUGIN=1                验收插件已被预先置于文件缺失状态
#   SAND_ACCEPTANCE_ROLE_TARGET_USER_ID='用户ID'   指定角色验收目标用户
#   SAND_ACCEPTANCE_VIEWER_PASSWORD / GUEST_PASSWORD 指定权限验收账号口令

ADMIN_WEB_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ADMIN_WEB_DIR"

if ! curl -fsS --max-time 3 "http://127.0.0.1:8791/api/admin/v1/auth/captcha" >/dev/null 2>&1; then
  echo "8791 后端不可访问，请先启动真实后端。" >&2
  exit 1
fi

export SAND_ACCEPTANCE_REAL=1
export VITE_ENABLE_MOCKS=false

started_server=0
server_pid=""
if curl -fsS --max-time 2 "http://localhost:19100" >/dev/null 2>&1; then
  echo "复用已运行的 admin-web:19100"
else
  log_file="$(mktemp /tmp/sandadmin-admin-web.XXXXXX.log)"
  pnpm dev --port 19100 --strictPort >"$log_file" 2>&1 &
  server_pid="$!"
  started_server=1
  for _ in $(seq 1 60); do
    if curl -fsS --max-time 2 "http://localhost:19100" >/dev/null 2>&1; then
      break
    fi
    sleep 1
  done
fi

cleanup() {
  if [[ "$started_server" == "1" && -n "$server_pid" ]]; then
    kill "$server_pid" >/dev/null 2>&1 || true
  fi
}
trap cleanup EXIT

if ! curl -fsS --max-time 2 "http://localhost:19100" >/dev/null 2>&1; then
  echo "admin-web:19100 启动失败。" >&2
  exit 1
fi

pnpm exec playwright test e2e/acceptance "$@"
