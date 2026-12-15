#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:$PATH"
{
  echo "# brain6 & sh-demo 端口与配置排查"
  echo
  echo "## 1. 相关运行进程"
  ps aux | grep -iE 'start\.php|webman|workerman|vite|brain6|sh-demo|sandadmin' | grep -v grep || true
  echo
  echo "## 2. 常见开发端口监听"
  lsof -nP -iTCP -sTCP:LISTEN 2>/dev/null | grep -iE 'php|node|nginx|caddy|878|879|517|300|808|800' || true
  echo
  echo "## 3. brain6 目录结构"
  ls -la /Users/code/htdocs/shenghai/brain6 2>&1 || true
  echo
  echo "## 4. brain6 后端端口配置"
  cat /Users/code/htdocs/shenghai/brain6/server/config/server.php 2>&1 | head -n 60 || true
  echo
  echo "## 5. brain6 后端 .env (脱敏)"
  if [ -f /Users/code/htdocs/shenghai/brain6/server/.env ]; then
    sed -E 's/([Pp][Aa][Ss][Ss][Ww][Oo][Rr][Dd]|[Ss][Ee][Cc][Rr][Ee][Tt]|[Kk][Ee][Yy]|[Tt][Oo][Kk][Ee][Nn])[[:space:]]*=[[:space:]]*.*/\1=***REDACTED***/g' /Users/code/htdocs/shenghai/brain6/server/.env
  else
    echo "no server/.env"
  fi
  echo
  echo "## 6. brain6 前端配置与代理"
  for f in /Users/code/htdocs/shenghai/brain6/saiadmin-artd/.env /Users/code/htdocs/shenghai/brain6/saiadmin-artd/.env.development /Users/code/htdocs/shenghai/brain6/saiadmin-artd/vite.config.ts /Users/code/htdocs/shenghai/brain6/saiadmin-artd/vite.config.js; do
    if [ -f "$f" ]; then
      echo "--- $f ---"
      head -n 80 "$f"
    fi
  done
  echo
  echo "## 7. brain6 后端 start.php 与 php 版本"
  which php || true
  php -v 2>&1 | head -n 2 || true
  ls -la /Users/code/htdocs/shenghai/brain6/server/start.php 2>&1 || true
  echo
  echo "=== RUN COMPLETE ==="
} > RESULT.md 2>&1
