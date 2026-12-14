#!/usr/bin/env bash
# 对已经拉起的零 Mock 全栈执行真实浏览器验收。
set -euo pipefail
ROOT_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
cd "$ROOT_DIR/e2e/fullstack"
if [[ ! -d node_modules/@playwright/test ]]; then
  pnpm install --frozen-lockfile
fi
if [[ -z "${CHROME_PATH:-}" ]] && command -v google-chrome >/dev/null 2>&1; then
  export CHROME_PATH=$(command -v google-chrome)
fi
exec pnpm exec playwright test "$@"
