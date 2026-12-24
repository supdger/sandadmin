#!/usr/bin/env bash
# 宝塔/通用 Linux 部署前检查：只读检查，不安装、不改配置。
set -euo pipefail

fail=0
say_ok() { printf 'OK   %s\n' "$1"; }
say_bad() { printf 'FAIL %s\n' "$1" >&2; fail=1; }

php_bin=${PHP_BIN:-php}
if command -v "$php_bin" >/dev/null 2>&1; then
  version=$($php_bin -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null || echo 0)
  if $php_bin -r 'exit(PHP_VERSION_ID >= 80400 ? 0 : 1);' >/dev/null 2>&1; then
    say_ok "PHP ${version} >= 8.4"
  else
    say_bad "PHP 版本过低：${version}，需要 8.4+"
  fi

  missing=""
  for ext in pdo mbstring fileinfo pcntl posix gd; do
    $php_bin -m 2>/dev/null | grep -qi "^${ext}$" || missing="${missing} ${ext}"
  done
  if ! $php_bin -m 2>/dev/null | grep -qi '^pdo_pgsql$' && ! $php_bin -m 2>/dev/null | grep -qi '^pdo_mysql$'; then
    missing="${missing} pdo_pgsql或pdo_mysql"
  fi
  if [ -z "$missing" ]; then
    say_ok "PHP 扩展齐全（pdo、mbstring、fileinfo、pcntl、posix、gd、一种数据库驱动）"
  else
    say_bad "缺少 PHP 扩展：${missing}"
  fi
else
  say_bad "找不到 php；宝塔多 PHP 版本时可用 PHP_BIN=/www/server/php/84/bin/php 重跑"
fi

if command -v composer >/dev/null 2>&1; then
  say_ok "Composer 可用"
else
  say_bad "Composer 不可用；发行包已带 server/vendor 时也可继续"
fi

if command -v nginx >/dev/null 2>&1 || [ -x /www/server/nginx/sbin/nginx ]; then
  say_ok "Nginx 可用"
else
  say_bad "未找到 Nginx"
fi

if ss -ltn 2>/dev/null | grep -q ':8791 '; then
  say_ok "8791 已有进程监听（若这是旧实例，请先确认归属）"
else
  say_ok "8791 当前空闲"
fi

if [ "$fail" -eq 0 ]; then
  echo "环境检查通过。继续按 docs/install/bt-panel.md 操作。"
else
  echo "环境检查未通过；先补齐上面的缺项。" >&2
  exit 1
fi
