#!/usr/bin/env bash
# 开发编排专用启动器：同时拉起 Workerman 与只放行健康探针的本机代理。
# 业务接口仍只由前端开发服务器经真实回环访问，健康代理不转发登录或业务接口。
set -euo pipefail

php start.php start &
app_pid=$!
php -S 0.0.0.0:8788 /app/tools/dev-stack/health-proxy.php &
proxy_pid=$!

stop_children() {
  kill "$proxy_pid" "$app_pid" 2>/dev/null || true
}
trap stop_children INT TERM

set +e
wait -n "$app_pid" "$proxy_pid"
status=$?
set -e
stop_children
wait "$app_pid" "$proxy_pid" 2>/dev/null || true
exit "$status"
