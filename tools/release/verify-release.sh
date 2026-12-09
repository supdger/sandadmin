#!/usr/bin/env bash
# 官方离线发布包完整性校验：
#   tools/release/verify-release.sh dist/sandadmin-<版本>.tar.gz
# 校验包结构、版本元信息、LICENSE/NOTICE、敏感文件/调试残余/mock 测试产物
# 以及包内 SHA256SUMS 全覆盖清单。
set -euo pipefail

if [ "$#" -ne 1 ]; then
    echo "用法：$0 <sandadmin-version.tar.gz>" >&2
    exit 2
fi
ARTIFACT="$1"
if [ ! -f "$ARTIFACT" ]; then
    echo "FAIL 发布包不存在：$ARTIFACT" >&2
    exit 1
fi
command -v sha256sum >/dev/null 2>&1 || { echo "FAIL 缺少 sha256sum" >&2; exit 1; }

TMP="$(mktemp -d /tmp/sandadmin-verify.XXXXXX)"
trap 'rm -rf "$TMP"' EXIT
tar -tzf "$ARTIFACT" > "$TMP/files.txt"
ROOT_COUNT="$(cut -d/ -f1 "$TMP/files.txt" | sort -u | wc -l | tr -d ' ')"
if [ "$ROOT_COUNT" != "1" ]; then
    echo "FAIL 发布包顶层目录不唯一" >&2
    exit 1
fi
PKG="$(head -n 1 "$TMP/files.txt" | cut -d/ -f1)"
if [[ ! "$PKG" =~ ^sandadmin-.+$ ]]; then
    echo "FAIL 发布包顶层目录命名非法：$PKG" >&2
    exit 1
fi
tar -xzf "$ARTIFACT" -C "$TMP"
SRC="$TMP/$PKG"

for file in LICENSE NOTICE release-metadata.json SHA256SUMS server/build-manifest.json server/public/index.html server/vendor/autoload.php; do
    if [ ! -f "$SRC/$file" ]; then
        echo "FAIL 发布包缺少必需文件：$file" >&2
        exit 1
    fi
done

php -r '
$file = $argv[1];
$data = json_decode((string) file_get_contents($file), true);
if (!is_array($data) || ($data["format"] ?? null) !== 1 || ($data["name"] ?? null) !== "sandadmin" || ($data["license"] ?? null) !== "MIT" || !is_string($data["version"] ?? null) || !is_string($data["built_time"] ?? null)) {
    fwrite(STDERR, "FAIL release-metadata.json 元信息非法\n");
    exit(1);
}
echo "PASS 版本元信息有效（" . $data["version"] . "，MIT）\n";
' "$SRC/release-metadata.json"

php -r '
$file = $argv[1];
$data = json_decode((string) file_get_contents($file), true);
if (!is_array($data) || ($data["build_kind"] ?? null) !== "compiled") {
    fwrite(STDERR, "FAIL server/build-manifest.json 不是 compiled\n");
    exit(1);
}
echo "PASS 构建清单为 compiled\n";
' "$SRC/server/build-manifest.json"

SENSITIVE="$(find "$SRC" \
    \( -name .git -o -name .env -o -name '.env.local' -o -name '.env.production' -o -name '*.key' -o -name '*.pem' -o -name '*.p12' \) \
    -print | sed "s#^$SRC/##")"
if [ -n "$SENSITIVE" ]; then
    echo "FAIL 敏感文件残留：" >&2
    echo "$SENSITIVE" >&2
    exit 1
fi
echo "PASS 敏感文件 0"

MSW_NAME='mock''Service''Worker.js'
TEST_LEFT="$(find "$SRC" \
    \( -path '*/tests/*' -o -path '*/test/*' -o -path '*/fixtures/*' -o -path '*/fixture/*' -o -path '*/__tests__/*' \
       -o -name '*.test.*' -o -name '*.spec.*' -o -name "$MSW_NAME" -o -path '*/mocks/*' \) \
    -print | sed "s#^$SRC/##" | head -n 50)"
if [ -n "$TEST_LEFT" ]; then
    echo "FAIL 测试或 mock 产物残留：" >&2
    echo "$TEST_LEFT" >&2
    exit 1
fi
echo "PASS 测试/mock 产物 0"

DEBUG_PATTERN='SAND''-DEV|dev''-login|dev''Enter|dev''Surface|mock''Service''Worker'
DEBUG_LEFT="$(grep -R -I -l -E "$DEBUG_PATTERN" "$SRC" 2>/dev/null | sed "s#^$SRC/##" | head -n 50 || true)"
if [ -n "$DEBUG_LEFT" ]; then
    echo "FAIL 调试残余：" >&2
    echo "$DEBUG_LEFT" >&2
    exit 1
fi
echo "PASS 调试残余 0"

COUNT="$(wc -l < "$SRC/SHA256SUMS" | tr -d ' ')"
if [ "$COUNT" -lt 100 ]; then
    echo "FAIL SHA256SUMS 覆盖文件过少：$COUNT" >&2
    exit 1
fi
if ! (cd "$SRC" && sha256sum -c --quiet SHA256SUMS > "$TMP/sha256-pass.txt" 2> "$TMP/sha256-error.txt"); then
    echo "FAIL SHA-256 校验不通过：" >&2
    cat "$TMP/sha256-error.txt" >&2
    exit 1
fi
echo "PASS SHA-256 校验通过（$COUNT 个文件）"

ARCHIVE_SHA="$(sha256sum "$ARTIFACT" | awk '{print $1}')"
echo "PASS 包文件 sha256：$ARCHIVE_SHA"
echo "OK 发布包校验通过：$ARTIFACT"
