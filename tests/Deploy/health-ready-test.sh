#!/usr/bin/env bash
# /health/ready 探针脚本测试：HTTP 200 且 status=ready 才算就绪。
set -euo pipefail

cd "$(dirname "$0")/../.."
TMP=$(mktemp -d)
trap 'rm -rf "$TMP"; [ -z "${PHP_PID:-}" ] || kill "$PHP_PID" 2>/dev/null || true' EXIT

cat > "$TMP/router.php" <<'PHP'
<?php
$state = $_GET['state'] ?? 'ready';
if (($state === 'ready')) {
    http_response_code(200);
    echo '{"status":"ready"}';
    return;
}
if ($state === 'not-ready') {
    http_response_code(200);
    echo '{"status":"not_ready"}';
    return;
}
http_response_code(503);
echo '{"status":"not_ready"}';
PHP

php -d variables_order=EGPCS -S 127.0.0.1:18791 "$TMP/router.php" >/dev/null 2>&1 &
PHP_PID=$!
for _ in 1 2 3 4 5; do
  php -r 'exit(@fsockopen("127.0.0.1", 18791, $e, $m, 1) ? 0 : 1);' && break
  sleep 1
done

SAND_HEALTH_READY_URL=http://127.0.0.1:18791/health/ready?state=ready php deploy/health-ready.php || {
  echo 'FAIL ready 响应未通过探针' >&2
  exit 1
}
if SAND_HEALTH_READY_URL=http://127.0.0.1:18791/health/ready?state=not-ready php deploy/health-ready.php; then
  echo 'FAIL status 非 ready 被误判就绪' >&2
  exit 1
fi
if SAND_HEALTH_READY_URL=http://127.0.0.1:18791/health/ready?state=http503 php deploy/health-ready.php; then
  echo 'FAIL HTTP 503 被误判就绪' >&2
  exit 1
fi

echo 'PASS /health/ready 探针按 HTTP 状态与 status=ready 双重判断'
