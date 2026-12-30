#!/usr/bin/env bash
# install-entrypoint.sh 存量升级受控测试：用假 php 验证迁移失败阻断与安全重试，不启动真实后端。
set -euo pipefail

cd "$(dirname "$0")/../.."
TMP=$(mktemp -d "${TMPDIR:-/tmp}/sand-entrypoint.XXXXXX")
trap 'rm -rf "$TMP"' EXIT

mkdir -p "$TMP/html/runtime" "$TMP/html/plugin/sandadmin/bin" "$TMP/fixture"
touch "$TMP/html/runtime/install.lock"
cat > "$TMP/fixture/php" <<'EOS'
#!/bin/sh
printf 'php %s\n' "$*" >> "$UPGRADE_TEST_LOG"
chmod 666 "$UPGRADE_TEST_LOG" 2>/dev/null || true
case "$*" in
  *plugin/sandadmin/bin/assembly-check.php*)
    exit "${UPGRADE_TEST_PREFLIGHT_EXIT:-0}"
    ;;
  *plugin/sandadmin/bin/migrate.php*status*)
    if [ "${UPGRADE_TEST_PENDING:-1}" = "1" ]; then
      printf '待执行：host/20990101000000
'
    fi
    exit 0
    ;;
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
    -e UPGRADE_TEST_PREFLIGHT_EXIT="${UPGRADE_TEST_PREFLIGHT_EXIT:-0}" \
    -e UPGRADE_TEST_PENDING="${UPGRADE_TEST_PENDING:-1}" \
    -e UPGRADE_TEST_LOG=/fixture/actions.log \
    -e UPGRADE_TEST_STATE=/fixture/failed.once \
    -v "$TMP/html:/var/www/html" \
    -v "$TMP/fixture:/fixture" \
    -v "$PWD/deploy/docker/install-entrypoint.sh:/entrypoint.sh:ro" \
    postgres:17-alpine /entrypoint.sh
}

# 镜像装配与实例插件账本不匹配：必须先于迁移状态检查和迁移拒绝，并说清怎么补插件。
: > "$TMP/fixture/actions.log"
set +e
output=$(UPGRADE_TEST_PREFLIGHT_EXIT=1 run_entrypoint 2>&1)
code=$?
set -e
[ "$code" = "1" ] || {
  echo "FAIL 装配预检不通过应阻断 installer（实际 ${code}）" >&2
  printf '%s\n' "$output" >&2
  exit 1
}
printf '%s\n' "$output" | grep -q 'SAND_ASSEMBLY_MANAGED_PLUGINS' || {
  echo 'FAIL 装配预检不通过时没有给出处理办法' >&2
  printf '%s\n' "$output" >&2
  exit 1
}
[ "$(cat "$TMP/fixture/actions.log")" = 'php plugin/sandadmin/bin/assembly-check.php' ] || {
  echo 'FAIL 装配预检不通过后仍执行了后续步骤' >&2
  cat "$TMP/fixture/actions.log" >&2
  exit 1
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

# 同版本重启没有待执行迁移时，不要求重复提供恢复点，也不应假装执行升级；但仍幂等对账内置角色权限。
: > "$TMP/fixture/actions.log"
output=$(UPGRADE_TEST_PENDING=0 SAND_UPGRADE_RECOVERY_POINT= run_entrypoint 2>&1)
printf '%s
' "$output" | grep -q 'PASS 无待执行迁移' || {
  echo 'FAIL 同版本重启未放行' >&2
  printf '%s
' "$output" >&2
  exit 1
}
if grep -q -- 'migrate.php up --recovery-point' "$TMP/fixture/actions.log"; then
  echo 'FAIL 无待执行迁移时仍执行了 up' >&2
  cat "$TMP/fixture/actions.log" >&2
  exit 1
fi
grep -q -- 'webman sand:reconcile-admin' "$TMP/fixture/actions.log" || {
  echo 'FAIL 无待执行迁移时未执行内置角色权限对账' >&2
  cat "$TMP/fixture/actions.log" >&2
  exit 1
}

: > "$TMP/fixture/actions.log"
export UPGRADE_TEST_PENDING=1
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
printf '%s\n' "$output" | grep -q 'PASS 升级增量迁移与内置管理角色权限对账完成' || {
  echo 'FAIL 安全重试未通过' >&2
  printf '%s\n' "$output" >&2
  exit 1
}

echo 'PASS Docker 存量升级装配预检阻断、迁移失败阻断与安全重试验证通过'
