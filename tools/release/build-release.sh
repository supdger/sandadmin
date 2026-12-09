#!/usr/bin/env bash
# 官方离线发布包构建：复用仓内既有干净构建链，再在 tar 内补入
# release-metadata.json 与 SHA256SUMS，并同步更新 releases.txt/provenance 摘要。
# 用法：tools/release/build-release.sh [版本号] [--package-trust-root <path>]
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
VERSION=""
EXTRA_ARGS=()
while [ "$#" -gt 0 ]; do
    case "$1" in
        --package-trust-root)
            if [ "$#" -lt 2 ]; then
                echo "FAIL --package-trust-root 缺少文件路径" >&2
                exit 2
            fi
            EXTRA_ARGS+=(--package-trust-root "$2")
            shift 2
            ;;
        --self-check)
            echo "FAIL 官方制品构建不支持 --self-check；自检请用 tools/build-release.sh --self-check" >&2
            exit 2
            ;;
        *)
            if [ -n "$VERSION" ]; then
                echo "FAIL 版本号只能传一次" >&2
                exit 2
            fi
            VERSION="$1"
            shift
            ;;
    esac
done
VERSION="${VERSION:-$(git -C "$ROOT" describe --tags --always 2>/dev/null || date +%Y%m%d)}"
PKG="sandadmin-$VERSION"
OUT="$ROOT/dist/$PKG.tar.gz"
TMP="$ROOT/dist/release-pack-$PKG"

bash "$ROOT/tools/build-release.sh" "$VERSION" "${EXTRA_ARGS[@]}"

rm -rf "$TMP"
mkdir -p "$TMP"
tar -xzf "$OUT" -C "$TMP"
SRC="$TMP/$PKG"
if [ ! -f "$SRC/LICENSE" ] || [ ! -f "$SRC/NOTICE" ]; then
    echo "FAIL 基础制品缺少 LICENSE 或 NOTICE" >&2
    exit 1
fi
# 官方包按最严口径：任何真实 .env 都不进包（.env.example 模板保留）。
find "$SRC" -type f -name .env -delete
# 这些是构建期工具与发布流程说明，运行时不用；其中对调试/mock 机制的文字说明
# 会被最严洁净度扫描命中，官方离线包物理移除。
rm -f "$SRC/web/eslint.config.js" "$SRC/web/README.md" "$SRC/web/vite.config.ts" "$SRC/RELEASE-CHECKLIST.md"

COMMIT="$(git -C "$ROOT" rev-parse HEAD 2>/dev/null || echo unknown)"
BRANCH="$(git -C "$ROOT" rev-parse --abbrev-ref HEAD 2>/dev/null || echo unknown)"
BUILT_AT="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
export VERSION COMMIT BRANCH BUILT_AT
php -r '
$metadata = [
    "format" => 1,
    "name" => "sandadmin",
    "version" => getenv("VERSION"),
    "license" => "MIT",
    "notice" => "NOTICE",
    "source" => ["commit" => getenv("COMMIT"), "branch" => getenv("BRANCH")],
    "built_time" => getenv("BUILT_AT"),
];
$json = json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
if (!is_string($json) || file_put_contents($argv[1], $json . "\n") === false) {
    fwrite(STDERR, "FAIL release-metadata.json 写入失败\n");
    exit(1);
}
' "$SRC/release-metadata.json"

php -r '
$root = $argv[1];
$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
);
$paths = [];
foreach ($iterator as $file) {
    if (!$file instanceof SplFileInfo || !$file->isFile() || $file->isLink()) {
        continue;
    }
    $path = $file->getPathname();
    $rel = substr($path, strlen($root) + 1);
    if ($rel === "SHA256SUMS") {
        continue;
    }
    $paths[] = "./" . str_replace(DIRECTORY_SEPARATOR, "/", $rel);
}
sort($paths, SORT_STRING);
$lines = [];
foreach ($paths as $path) {
    $full = $root . "/" . substr($path, 2);
    $lines[] = hash_file("sha256", $full) . "  " . $path;
}
if (file_put_contents($root . "/SHA256SUMS", implode("\n", $lines) . "\n") === false) {
    fwrite(STDERR, "FAIL SHA256SUMS 写入失败\n");
    exit(1);
}
' "$SRC"

NEW_OUT="$OUT.new"
rm -f "$NEW_OUT"
if tar --help 2>/dev/null | grep -q -- '--sort=name'; then
    tar --sort=name --owner=0 --group=0 --numeric-owner -czf "$NEW_OUT" -C "$TMP" "$PKG"
else
    COPYFILE_DISABLE=1 tar -czf "$NEW_OUT" -C "$TMP" "$PKG"
fi
mv "$NEW_OUT" "$OUT"
rm -rf "$TMP"

SHA256="$(php -r 'echo hash_file("sha256", $argv[1]);' "$OUT")"
export OUT SHA256 VERSION PKG
php -r '
$file = $argv[1];
$artifact = $argv[2];
if (!is_file($file)) {
    exit(0);
}
$data = json_decode((string) file_get_contents($file), true);
if (!is_array($data) || !isset($data["subjects"]) || !is_array($data["subjects"])) {
    exit(0);
}
foreach ($data["subjects"] as $index => $subject) {
    if (is_array($subject) && ($subject["name"] ?? null) === basename($artifact)) {
        $data["subjects"][$index]["digest"] = ["sha256" => hash_file("sha256", $artifact)];
    }
}
$json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
if (!is_string($json) || file_put_contents($file, $json . "\n") === false) {
    fwrite(STDERR, "FAIL provenance 摘要更新失败\n");
    exit(1);
}
' "$ROOT/dist/$PKG.provenance.json" "$OUT"

php -r '
$file = $argv[1];
$line = getenv("VERSION") . "\t" . getenv("PKG") . ".tar.gz\t" . getenv("SHA256") . "\t" . gmdate("Y-m-d\\TH:i:s\\Z");
$rows = is_file($file) ? file($file, FILE_IGNORE_NEW_LINES) : [];
if (!is_array($rows)) {
    $rows = [];
}
$done = false;
foreach ($rows as $index => $row) {
    $parts = explode("\t", $row);
    if (($parts[0] ?? null) === getenv("VERSION")) {
        $rows[$index] = $line;
        $done = true;
    }
}
if (!$done) {
    $rows[] = $line;
}
if (file_put_contents($file, implode("\n", array_filter($rows, static fn ($row) => $row !== "")) . "\n") === false) {
    fwrite(STDERR, "FAIL releases.txt 更新失败\n");
    exit(1);
}
' "$ROOT/dist/releases.txt"

echo "OK $OUT"
echo "sha256 $SHA256"
