#!/usr/bin/env bash
# 裸机实例带插件升级端到端：正式出包 → 装首版 → 建库安装 → 真实启动 → deploy/release-artifact.sh upgrade。
#   tests/Deploy/plugin-upgrade-e2e.sh [pg] [mysql]     缺省两库都跑
# 覆盖默认零插件包、插件版本偏低包在停服和迁移前被拒绝，数据库不可达时同样先拒绝，
# 以及带齐插件的实例包升级后就绪。需要 php、composer、pnpm、docker；只测已提交的 HEAD。
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/../.." && pwd)
TMP=$(cd "$(mktemp -d "${TMPDIR:-/tmp}/sand-plugin-upgrade.XXXXXX")" && pwd -P)
PORT=${SAND_E2E_PORT:-18793}
CONTAINER=""
BASE=""
FINISHED=0

stop_instance() {
  [ -z "$BASE" ] || [ ! -f "$BASE/current/server/start.php" ] \
    || (cd "$BASE/current/server" && php start.php stop >/dev/null 2>&1) || true
}
cleanup() {
  local code=$?
  stop_instance
  [ -z "$CONTAINER" ] || docker rm -f -v "$CONTAINER" >/dev/null 2>&1 || true
  chmod -R u+w "$TMP" 2>/dev/null || true
  rm -rf "$TMP"
  # bash 3.2 遇到未定义变量中止时会把 0 带进 EXIT；没走到末尾一律按失败退出。
  if [ "$FINISHED" = 0 ] && [ "$code" = 0 ]; then
    code=1
  fi
  exit "$code"
}
trap cleanup EXIT
fail() {
  echo "FAIL $1" >&2
  [ ! -f "$TMP/step.log" ] || tail -n 40 "$TMP/step.log" >&2
  exit 1
}

[ "$#" -gt 0 ] || set -- pg mysql

git clone --quiet "$ROOT" "$TMP/repo"
git -C "$TMP/repo" checkout --quiet "$(git -C "$ROOT" rev-parse HEAD)"

# 一次性发布钥同时签插件包和装配。
cat > "$TMP/prepare.php" <<'PHP'
<?php

declare(strict_types=1);

[, $root, $out] = $argv;
require $root . '/server/plugin/sandadmin/src/Module/Package/PackageTrustKey.php';

$kid = 'official-e2e';
$pair = sodium_crypto_sign_keypair();
$secret = sodium_crypto_sign_secretkey($pair);
$public = sodium_crypto_sign_publickey($pair);
file_put_contents($out . '/sign.key', base64_encode($secret));
chmod($out . '/sign.key', 0600);
file_put_contents($out . '/trust.json', json_encode(['version' => 1, 'keys' => [[
    'kid' => $kid,
    'alg' => 'Ed25519',
    'public_key' => base64_encode($public),
    'fingerprint' => Sandadmin\Module\Package\PackageTrustKey::fingerprintFor($public),
]], 'revoked_kids' => []]));

$fixture = $root . '/tests/fixtures/probe-plugins/sand-probe';
foreach (['0.1.0', '0.2.0'] as $version) {
    $zipFile = $out . '/sand-probe-' . $version . '.zip';
    $zip = new ZipArchive();
    $zip->open($zipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $manifest = json_decode((string) file_get_contents($fixture . '/manifest.json'), true);
    $manifest['version'] = $version;
    $zip->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fixture, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $relative = substr($file->getPathname(), strlen($fixture) + 1);
        // 离线包闸目前拒收迁移目录；随包插件迁移由 compose-assembly-e2e.sh 覆盖。
        if ($file->isFile() && $relative !== 'manifest.json' && preg_match('#^(tests|database)/#', $relative) !== 1) {
            $zip->addFile($file->getPathname(), 'plugin/sand-probe/' . $relative);
        }
    }
    $zip->close();
    $signature = sodium_crypto_sign_detached((string) file_get_contents($zipFile), $secret);
    file_put_contents($zipFile . '.sig', json_encode(['kid' => $kid, 'alg' => 'Ed25519', 'sig' => base64_encode($signature)]));
}
PHP
php "$TMP/prepare.php" "$ROOT" "$TMP"

build() {
  local version=$1
  shift
  echo "== 出包 $version"
  bash "$TMP/repo/tools/build-release.sh" "$version" --dist "$TMP/dist" --package-trust-root "$TMP/trust.json" \
    --assembly-signing-key-file "$TMP/sign.key" --assembly-signing-key-id official-e2e "$@" >"$TMP/step.log" 2>&1 \
    || fail "出包 $version 失败"
}
build v1 --assembly-plugin-package "$TMP/sand-probe-0.2.0.zip"
build v2-baseline
build v2-older-plugin --assembly-plugin-package "$TMP/sand-probe-0.1.0.zip"
build v2 --assembly-plugin-package "$TMP/sand-probe-0.2.0.zip"

start_database() {
  local port_spec tries
  CONTAINER="sand-plugin-upgrade-$1-$$"
  if [ "$1" = pg ]; then
    docker run -d --name "$CONTAINER" -e POSTGRES_USER=sandadmin -e POSTGRES_PASSWORD=e2e_only_pw \
      -e POSTGRES_DB=sandadmin -p 127.0.0.1::5432 postgres:17-alpine >/dev/null
    port_spec=5432
  else
    docker run -d --name "$CONTAINER" -e MYSQL_USER=sandadmin -e MYSQL_PASSWORD=e2e_only_pw \
      -e MYSQL_DATABASE=sandadmin -e MYSQL_ROOT_PASSWORD=e2e_only_root_pw -p 127.0.0.1::3306 mysql:8.4 >/dev/null
    port_spec=3306
  fi
  DB_PORT_HOST=$(docker port "$CONTAINER" "$port_spec/tcp" | head -n 1 | sed 's/.*://')
  for tries in $(seq 1 90); do
    if php -r '
        [$type, $port] = [$argv[1] === "pg" ? "pgsql" : "mysql", $argv[2]];
        try { new PDO("{$type}:host=127.0.0.1;port={$port};dbname=sandadmin", "sandadmin", "e2e_only_pw"); } catch (Throwable) { exit(1); }
      ' "$1" "$DB_PORT_HOST"; then
      return 0
    fi
    sleep 1
  done
  fail "$1 数据库 90 秒内未就绪"
}
query() {
  php -r '
    $type = $argv[1] === "pg" ? "pgsql" : "mysql";
    $pdo = new PDO("{$type}:host=127.0.0.1;port={$argv[2]};dbname=sandadmin", "sandadmin", "e2e_only_pw");
    echo $pdo->query($argv[3])->fetchColumn();
  ' "$DB" "$DB_PORT_HOST" "$1"
}
assembly_of() {
  php -r 'echo json_decode((string) file_get_contents($argv[1]), true)["release_id"];' "$1/server/assembly/current.json"
}
# 就绪接口须返回 200 且装配代次与预期一致；代次证明应答的是哪一版进程。
assert_ready() {
  local expected=$1 label=$2 headers=""
  headers=$(curl -s -m 5 -D - -o /dev/null "http://127.0.0.1:$PORT/health/ready" | tr -d '\r' || true)
  if ! printf '%s\n' "$headers" | grep -q ' 200' \
    || ! printf '%s\n' "$headers" | grep -qi "^X-Assembly-Release: ${expected}\$"; then
    fail "${label}：未就绪或代次不符（期望 ${expected}），应答头：$headers"
  fi
  echo "PASS ${label}：/health/ready 200，装配 $expected"
}
upgrade() {
  bash "$ROOT/deploy/release-artifact.sh" upgrade "$TMP/dist/sandadmin-$1.tar.gz" "$BASE" \
    --recovery-point="e2e-$DB" >"$TMP/step.log" 2>&1
}
assert_refused() {
  local version=$1 reason=$2 label=$3 master
  master=$(cat "$BASE/shared/runtime/webman.pid")
  if upgrade "$version"; then
    fail "${label}：没有被拒绝"
  fi
  grep -q "$reason" "$TMP/step.log" || fail "${label}：拒绝原因不含「${reason}」"
  grep -q '未停止服务、未切换制品、未执行迁移' "$TMP/step.log" || fail "${label}：没有在停服前拒绝"
  if grep -qE '停止当前服务|执行受控增量迁移' "$TMP/step.log"; then
    fail "${label}：拒绝前已经停服或迁移"
  fi
  [ "$(readlink "$BASE/current")" = "releases/sandadmin-v1" ] || fail "${label}：current 被切换"
  [ "$(cat "$BASE/shared/runtime/webman.pid")" = "$master" ] && kill -0 "$master" || fail "${label}：现役主进程变了"
  [ ! -e "$BASE/releases/sandadmin-$version" ] || fail "${label}：残留被拒绝的制品目录"
  assert_ready "$first_release" "${label}：已拒绝，旧版仍在服务"
}

export SANDADMIN_SERVER_PORT=$PORT SANDADMIN_WEB_WORKERS=1
for DB in "$@"; do
  echo "== [$DB] 安装首版并登记插件"
  start_database "$DB"
  BASE="$TMP/instance-$DB"
  db_type=$([ "$DB" = pg ] && echo pgsql || echo mysql)
  bash "$ROOT/deploy/release-artifact.sh" install "$TMP/dist/sandadmin-v1.tar.gz" "$BASE" >"$TMP/step.log" 2>&1 \
    || fail "首版制品安装失败"
  (cd "$BASE/current/server" && SAND_SITE_ORIGIN=http://localhost:8080 \
    SAND_INSTALL_DB_PASSWORD=e2e_only_pw SAND_INSTALL_ADMIN_PASSWORD=StrongAdmin9876 \
    php webman sand:install --no-interaction --db-type="$db_type" --db-host=127.0.0.1 --db-port="$DB_PORT_HOST" \
      --db-name=sandadmin --db-user=sandadmin --db-tls-mode=disable \
      --admin-username=admin --admin-phone=13900001111 --admin-nickname=系统管理员) >"$TMP/step.log" 2>&1 \
    || fail "首版安装失败"
  [ "$(query "SELECT version FROM sand_system_plugin WHERE code = 'sand-probe' AND state = 'installed'")" = "0.2.0" ] \
    || fail "首版没有登记插件"
  (cd "$BASE/current/server" && php start.php start -d) >"$TMP/step.log" 2>&1 || fail "首版启动失败"
  for _ in $(seq 1 30); do
    if php "$BASE/current/deploy/health-ready.php"; then break; fi
    sleep 1
  done
  first_release=$(assembly_of "$BASE/current")
  assert_ready "$first_release" "[$DB] 首版"
  migrations_before=$(query 'SELECT COUNT(*) FROM sand_system_schema_migration')

  assert_refused v2-baseline '干净宿主发行基线' "[$DB] 默认零插件包"
  assert_refused v2-older-plugin '禁止降级' "[$DB] 插件版本偏低的包"
  cp -p "$BASE/current/server/.env" "$TMP/env.saved"
  sed 's/^DB_PORT=.*/DB_PORT=1/' "$TMP/env.saved" > "$BASE/current/server/.env"
  assert_refused v2 '插件账本不可读' "[$DB] 账本读不到"
  cp -p "$TMP/env.saved" "$BASE/current/server/.env"
  [ "$(query 'SELECT COUNT(*) FROM sand_system_schema_migration')" = "$migrations_before" ] || fail "[$DB] 被拒绝的升级改动了迁移账本"

  upgrade v2 || fail "[$DB] 带插件的实例包升级失败"
  [ "$(readlink "$BASE/current")" = "releases/sandadmin-v2" ] || fail "[$DB] 升级后 current 未指向新版"
  assert_ready "$(assembly_of "$BASE/current")" "[$DB] 带插件的实例包升级"

  stop_instance
  BASE=""
  docker rm -f -v "$CONTAINER" >/dev/null
  CONTAINER=""
done

FINISHED=1
echo "OK 裸机实例带插件升级端到端通过（$*）"
