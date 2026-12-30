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
cleanup_tmp() {
    # 制品装配根按生产口径只读；删除临时部署前先恢复属主写权限。
    if [ -d "$TMP/deploy" ]; then
        find "$TMP/deploy" -type d -path '*/server/assembly' -exec chmod -R u+w {} + 2>/dev/null || true
    fi
    rm -rf "$TMP"
}
trap 'stop_server; cleanup_tmp' EXIT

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

cat >"$TMP/assembly-signer" <<'PHP'
#!/usr/bin/env php
<?php

declare(strict_types=1);

$payload = file_get_contents($argv[1]);
$key = file_get_contents('__KEY_FILE__');
if (!is_string($payload) || !is_string($key)) {
    exit(2);
}
$secret = base64_decode(trim($key), true);
if (!is_string($secret)) {
    exit(2);
}
$signature = sodium_crypto_sign_detached($payload, $secret);
echo json_encode(['alg' => 'Ed25519', 'kid' => $argv[2], 'sig' => base64_encode($signature)], JSON_UNESCAPED_SLASHES);
PHP
# 就地改写走临时文件 + mv：BSD/GNU sed 的 -i 参数口径不一致，不能直接用。
sed "s|__KEY_FILE__|$TMP/sign.key|g" "$TMP/assembly-signer" >"$TMP/assembly-signer.tmp"
mv "$TMP/assembly-signer.tmp" "$TMP/assembly-signer"
chmod 0700 "$TMP/assembly-signer"

if bash "$TMP/repo/tools/build-release.sh" e2e --package-trust-root "$TMP/trust.json" >/dev/null 2>&1; then
    fail "缺装配签名接口仍然出了包"
fi
bash "$TMP/repo/tools/build-release.sh" e2e --package-trust-root "$TMP/trust.json" \
    --assembly-signing-command "$TMP/assembly-signer" --assembly-signing-key-id official-e2e
mkdir "$TMP/deploy"
tar -xzf "$TMP/repo/dist/sandadmin-e2e.tar.gz" -C "$TMP/deploy"
SERVER="$TMP/deploy/sandadmin-e2e/server"
[ -x "$TMP/deploy/sandadmin-e2e/tools/upgrade-assembly.sh" ] || fail "制品缺少实例装配升级入口"
[ -f "$TMP/deploy/sandadmin-e2e/tools/contract-build" ] || fail "制品缺少装配重编入口"
if find "$TMP/deploy/sandadmin-e2e" -type d -name '.publish' -print | grep -q .; then
    fail "制品归档混入 .publish 发布租约目录"
fi

release_id="$(php -r 'echo json_decode((string) file_get_contents($argv[1]), true)["release_id"] ?? "";' \
    "$SERVER/assembly/current.json")"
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

# 实例升级收口走制品内脚本：显式插件清单等效于账本读出的集合，避免 e2e 依赖数据库；
# 仍完整覆盖宿主新文件 + 实例插件集合重编、外部签名、验签与原子激活。
cp -R "$ROOT/server/plugin/sandadmin/tests/Fixtures/plugin/sand-hello" "$SERVER/plugin/sand-hello"
cat >"$SERVER/.env" <<'ENV'
DB_HOST=127.0.0.1
DB_PORT=5432
DB_NAME=sand_e2e
DB_USER=sand_e2e
DB_PASSWORD=
SANDADMIN_WEB_WORKERS=1
SAND_DB_TOTAL_CONNECTIONS=32
ENV
(cd "$TMP/deploy/sandadmin-e2e" && SAND_DB_TOTAL_CONNECTIONS=99 bash tools/upgrade-assembly.sh \
    --signing-command "$TMP/assembly-signer" --signing-key-id official-e2e \
    --managed-plugins sand-hello --release-id rel_instance_upgrade_e2e)
upgraded_release="$(php -r '$m = json_decode((string) file_get_contents($argv[1]), true); echo is_array($m) ? ($m["release_id"] ?? "") : "";' \
    "$SERVER/assembly/current.json")"
[ "$upgraded_release" = "rel_instance_upgrade_e2e" ] || fail "实例装配升级后未激活新代次"
release_id="$upgraded_release"
cmp -s "$SERVER/plugin/sand-hello/config/route.php" \
    "$SERVER/assembly/releases/rel_instance_upgrade_e2e/plugin-routes/sand-hello/route.php" \
    || fail "实例升级后的插件 route.php 与装配成员不一致"
cmp -s "$SERVER/plugin/sand-hello/config/route.generated.php" \
    "$SERVER/assembly/releases/rel_instance_upgrade_e2e/plugin-routes/sand-hello/route.generated.php" \
    || fail "实例升级后的插件 route.generated.php 与装配成员不一致"

runtime_digest_before="$(sha256sum \
    "$SERVER/plugin/sandadmin/config/route.generated.php" \
    "$SERVER/plugin/sandadmin/config/plugin-routes.generated.json" \
    "$SERVER/plugin/sandadmin/src/Contract/Generated/PluginHttpInvoker.php" \
    "$SERVER/plugin/sand-hello/config/route.php" \
    "$SERVER/plugin/sand-hello/config/route.generated.php" \
    | sha256sum | awk '{print $1}')"
set +e
rejected_output="$(cd "$TMP/deploy/sandadmin-e2e" && bash tools/upgrade-assembly.sh \
    --signing-command "$TMP/assembly-signer" --signing-key-id official-e2e \
    --managed-plugins sand-hello --release-id rel_over_budget_e2e \
    --max-connections 1 --worker-processes 1 2>&1)"
rejected_code=$?
set -e
[ "$rejected_code" -ne 0 ] || fail "超连接预算的实例升级未被激活门禁拒绝"
printf '%s' "$rejected_output" | grep -q 'CONNECTION_BUDGET_EXCEEDED' \
    || fail "超连接预算拒绝原因缺失：$rejected_output"
runtime_digest_after="$(sha256sum \
    "$SERVER/plugin/sandadmin/config/route.generated.php" \
    "$SERVER/plugin/sandadmin/config/plugin-routes.generated.json" \
    "$SERVER/plugin/sandadmin/src/Contract/Generated/PluginHttpInvoker.php" \
    "$SERVER/plugin/sand-hello/config/route.php" \
    "$SERVER/plugin/sand-hello/config/route.generated.php" \
    | sha256sum | awk '{print $1}')"
[ "$runtime_digest_after" = "$runtime_digest_before" ] || fail "拒绝的实例升级没有恢复原运行期契约产物"
still_release="$(php -r '$m = json_decode((string) file_get_contents($argv[1]), true); echo is_array($m) ? ($m["release_id"] ?? "") : "";' \
    "$SERVER/assembly/current.json")"
[ "$still_release" = "rel_instance_upgrade_e2e" ] || fail "拒绝的实例升级改动了激活指针"

upgraded_set_mode="$(php -r '$d = json_decode((string) file_get_contents($argv[1]), true); echo is_array($d) ? ($d["plugin_set_mode"] ?? "") : "";' \
    "$SERVER/assembly/releases/rel_instance_upgrade_e2e/assembly-manifest.json")"
[ "$upgraded_set_mode" = "instance" ] || fail "实例装配升级后 plugin_set_mode 不是 instance"
upgraded_max_connections="$(php -r '$d = json_decode((string) file_get_contents($argv[1]), true); echo is_array($d) && is_int($d["max_connections"] ?? null) ? $d["max_connections"] : "";' \
    "$SERVER/assembly/releases/rel_instance_upgrade_e2e/assembly-manifest.json")"
[ "$upgraded_max_connections" = "32" ] || fail "实例升级没有按 .env 的运行期优先级读取连接容量"
# 权限位读取兼容 GNU coreutils（stat -c）与 BSD/macOS（stat -f）两套口径。
publish_mode="$(stat -c '%a' "$SERVER/assembly/.publish" 2>/dev/null || stat -f '%Lp' "$SERVER/assembly/.publish")"
[ "$publish_mode" = "555" ] \
    || fail "实例升级后的 .publish 租约目录没有随装配根恢复只读"
echo "PASS 实例插件装配升级：外部签名、验签、原子激活与租约只读收口通过"

# 实例装配也必须能在还没有安装账本的首装形态启动；升级计算容量用的 .env
# 只是构建期输入，启动前移除，防止把测试误跑成“已有配置但数据库缺失”的另一场景。
rm -f "$SERVER/.env"
boot_and_check "实例插件首装启动" "${NO_DB[@]}"
boot_and_check "实例插件首装重启" "${NO_DB[@]}"
echo "OK 发布制品装配端到端通过"
