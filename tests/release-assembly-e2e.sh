#!/usr/bin/env bash
# 端到端：用正式 tools/build-release.sh 出包 → 解压 → 启动，核对装配守卫挂载的
# 代次与 current.json、/health/ready 一致，重启后仍一致。需要 php、composer、pnpm。
# 默认只验首装前形态（不连库）。另给 SAND_E2E_INSTALLED=1 与已迁移测试库的
# DB_* 环境变量时，再落安装锁验一次已安装形态（只读访问该库）。
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
TMP="$(cd "$(mktemp -d)" && pwd -P)"
PORT="${SAND_E2E_PORT:-18791}"
SERVER=""
PID=""

stop_server() {
    [ -n "$PID" ] || return 0
    kill -INT "$PID" 2>/dev/null || true
    wait "$PID" 2>/dev/null || true
    PID=""
}
trap 'stop_server; rm -rf "$TMP"' EXIT

fail() {
    echo "FAIL $1" >&2
    [ ! -f "$TMP/server.log" ] || tail -n 40 "$TMP/server.log" >&2
    exit 1
}

# 在独立克隆里出包，不污染本仓 dist/ 的版本登记
git clone --quiet "$ROOT" "$TMP/repo"
git -C "$TMP/repo" checkout --quiet "$(git -C "$ROOT" rev-parse HEAD)"
php -r '
require $argv[3];
$pair = sodium_crypto_sign_keypair();
$public = sodium_crypto_sign_publickey($pair);
file_put_contents($argv[1], base64_encode(sodium_crypto_sign_secretkey($pair)));
file_put_contents($argv[2], json_encode(["version" => 1, "keys" => [["kid" => "official-e2e", "alg" => "Ed25519",
    "public_key" => base64_encode($public), "fingerprint" => Sandadmin\Module\Package\PackageTrustKey::fingerprintFor($public)]],
    "revoked_kids" => []]));
' "$TMP/sign.key" "$TMP/trust.json" "$ROOT/server/plugin/sandadmin/src/Module/Package/PackageTrustKey.php"

if bash "$TMP/repo/tools/build-release.sh" e2e --package-trust-root "$TMP/trust.json" >/dev/null 2>&1; then
    fail "缺装配签名私钥仍然出了包"
fi
bash "$TMP/repo/tools/build-release.sh" e2e --package-trust-root "$TMP/trust.json" \
    --assembly-signing-key-file "$TMP/sign.key" --assembly-signing-key-id official-e2e
mkdir "$TMP/deploy"
tar -xzf "$TMP/repo/dist/sandadmin-e2e.tar.gz" -C "$TMP/deploy"
SERVER="$TMP/deploy/sandadmin-e2e/server"

release_id="$(php -r 'echo json_decode((string) file_get_contents($argv[1]), true)["release_id"] ?? "";' \
    "$SERVER/config/plugin/sandadmin/assembly/current.json")"
[ -n "$release_id" ] || fail "制品缺少已激活的 current.json"

# $1 场景名；其余参数原样交给 env
boot_and_check() {
    local label="$1" headers="" i
    shift
    (cd "$SERVER" && exec env "$@" SAND_SITE_ORIGIN=https://e2e.example.test \
        SANDADMIN_WEB_WORKERS=1 SANDADMIN_SERVER_PORT="$PORT" php start.php start >"$TMP/server.log" 2>&1) &
    PID=$!
    for i in $(seq 1 60); do
        headers="$(curl -s -m 5 -D - -o /dev/null "http://127.0.0.1:$PORT/health/ready" || true)"
        [ -z "$headers" ] || break
        # worker 启动守卫失败时 master 会不停拉起，不能只看主进程
        if ! kill -0 "$PID" 2>/dev/null || grep -q 'Exception' "$TMP/server.log"; then
            fail "${label}：服务启动失败"
        fi
        sleep 1
    done
    printf '%s' "$headers" | tr -d '\r' | grep -qi "^X-Assembly-Release: ${release_id}\$" \
        || fail "${label}：就绪检查未报告装配代次 ${release_id}"
    if grep -q 'ASSEMBLY_' "$TMP/server.log"; then
        fail "${label}：启动日志含装配错误"
    fi
    stop_server
    echo "PASS ${label}：守卫与就绪检查同为 ${release_id}"
}

NO_DB=(-u APP_ENV -u DB_URL -u DB_HOST -u DB_PORT -u DB_NAME -u DB_USER -u DB_PASSWORD -u SAND_CRYPTO_KEY)
boot_and_check "首装前启动" "${NO_DB[@]}"
boot_and_check "首装前重启" "${NO_DB[@]}"
if [ "${SAND_E2E_INSTALLED:-0}" = "1" ]; then
    mkdir -p "$SERVER/runtime"
    : >"$SERVER/runtime/install.lock"
    boot_and_check "已安装启动"
    boot_and_check "已安装重启"
fi
echo "OK 发布制品装配端到端通过"
