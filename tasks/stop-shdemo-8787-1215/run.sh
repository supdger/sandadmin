#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:$PATH"
{
  echo "# 释放 127.0.0.1:8787 给 brain6"
  echo
  echo "## 1. 停止 sh-demo/sandadmin 后端"
  php /Users/code/htdocs/shenghai/sh-demo/sandadmin/server/start.php stop 2>&1 || true
  sleep 1
  # If still listening on 127.0.0.1:8787, kill only sh-demo master pid
  SHDEMO_PIDS=$(ps aux | grep 'sh-demo/sandadmin/server/start.php' | grep -v grep | awk '{print $2}')
  if [ -n "$SHDEMO_PIDS" ]; then
    echo "Force stopping remaining sh-demo pids: $SHDEMO_PIDS"
    kill $SHDEMO_PIDS 2>&1 || true
    sleep 1
  fi
  echo
  echo "## 2. 校验 8787 与 3006 监听状态"
  lsof -nP -iTCP:8787 -sTCP:LISTEN 2>/dev/null | head -n 10 || true
  lsof -nP -iTCP:3006 -sTCP:LISTEN 2>/dev/null | head -n 5 || true
  echo
  echo "## 3. 探活 brain6 验证码接口（直连 8787 与前端代理 3006）"
  echo "--- http://127.0.0.1:8787/core/captcha ---"
  curl -sS -m 5 -i http://127.0.0.1:8787/core/captcha 2>&1 | head -n 20 || true
  echo
  echo "--- http://127.0.0.1:3006/api/core/captcha ---"
  curl -sS -m 5 -i http://127.0.0.1:3006/api/core/captcha 2>&1 | head -n 20 || true
  echo
  echo "=== RUN COMPLETE ==="
} > RESULT.md 2>&1
