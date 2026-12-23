#!/usr/bin/env bash
# install-entrypoint.sh 存量升级受控测试：用假 php 验证迁移失败阻断与安全重试，不启动真实后端。
set -euo pipefail

cd "$(dirname "$0")/../.."
TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT

mkdir -p "$TMP/html/runtime" "$TMP/html/plugin/sandadmin/bin" "$TMP/fixture"
touch "$TMP/html/runtime/install.lock"
cat > "$TMP/fixture/php" <<'EOS'
#!/bin/sh
printf 'php %s\n' "$*" >> "$UPGRADE_TEST_LOG"
chmod 666 "$UPGRADE_TEST_LOG" 2>/dev/null || true
case "$*" in
  *plugin/sandadmin/bin/migrate.php*up*)
    if [ "${UPGRADE_TEST_FAIL_ONCE:-0}" = "1" ] && [ ! -f "$UPGRADE_TEST_STATE" ]; then
      touch "$UPGRADE_TEST_STATE"
      chmod 666 "$UPGRADE_TEST_STATE" 2>/dev/null || true
      exit 42
    fi
    exit 0
    ;;
esac
exit 0
EOS
chmod +x "$TMP/fixture/php"

run_entrypoint() {
  docker run --rm \
    --entrypoint /bin/sh \
    -e PATH=/fixture:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin \
    -e SAND_UPGRADE_RECOVERY_POINT="${SAND_UPGRADE_RECOVERY_POINT-compose-backup-1}" \
    -e UPGRADE_TEST_FAIL_ONCE="${UPGRADE_TEST_FAIL_ONCE:-0}" \
    -e UPGRADE_TEST_LOG=/fixture/actions.log \
    -e UPGRADE_TEST_STATE=/fixture/failed.once \
    -v "$TMP/html:/var/www/html" \
    -v "$TMP/fixture:/fixture" \
    -v "$PWD/deploy/docker/install-entrypoint.sh:/entrypoint.sh:ro" \
    postgres:17-alpine /entrypoint.sh
}

# 存量升级没有真实恢复点时必须先阻断，不能用时间戳假装有备份。
set +e
output=$(SAND_UPGRADE_RECOVERY_POINT= run_entrypoint 2>&1)
code=$?
set -e
[ "$code" = "2" ] || {
  echo "FAIL 缺少恢复点应阻断 installer（实际 $code）" >&2
  printf '%s
' "$output" >&2
  exit 1
}
printf '%s
' "$output" | grep -q '不会虚构恢复点' || {
  echo 'FAIL 缺少恢复点时没有明确提示' >&2
  printf '%s
' "$output" >&2
  exit 1
}

export UPGRADE_TEST_FAIL_ONCE=1
set +e
output=$(run_entrypoint 2>&1)
code=$?
set -e
[ "$code" = "42" ] || {
  echo "FAIL 迁移失败退出码应阻断 installer（实际 $code）" >&2
  printf '%s\n' "$output" >&2
  exit 1
}
printf '%s\n' "$output" | grep -q '已阻断新版后端启动' || {
  echo 'FAIL 迁移失败缺少阻断提示' >&2
  printf '%s\n' "$output" >&2
  exit 1
}
grep -q -- 'migrate.php up --recovery-point=compose-backup-1' "$TMP/fixture/actions.log" || {
  echo 'FAIL 未执行受控增量迁移' >&2
  cat "$TMP/fixture/actions.log" >&2
  exit 1
}

export UPGRADE_TEST_FAIL_ONCE=0
output=$(run_entrypoint 2>&1)
printf '%s\n' "$output" | grep -q 'PASS 升级增量迁移完成' || {
  echo 'FAIL 安全重试未通过' >&2
  printf '%s\n' "$output" >&2
  exit 1
}

echo 'PASS Docker 存量升级迁移失败阻断与安全重试验证通过'
