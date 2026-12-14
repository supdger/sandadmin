#!/usr/bin/env bash
# 开发编排专用启动器：Workerman 只监听本机回环，socat 在同一网络命名空间转发容器入口。
# 这样容器间开发代理到达后端时仍满足后端既有的“真实回环直连”开发登录门禁；
# 本文件只在 dev-stack 镜像使用，不改变业务源码与生产启动方式。
set -euo pipefail

php start.php start &
app_pid=$!
socat TCP-LISTEN:8788,fork,reuseaddr TCP:127.0.0.1:8787 &
proxy_pid=$!

stop_children() {
  kill "$proxy_pid" "$app_pid" 2>/dev/null || true
}
trap stop_children INT TERM

wait -n "$app_pid" "$proxy_pid"
status=$?
stop_children
wait "$app_pid" "$proxy_pid" 2>/dev/null || true
exit "$status"
