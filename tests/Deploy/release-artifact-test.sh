#!/usr/bin/env bash
# release-artifact.sh 受控测试：最小假制品只验证编排行为，不启动真实 Webman/数据库。
set -euo pipefail

cd "$(dirname "$0")/../.."
ROOT=$(pwd)
TMP=$(mktemp -d)
trap 'chmod -R u+w "$TMP" 2>/dev/null || true; rm -rf "$TMP"' EXIT

make_artifact() {
  local version=$1 out=$2 dev_route=${3:-0} mismatch=${4:-0}
  local pkg="$TMP/pkg-$version/sandadmin-$version"
  mkdir -p \
    "$pkg/server/plugin/sandadmin/config" \
    "$pkg/server/plugin/sandadmin/bin" \
    "$pkg/server/public" \
    "$pkg/server/vendor" \
    "$pkg/deploy" \
    "$pkg/tools"

  cp tools/check-production-routes.php "$pkg/tools/check-production-routes.php"
  cat > "$pkg/server/vendor/autoload.php" <<PHP
<?php
require '$ROOT/server/vendor/autoload.php';
class FakeController { public function ok(): void {} }
PHP
  if [ "$dev_route" = "1" ]; then
    cat > "$pkg/server/plugin/sandadmin/config/route.php" <<'PHP'
<?php
use Webman\Route;
Route::disableDefaultRoute();
Route::get('/api/auth/dev-login', [FakeController::class, 'ok']);
PHP
  else
    cat > "$pkg/server/plugin/sandadmin/config/route.php" <<'PHP'
<?php
use Webman\Route;
Route::disableDefaultRoute();
Route::get('/health/ready', [FakeController::class, 'ok']);
PHP
  fi
  printf 'fake-index' > "$pkg/server/public/index.html"
  printf '%s\n' '{"build_kind":"compiled"}' > "$pkg/server/build-manifest.json"

  cat > "$pkg/server/start.php" <<'PHP'
<?php
file_put_contents(getenv('UPGRADE_TEST_LOG'), ($argv[1] ?? 'none') . "\n", FILE_APPEND);
exit(0);
PHP
  cat > "$pkg/server/webman" <<'PHP'
<?php
file_put_contents(getenv('UPGRADE_TEST_LOG'), "reconcile\n", FILE_APPEND);
exit(0);
PHP

  cat > "$pkg/server/plugin/sandadmin/bin/migrate.php" <<'PHP'
<?php
file_put_contents(getenv('UPGRADE_TEST_LOG'), "migrate\n", FILE_APPEND);
$state = getenv('UPGRADE_TEST_STATE');
if (getenv('UPGRADE_TEST_FAIL_ONCE') === '1' && !is_file($state)) {
    file_put_contents($state, "failed\n");
    exit(42);
}
exit(0);
PHP
  cat > "$pkg/server/plugin/sandadmin/bin/assembly-check.php" <<'PHP'
<?php
$root = dirname(__DIR__, 4);
if (getenv('UPGRADE_TEST_PREFLIGHT_LOG')) {
    file_put_contents(getenv('UPGRADE_TEST_PREFLIGHT_LOG'), basename($root) . ' ' . (is_file($root . '/server/.env') ? 'env' : 'no-env') . "\n", FILE_APPEND);
}
if (is_file($root . '/plugin-mismatch')) {
    fwrite(STDERR, "FAIL 候选制品预检未通过：测试用不匹配装配\n");
    exit(1);
}
exit(0);
PHP
  mkdir -p "$pkg/server/assembly/releases"
  printf '{}' > "$pkg/server/assembly/current.json"
  [ "$mismatch" = "0" ] || : > "$pkg/plugin-mismatch"
  chmod -R a-w "$pkg/server/assembly"
  cat > "$pkg/deploy/health-ready.php" <<'PHP'
<?php
file_put_contents(getenv('UPGRADE_TEST_LOG'), "ready\n", FILE_APPEND);
exit((int) (getenv('UPGRADE_TEST_HEALTH_EXIT') ?: 0));
PHP

  mkdir -p "$(dirname "$out")"
  tar -czf "$out" -C "$TMP/pkg-$version" "sandadmin-$version"
}

assert_file_contains() {
  local needle=$1 file=$2 label=$3
  grep -q -- "$needle" "$file" || {
    echo "FAIL $label" >&2
    cat "$file" >&2
    exit 1
  }
}

BASE="$TMP/deploy-root"
mkdir -p "$BASE"
make_artifact v1 "$TMP/sandadmin-v1.tar.gz"
bash deploy/release-artifact.sh install "$TMP/sandadmin-v1.tar.gz" "$BASE" >"$TMP/install.out" 2>&1
[ -L "$BASE/current" ] || { echo 'FAIL install 未创建 current 链接' >&2; exit 1; }
[ -L "$BASE/current/server/runtime" ] || { echo 'FAIL install 未接共享 runtime' >&2; exit 1; }
printf 'DB_TYPE=pgsql\nDB_HOST=127.0.0.1\n' > "$BASE/current/server/.env"
chmod 600 "$BASE/current/server/.env"
printf 'keep' > "$BASE/shared/runtime/upload.txt"

# 含 dev-login 的制品必须在切换前被拒绝。
make_artifact vbad "$TMP/sandadmin-vbad.tar.gz" 1
if bash deploy/release-artifact.sh install "$TMP/sandadmin-vbad.tar.gz" "$TMP/bad-root" >"$TMP/bad.out" 2>&1; then
  echo 'FAIL 含开发路由的制品未被拒绝' >&2
  exit 1
fi
assert_file_contains '生产路由表残留' "$TMP/bad.out" '含开发路由制品拒绝原因'

# 截断制品不得在 releases 留下半截目录；换成完整同版本制品后必须能重试。
make_artifact vtrunc "$TMP/sandadmin-vtrunc-full.tar.gz"
cp "$TMP/sandadmin-vtrunc-full.tar.gz" "$TMP/sandadmin-vtrunc.tar.gz"
size=$(wc -c < "$TMP/sandadmin-vtrunc.tar.gz")
truncate -s $((size * 2 / 3)) "$TMP/sandadmin-vtrunc.tar.gz"
if bash deploy/release-artifact.sh install "$TMP/sandadmin-vtrunc.tar.gz" "$TMP/trunc-root" >"$TMP/trunc.out" 2>&1; then
  echo 'FAIL 截断制品未被拒绝' >&2
  exit 1
fi
[ ! -e "$TMP/trunc-root/releases/sandadmin-vtrunc" ] || {
  echo 'FAIL 截断制品留下半截 releases 目录' >&2
  exit 1
}
cp "$TMP/sandadmin-vtrunc-full.tar.gz" "$TMP/sandadmin-vtrunc.tar.gz"
bash deploy/release-artifact.sh install "$TMP/sandadmin-vtrunc.tar.gz" "$TMP/trunc-root" >"$TMP/trunc-retry.out" 2>&1
assert_file_contains '生产制品已安装' "$TMP/trunc-retry.out" '截断失败后完整制品重试'

# 候选装配与实例不匹配：停服、切换、迁移都不能发生，也不能留下被拒绝的制品目录。
export UPGRADE_TEST_LOG="$TMP/actions.log"
export UPGRADE_TEST_PREFLIGHT_LOG="$TMP/preflight.log"
: > "$UPGRADE_TEST_LOG"
make_artifact vmix "$TMP/sandadmin-vmix.tar.gz" 0 1
if bash deploy/release-artifact.sh upgrade "$TMP/sandadmin-vmix.tar.gz" "$BASE" --recovery-point=test-backup-1 >"$TMP/mismatch.out" 2>&1; then
  echo 'FAIL 不匹配的候选制品未被拒绝' >&2
  exit 1
fi
assert_file_contains '未停止服务、未切换制品、未执行迁移' "$TMP/mismatch.out" '不匹配制品拒绝提示'
assert_file_contains '--assembly-plugin-package' "$TMP/mismatch.out" '不匹配制品处理办法'
[ ! -s "$UPGRADE_TEST_LOG" ] || {
  echo 'FAIL 预检拒绝前已经动过现役服务' >&2
  cat "$UPGRADE_TEST_LOG" >&2
  exit 1
}
[ "$(readlink "$BASE/current")" = "releases/sandadmin-v1" ] || { echo 'FAIL 预检拒绝后 current 被切换' >&2; exit 1; }
[ ! -e "$BASE/releases/sandadmin-vmix" ] || { echo 'FAIL 被拒绝的制品目录残留' >&2; exit 1; }
[ "$(cat "$UPGRADE_TEST_PREFLIGHT_LOG")" = "sandadmin-vmix env" ] || {
  echo 'FAIL 预检没有在候选制品里带着现役 .env 执行' >&2
  cat "$UPGRADE_TEST_PREFLIGHT_LOG" >&2
  exit 1
}

# 同名制品重新出包后必须解开新内容，不能沿用被拒绝的旧目录。
rm -f "$TMP/pkg-vmix/sandadmin-vmix/plugin-mismatch"
tar -czf "$TMP/sandadmin-vmix.tar.gz" -C "$TMP/pkg-vmix" sandadmin-vmix
bash deploy/release-artifact.sh upgrade "$TMP/sandadmin-vmix.tar.gz" "$BASE" --recovery-point=test-backup-1 >"$TMP/rebuilt.out" 2>&1
assert_file_contains '升级完成' "$TMP/rebuilt.out" '同名制品重新出包后升级'

# 缺预检入口的旧制品同样在停服前拒绝。
make_artifact vold "$TMP/sandadmin-vold-full.tar.gz"
rm -f "$TMP/pkg-vold/sandadmin-vold/server/plugin/sandadmin/bin/assembly-check.php"
tar -czf "$TMP/sandadmin-vold.tar.gz" -C "$TMP/pkg-vold" sandadmin-vold
: > "$UPGRADE_TEST_LOG"
if bash deploy/release-artifact.sh upgrade "$TMP/sandadmin-vold.tar.gz" "$BASE" --recovery-point=test-backup-1 >"$TMP/old.out" 2>&1; then
  echo 'FAIL 缺预检入口的制品未被拒绝' >&2
  exit 1
fi
assert_file_contains '缺少升级前预检入口' "$TMP/old.out" '缺预检入口提示'
[ ! -s "$UPGRADE_TEST_LOG" ] || { echo 'FAIL 缺预检入口时仍动了现役服务' >&2; exit 1; }

# 第一次升级迁移失败：服务保持停止，不能出现 start。
make_artifact v2 "$TMP/sandadmin-v2.tar.gz"
export UPGRADE_TEST_STATE="$TMP/migration-failed.once"
export UPGRADE_TEST_FAIL_ONCE=1
export SAND_READY_ATTEMPTS=2
: > "$UPGRADE_TEST_LOG"
set +e
bash deploy/release-artifact.sh upgrade "$TMP/sandadmin-v2.tar.gz" "$BASE" --recovery-point=test-backup-1 >"$TMP/fail.out" 2>&1
code=$?
set -e
[ "$code" = "42" ] || {
  echo "FAIL 迁移失败退出码应原样阻断（实际 $code）" >&2
  cat "$TMP/fail.out" >&2
  exit 1
}
assert_file_contains '服务保持停止' "$TMP/fail.out" '迁移失败阻断提示'
[ "$(cat "$UPGRADE_TEST_LOG")" = $'stop\nmigrate' ] || {
  echo 'FAIL 迁移失败时动作顺序错误' >&2
  cat "$UPGRADE_TEST_LOG" >&2
  exit 1
}

# 安全重试同一命令：先模拟 ready 失败，确认启动后再次停止阻断。
export UPGRADE_TEST_FAIL_ONCE=0
export UPGRADE_TEST_HEALTH_EXIT=1
set +e
bash deploy/release-artifact.sh upgrade "$TMP/sandadmin-v2.tar.gz" "$BASE" --recovery-point=test-backup-1 >"$TMP/notready.out" 2>&1
code=$?
set -e
[ "$code" = "1" ] || {
  echo "FAIL ready 失败应阻断（实际 $code）" >&2
  cat "$TMP/notready.out" >&2
  exit 1
}
assert_file_contains '已阻断升级' "$TMP/notready.out" 'ready 失败阻断提示'
[ "$(cat "$UPGRADE_TEST_LOG")" = $'stop\nmigrate\nstop\nmigrate\nreconcile\nstart\nready\nready\nstop' ] || {
  echo 'FAIL ready 失败时动作顺序错误' >&2
  cat "$UPGRADE_TEST_LOG" >&2
  exit 1
}

# 再次重试同一制品与同一恢复点：迁移、启动、ready 全部按序通过。
export UPGRADE_TEST_HEALTH_EXIT=0
bash deploy/release-artifact.sh upgrade "$TMP/sandadmin-v2.tar.gz" "$BASE" --recovery-point=test-backup-1 >"$TMP/success.out" 2>&1
assert_file_contains '升级完成' "$TMP/success.out" '升级成功提示'
[ "$(cat "$UPGRADE_TEST_LOG")" = $'stop\nmigrate\nstop\nmigrate\nreconcile\nstart\nready\nready\nstop\nstop\nmigrate\nreconcile\nstart\nready' ] || {
  echo 'FAIL 最终升级动作顺序错误' >&2
  cat "$UPGRADE_TEST_LOG" >&2
  exit 1
}
# systemd stop 失败必须原样阻断，不能继续切制品和迁移。
mkdir -p "$TMP/bin"
cat > "$TMP/bin/supervisorctl" <<'EOS'
#!/bin/sh
printf 'supervisorctl-%s
' "$1" >> "$UPGRADE_TEST_LOG"
[ "${SUPERVISOR_TEST_FAIL:-0}" = "1" ] && exit 18
exit 0
EOS
chmod +x "$TMP/bin/supervisorctl"
cat > "$TMP/bin/systemctl" <<'EOS'
#!/bin/sh
printf 'systemctl-%s
' "$1" >> "$UPGRADE_TEST_LOG"
[ "${SYSTEMD_TEST_FAIL:-0}" = "1" ] && exit 17
exit 0
EOS
chmod +x "$TMP/bin/systemctl"
: > "$UPGRADE_TEST_LOG"
set +e
SYSTEMD_TEST_FAIL=1 PATH="$TMP/bin:$PATH" bash deploy/release-artifact.sh upgrade "$TMP/sandadmin-v2.tar.gz" "$BASE" --recovery-point=test-backup-1 --systemd-service=sandadmin >"$TMP/systemd-stop-fail.out" 2>&1
code=$?
set -e
[ "$code" = "1" ] || {
  echo "FAIL systemctl stop 失败应阻断（实际 $code）" >&2
  cat "$TMP/systemd-stop-fail.out" >&2
  exit 1
}
assert_file_contains '当前服务未能停止' "$TMP/systemd-stop-fail.out" 'systemd stop 失败提示'
[ "$(cat "$UPGRADE_TEST_LOG")" = $'systemctl-stop' ] || {
  echo 'FAIL systemctl stop 失败后仍继续升级' >&2
  cat "$UPGRADE_TEST_LOG" >&2
  exit 1
}

# supervisor 托管时必须停/起 supervisor 程序本身，不能绕过守护器直接停 Webman。
: > "$UPGRADE_TEST_LOG"
PATH="$TMP/bin:$PATH" bash deploy/release-artifact.sh upgrade "$TMP/sandadmin-v2.tar.gz" "$BASE" --recovery-point=test-backup-1 --supervisor-program=sandadmin >"$TMP/supervisor.out" 2>&1
assert_file_contains '升级完成' "$TMP/supervisor.out" 'supervisor 升级成功提示'
[ "$(cat "$UPGRADE_TEST_LOG")" = $'supervisorctl-stop
migrate
reconcile
supervisorctl-start
ready' ] || {
  echo 'FAIL supervisor 升级动作顺序错误' >&2
  cat "$UPGRADE_TEST_LOG" >&2
  exit 1
}

[ "$(cat "$BASE/shared/runtime/upload.txt")" = "keep" ] || { echo 'FAIL 共享 runtime 未保留' >&2; exit 1; }
cmp -s "$BASE/current/server/.env" <(printf 'DB_TYPE=pgsql\nDB_HOST=127.0.0.1\n') || { echo 'FAIL .env 未带入新版制品' >&2; exit 1; }

echo 'PASS 生产制品安装、开发路由拒绝、候选装配预检、迁移失败阻断与安全重试验证通过'
