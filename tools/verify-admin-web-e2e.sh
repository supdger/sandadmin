#!/usr/bin/env bash
set -Eeuo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
WEB_DIR="$ROOT/admin-web"

if [ ! -d "$WEB_DIR/e2e" ]; then
  echo "PASS admin-web/e2e 不存在，按兼容口径跳过真浏览器巡检"
  exit 0
fi

for cmd in node pnpm; do
  if ! command -v "$cmd" >/dev/null 2>&1; then
    echo "缺少命令：$cmd" >&2
    exit 2
  fi
done

cleanup() {
  local status=$?
  trap - EXIT
  set +e
  rm -rf \
    "$WEB_DIR/test-results" \
    "$WEB_DIR/playwright-report" \
    "$WEB_DIR/blob-report" \
    "$WEB_DIR/output"
  exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

cd "$WEB_DIR"
pnpm install --frozen-lockfile
if [ "${CI:-}" = "true" ]; then
  pnpm exec playwright install --with-deps chromium
else
  pnpm exec playwright install chromium
fi
pnpm test:smoke

echo "PASS admin-web 真浏览器 Playwright 巡检完成，临时截图与报告已清理"
