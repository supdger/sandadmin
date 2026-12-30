#!/usr/bin/env bash
# 正式出包并发与中断恢复端到端测试：真实调用 tools/build-release.sh（非 --self-check），
# 定向输出到临时 --dist 目录，覆盖：
# 1. 基线版本 v1.0.0 正式出包；
# 2. 同版本 v1.1.0 并发正式出包（隔离构建目录 + 串行提交 + 制品配对 + 回退校验）；
# 3. 对 previous 指向的 v1.0.0 发起重发并在更新登记前注入中断，验证旧版完好且回退校验仍通过；
# 4. 只给建置脚本发终止信号时同步取消发布子进程，取消后不得提交正式制品。
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
TMP_DIST="$(mktemp -d -t sandadmin-official-e2e.XXXXXX)"
trap 'rm -rf "$TMP_DIST"' EXIT

# 编译装配正式出包 fail-closed 要求显式签名接口；测试用一次性 Ed25519 密钥
# 走同一外部签名命令路径，密钥只留在临时目录，不进制品。
php -r '
require $argv[3];
$pair = sodium_crypto_sign_keypair();
$public = sodium_crypto_sign_publickey($pair);
file_put_contents($argv[1], base64_encode(sodium_crypto_sign_secretkey($pair)));
file_put_contents($argv[2], json_encode(["version" => 1, "keys" => [["kid" => "official-e2e", "alg" => "Ed25519",
    "public_key" => base64_encode($public), "fingerprint" => Sandadmin\Module\Package\PackageTrustKey::fingerprintFor($public)]],
    "revoked_kids" => []]));
' "$TMP_DIST/sign.key" "$TMP_DIST/trust.json" "$ROOT/server/plugin/sandadmin/src/Module/Package/PackageTrustKey.php"
cat >"$TMP_DIST/assembly-signer" <<'PHP'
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
sed "s|__KEY_FILE__|$TMP_DIST/sign.key|g" "$TMP_DIST/assembly-signer" >"$TMP_DIST/assembly-signer.tmp"
mv "$TMP_DIST/assembly-signer.tmp" "$TMP_DIST/assembly-signer"
chmod 0700 "$TMP_DIST/assembly-signer"
SIGN_ARGS=(--package-trust-root "$TMP_DIST/trust.json" \
    --assembly-signing-command "$TMP_DIST/assembly-signer" --assembly-signing-key-id official-e2e)

echo "== [1/3] 正式出包基线版本 v1.0.0"
bash "$ROOT/tools/build-release.sh" v1.0.0 --dist "$TMP_DIST" "${SIGN_ARGS[@]}"
V1_ARCHIVE_SHA="$(shasum -a 256 "$TMP_DIST/sandadmin-v1.0.0.tar.gz" | awk '{print $1}')"
V1_SBOM_SHA="$(shasum -a 256 "$TMP_DIST/sandadmin-v1.0.0.sbom.json" | awk '{print $1}')"

echo "== [2/3] 同版本 v1.1.0 并发正式出包"
LOG_A="$TMP_DIST/build-a.log"
LOG_B="$TMP_DIST/build-b.log"
SAND_RELEASE_PUBLISH_HOLD_LOCK_MS=200 bash "$ROOT/tools/build-release.sh" v1.1.0 --dist "$TMP_DIST" "${SIGN_ARGS[@]}" >"$LOG_A" 2>&1 &
PID_A=$!
SAND_RELEASE_PUBLISH_HOLD_LOCK_MS=50 bash "$ROOT/tools/build-release.sh" v1.1.0 --dist "$TMP_DIST" "${SIGN_ARGS[@]}" >"$LOG_B" 2>&1 &
PID_B=$!

CODE_A=0
CODE_B=0
wait "$PID_A" || CODE_A=$?
wait "$PID_B" || CODE_B=$?
if [ "$CODE_A" -ne 0 ] || [ "$CODE_B" -ne 0 ]; then
    echo "FAIL 同版本并发正式出包失败（A=$CODE_A, B=$CODE_B）" >&2
    cat "$LOG_A" >&2
    cat "$LOG_B" >&2
    exit 1
fi

# 校验 v1.1.0 归档、清单、provenance、SBOM 与 releases.txt 严格配对
php "$ROOT/tools/check-release-artifact.php" \
    --artifact="$TMP_DIST/sandadmin-v1.1.0.tar.gz" \
    --strip-manifest="$ROOT/tools/dev-only-paths.txt" \
    --release-manifest="$TMP_DIST/sandadmin-v1.1.0.release-manifest.json"
php -r '
$dist = $argv[1];
$pkg = "sandadmin-v1.1.0";
$archiveSha = hash_file("sha256", "{$dist}/{$pkg}.tar.gz");
$sbomSha = hash_file("sha256", "{$dist}/{$pkg}.sbom.json");
$manifestSha = hash_file("sha256", "{$dist}/{$pkg}.release-manifest.json");
$prov = json_decode((string) file_get_contents("{$dist}/{$pkg}.provenance.json"), true);
$subjects = [];
foreach ($prov["subjects"] ?? [] as $s) {
    $subjects[$s["name"]] = $s["digest"]["sha256"];
}
if (($subjects["{$pkg}.tar.gz"] ?? null) !== $archiveSha
    || ($subjects["{$pkg}.sbom.json"] ?? null) !== $sbomSha
    || ($subjects["{$pkg}.release-manifest.json"] ?? null) !== $manifestSha) {
    fwrite(STDERR, "FAIL 并发出包后归档与元数据 sha256 不配对\n");
    exit(1);
}
$lines = file("{$dist}/releases.txt", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
if (count($lines) !== 3) {
    fwrite(STDERR, "FAIL releases.txt 行数异常：" . count($lines) . "\n");
    exit(1);
}
$last = preg_split("/\s+/", trim(end($lines)));
if (($last[0] ?? "") !== "v1.1.0" || ($last[2] ?? "") !== $archiveSha) {
    fwrite(STDERR, "FAIL releases.txt 最后一条登记与归档 sha256 不一致\n");
    exit(1);
}
echo "PASS 同版本并发正式出包制品与元数据配对一致\n";
' "$TMP_DIST"

bash "$ROOT/tools/rollback-release.sh" --dist "$TMP_DIST"

echo "== [3/3] 模拟更新校验和登记前发布中断，验证旧版与回退有效"
set +e
SAND_RELEASE_PUBLISH_FAIL_AFTER=after-manifest bash "$ROOT/tools/build-release.sh" v1.0.0 --dist "$TMP_DIST" "${SIGN_ARGS[@]}" >"$TMP_DIST/interrupt.log" 2>&1
INT_CODE=$?
set -e
if [ "$INT_CODE" -eq 0 ]; then
    echo "FAIL 注入发布中断后未非零退出" >&2
    exit 1
fi

AFTER_ARCHIVE_SHA="$(shasum -a 256 "$TMP_DIST/sandadmin-v1.0.0.tar.gz" | awk '{print $1}')"
AFTER_SBOM_SHA="$(shasum -a 256 "$TMP_DIST/sandadmin-v1.0.0.sbom.json" | awk '{print $1}')"
if [ "$AFTER_ARCHIVE_SHA" != "$V1_ARCHIVE_SHA" ] || [ "$AFTER_SBOM_SHA" != "$V1_SBOM_SHA" ]; then
    echo "FAIL 发布中断后旧版 v1.0.0 制品或 SBOM 未恢复原样" >&2
    exit 1
fi
if [ -d "$TMP_DIST/.release-txn" ]; then
    echo "FAIL 发布中断回滚后仍残留 .release-txn 目录" >&2
    exit 1
fi

bash "$ROOT/tools/rollback-release.sh" --dist "$TMP_DIST"
php "$ROOT/tools/check-release-artifact.php" \
    --artifact="$TMP_DIST/sandadmin-v1.0.0.tar.gz" \
    --strip-manifest="$ROOT/tools/dev-only-paths.txt" \
    --release-manifest="$TMP_DIST/sandadmin-v1.0.0.release-manifest.json"

echo "== [4/5] 隔离自检输出，确保不覆盖合法版本 v1.0.0-self-check 的正式元数据"
bash "$ROOT/tools/build-release.sh" v1.0.0-self-check --dist "$TMP_DIST" "${SIGN_ARGS[@]}"
SC_ARCHIVE_SHA="$(shasum -a 256 "$TMP_DIST/sandadmin-v1.0.0-self-check.tar.gz" | awk '{print $1}')"
SC_SBOM_SHA="$(shasum -a 256 "$TMP_DIST/sandadmin-v1.0.0-self-check.sbom.json" | awk '{print $1}')"
SC_PROV_SHA="$(shasum -a 256 "$TMP_DIST/sandadmin-v1.0.0-self-check.provenance.json" | awk '{print $1}')"
SC_MANIFEST_SHA="$(shasum -a 256 "$TMP_DIST/sandadmin-v1.0.0-self-check.release-manifest.json" | awk '{print $1}')"
SC_RELEASES_SHA="$(shasum -a 256 "$TMP_DIST/releases.txt" | awk '{print $1}')"

bash "$ROOT/tools/build-release.sh" v1.0.0 --self-check --dist "$TMP_DIST" "${SIGN_ARGS[@]}"

if [ ! -s "$TMP_DIST/self-check/sandadmin-v1.0.0.sbom.json" ] \
    || [ ! -s "$TMP_DIST/self-check/sandadmin-v1.0.0.provenance.json" ] \
    || [ ! -s "$TMP_DIST/self-check/sandadmin-v1.0.0.release-manifest.json" ]; then
    echo "FAIL 自检未在隔离目录 dist/self-check/ 产出完整元数据" >&2
    exit 1
fi
if [ "$(shasum -a 256 "$TMP_DIST/sandadmin-v1.0.0-self-check.tar.gz" | awk '{print $1}')" != "$SC_ARCHIVE_SHA" ] \
    || [ "$(shasum -a 256 "$TMP_DIST/sandadmin-v1.0.0-self-check.sbom.json" | awk '{print $1}')" != "$SC_SBOM_SHA" ] \
    || [ "$(shasum -a 256 "$TMP_DIST/sandadmin-v1.0.0-self-check.provenance.json" | awk '{print $1}')" != "$SC_PROV_SHA" ] \
    || [ "$(shasum -a 256 "$TMP_DIST/sandadmin-v1.0.0-self-check.release-manifest.json" | awk '{print $1}')" != "$SC_MANIFEST_SHA" ] \
    || [ "$(shasum -a 256 "$TMP_DIST/releases.txt" | awk '{print $1}')" != "$SC_RELEASES_SHA" ]; then
    echo "FAIL 自检覆盖了正式版本 v1.0.0-self-check 的制品、元数据或登记" >&2
    exit 1
fi

echo "== [5/5] 排队等锁与提交中收 SIGTERM 均须同步取消发布子进程"
LOCK_HOLDER_LOG="$TMP_DIST/lock-holder.log"
php -r '
$fp = fopen($argv[1] . "/.release.lock", "c+");
if (!$fp || !flock($fp, LOCK_EX)) { exit(1); }
file_put_contents($argv[1] . "/.lock-held", "1");
sleep(120);
' "$TMP_DIST" >"$LOCK_HOLDER_LOG" 2>&1 &
LOCK_HOLDER_PID=$!
for _ in $(seq 1 100); do
    if [ -f "$TMP_DIST/.lock-held" ]; then
        break
    fi
    sleep 0.05
done
if [ ! -f "$TMP_DIST/.lock-held" ]; then
    echo "FAIL 测试锁持有进程未就绪" >&2
    kill "$LOCK_HOLDER_PID" 2>/dev/null || true
    exit 1
fi

TERM_LOG="$TMP_DIST/cancel-term.log"
bash "$ROOT/tools/build-release.sh" v3.0.0 --dist "$TMP_DIST" "${SIGN_ARGS[@]}" >"$TERM_LOG" 2>&1 &
TERM_PID=$!
TERM_PUBLISH_PID=""
for _ in $(seq 1 360); do
    TERM_PUBLISH_PID="$(pgrep -P "$TERM_PID" -f 'tools/publish-release\.php' | head -n 1 || true)"
    if [ -n "$TERM_PUBLISH_PID" ]; then
        break
    fi
    if ! kill -0 "$TERM_PID" 2>/dev/null; then
        echo "FAIL 排队取消测试的建置脚本提前退出" >&2
        cat "$TERM_LOG" >&2
        kill "$LOCK_HOLDER_PID" 2>/dev/null || true
        exit 1
    fi
    sleep 0.5
done
if [ -z "$TERM_PUBLISH_PID" ]; then
    echo "FAIL 排队取消测试等待发布子进程超时" >&2
    cat "$TERM_LOG" >&2
    kill "$LOCK_HOLDER_PID" 2>/dev/null || true
    exit 1
fi
kill -TERM "$TERM_PID"
TERM_CANCEL_CODE=0
wait "$TERM_PID" || TERM_CANCEL_CODE=$?
kill "$LOCK_HOLDER_PID" 2>/dev/null || true
wait "$LOCK_HOLDER_PID" 2>/dev/null || true
rm -f "$TMP_DIST/.lock-held"
if [ "$TERM_CANCEL_CODE" -ne 143 ]; then
    echo "FAIL 建置脚本排队 SIGTERM 取消退出码异常：$TERM_CANCEL_CODE" >&2
    cat "$TERM_LOG" >&2
    exit 1
fi
if kill -0 "$TERM_PUBLISH_PID" 2>/dev/null; then
    echo "FAIL 排队 SIGTERM 取消后发布子进程仍在运行" >&2
    exit 1
fi
if [ -e "$TMP_DIST/sandadmin-v3.0.0.tar.gz" ] || grep -q '^v3\.0\.0[[:space:]]' "$TMP_DIST/releases.txt"; then
    echo "FAIL 排队 SIGTERM 取消后仍提交正式制品或登记" >&2
    exit 1
fi

CANCEL_LOG="$TMP_DIST/cancel.log"
SAND_RELEASE_PUBLISH_HOLD_LOCK_MS=2000 bash "$ROOT/tools/build-release.sh" v3.1.0 --dist "$TMP_DIST" "${SIGN_ARGS[@]}" >"$CANCEL_LOG" 2>&1 &
CANCEL_PID=$!
PUBLISH_READY=0
for _ in $(seq 1 360); do
    if pgrep -P "$CANCEL_PID" -f 'tools/publish-release\.php' >/dev/null 2>&1; then
        PUBLISH_READY=1
        break
    fi
    if ! kill -0 "$CANCEL_PID" 2>/dev/null; then
        echo "FAIL 取消测试的建置脚本在进入发布前提前退出" >&2
        cat "$CANCEL_LOG" >&2
        exit 1
    fi
    sleep 0.5
done
if [ "$PUBLISH_READY" -ne 1 ]; then
    echo "FAIL 取消测试等待发布子进程超时" >&2
    cat "$CANCEL_LOG" >&2
    exit 1
fi
kill -TERM "$CANCEL_PID"
CANCEL_CODE=0
wait "$CANCEL_PID" || CANCEL_CODE=$?
if [ "$CANCEL_CODE" -ne 143 ]; then
    echo "FAIL 建置脚本取消退出码异常：$CANCEL_CODE" >&2
    cat "$CANCEL_LOG" >&2
    exit 1
fi
if [ -e "$TMP_DIST/sandadmin-v3.1.0.tar.gz" ]; then
    echo "FAIL 取消后仍提交正式归档" >&2
    exit 1
fi
if [ -f "$TMP_DIST/releases.txt" ] && grep -q '^v3\.1\.0[[:space:]]' "$TMP_DIST/releases.txt"; then
    echo "FAIL 取消后仍写入发行登记" >&2
    exit 1
fi
if [ -d "$TMP_DIST/.release-txn" ]; then
    echo "FAIL 取消后残留未完成发行事务" >&2
    exit 1
fi

echo "PASS 正式出包并发、自检隔离、中断恢复与取消端到端测试全部通过"
