#!/usr/bin/env bash
# 生产发布包构建：git archive 干净导出 HEAD → 按 tools/dev-only-paths.txt
# 物理剔除开发专用代码并把 server/build-manifest.json 改写为 compiled →
# server 下 composer install --no-dev → 第三方测试文件与 vendor 非运行文件剔除 → vendor 按
# tools/strip-vendor-extra.php 名单剔除非运行文件（tests/docs/示例/CI
# 元信息，autoload 覆盖路径豁免）→ admin-web/ 前端构建并把 dist 并入
# server/public → 生成已签名的不可变装配并原子激活 → 自检 → 打 tar.gz。
#
#   tools/build-release.sh [版本号] [--self-check] [--package-trust-root <path>] [--dist <dir>]
#       [--assembly-signing-command <signtool> --assembly-signing-key-id <kid>]
#       [--assembly-signing-key-file <path> --assembly-signing-key-id <kid>]
#       [--assembly-managed-plugins <csv>|--assembly-managed-plugins-from-ledger]
#       [--assembly-plugin-package <signed.zip>]...
#
# 编译制品启动时只认已签名的装配。正式出包优先走外部签名命令：构建进程只交
# 待签载荷，不接触生产私钥本体；kid 对应公钥必须在制品信任根内。
# --assembly-signing-key-file 只作本地演练/应急兼容入口，私钥只读取、不进包。
# --self-check 不给签名接口时用一次性临时密钥。
# 默认产 host_baseline 零插件装配；显式受管插件集合或 --assembly-managed-plugins-from-ledger
# 改产 instance 签名装配。账本模式只把原工作树 .env/环境变量当构建期数据库
# 输入，读取插件清单后立刻转为显式集合，不把 .env 或密钥复制进制品。
# 受管插件代码要么已随发布源码树进入 git archive 导出，要么用
# --assembly-plugin-package 传入已签名离线 zip；zip 验签先于解包，签名侧车固定
# 为 <zip>.sig，zip 和签名都不进制品。缺省不解包目录、不扫描目录猜测。
# --self-check 跑完整剔除链与全部自检断言但不打 tar.gz、不产出制品，
# 供 CI 快档复用本脚本做发布门禁。
# 打出的包追加登记进 dist/releases.txt（版本号、包名、sha256、构建时间，
# 一行一版），并配套发布权威文件清单（全量文件 + sha256 + 开发期 CRUD MCP
# 零残留校验声明）；同时维护 dist/previous 记录上一版版本号，供
# tools/rollback-release.sh 取回退目标；旧包不清理，至少保留上一版。
# 版本号默认取 git describe --tags --always（在标签上即纯版本号）。
# vendor 打进包里：发布形态是开箱即用的编译制品（skill：生产环境不安装、
# 不编译），--no-dev 保证 phpunit/phpstan 等开发依赖不进包。
# 可重复且可并发执行：每次在隔离临时目录构建，由 tools/publish-release.php 持锁串行提交整套制品与登记。
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DIST="$ROOT/dist"
SELF_CHECK=0
VERSION=""
TRUST_ROOT=""
SIGNING_KEY=""
SIGNING_KID=""
SIGNING_COMMAND=""
ASSEMBLY_MANAGED_PLUGINS=""
ASSEMBLY_MANAGED_EXPLICIT=0
ASSEMBLY_MANAGED_FROM_LEDGER=0
ASSEMBLY_PLUGIN_PACKAGES=()
while [ "$#" -gt 0 ]; do
    case "$1" in
        --self-check)
            SELF_CHECK=1
            shift
            ;;
        --package-trust-root)
            if [ "$#" -lt 2 ]; then
                echo "FAIL --package-trust-root 缺少文件路径" >&2
                exit 2
            fi
            TRUST_ROOT="$2"
            shift 2
            ;;
        --dist)
            if [ "$#" -lt 2 ]; then
                echo "FAIL --dist 缺少目录路径" >&2
                exit 2
            fi
            DIST="$2"
            shift 2
            ;;
        --assembly-plugin-package)
            if [ "$#" -lt 2 ]; then
                echo "FAIL $1 缺少参数值" >&2
                exit 2
            fi
            ASSEMBLY_PLUGIN_PACKAGES+=("$2")
            shift 2
            ;;
        --assembly-managed-plugins|--assembly-managed-plugins-from-ledger)
            if [ "$1" = "--assembly-managed-plugins-from-ledger" ]; then
                ASSEMBLY_MANAGED_FROM_LEDGER=1
                shift
            else
                if [ "$#" -lt 2 ]; then
                    echo "FAIL $1 缺少参数值" >&2
                    exit 2
                fi
                ASSEMBLY_MANAGED_PLUGINS="$2"
                ASSEMBLY_MANAGED_EXPLICIT=1
                shift 2
            fi
            ;;
        --assembly-signing-key-file|--assembly-signing-key-id|--assembly-signing-command)
            if [ "$#" -lt 2 ]; then
                echo "FAIL $1 缺少参数值" >&2
                exit 2
            fi
            if [ "$1" = "--assembly-signing-key-file" ]; then
                SIGNING_KEY="$2"
            elif [ "$1" = "--assembly-signing-command" ]; then
                SIGNING_COMMAND="$2"
            else
                SIGNING_KID="$2"
            fi
            shift 2
            ;;
        *)
            VERSION="$1"
            shift
            ;;
    esac
done
if [ -n "$SIGNING_KEY" ] && [ -n "$SIGNING_COMMAND" ]; then
    echo "FAIL --assembly-signing-key-file 与 --assembly-signing-command 只能二选一" >&2
    exit 2
fi
if [ "$ASSEMBLY_MANAGED_FROM_LEDGER" = "1" ] && [ "$ASSEMBLY_MANAGED_EXPLICIT" = "1" ]; then
    echo "FAIL --assembly-managed-plugins 与 --assembly-managed-plugins-from-ledger 只能二选一" >&2
    exit 2
fi
if [ "$ASSEMBLY_MANAGED_EXPLICIT" = "1" ] && [ -z "$ASSEMBLY_MANAGED_PLUGINS" ]; then
    echo "FAIL --assembly-managed-plugins 缺少插件清单" >&2
    exit 2
fi
if [ "${#ASSEMBLY_PLUGIN_PACKAGES[@]}" -gt 0 ]; then
    for package in "${ASSEMBLY_PLUGIN_PACKAGES[@]}"; do
        if [ ! -f "$package" ]; then
            echo "FAIL 受管插件包不存在：$package" >&2
            exit 2
        fi
        if [ ! -f "$package.sig" ]; then
            echo "FAIL 受管插件包缺少分离签名：$package.sig" >&2
            exit 2
        fi
    done
fi
if [ -n "$SIGNING_KEY$SIGNING_COMMAND" ] || [ -n "$SIGNING_KID" ] || [ "$SELF_CHECK" = "0" ]; then
    if { [ ! -f "$SIGNING_KEY" ] && [ -z "$SIGNING_COMMAND" ]; } || [ -z "$SIGNING_KID" ]; then
        echo "FAIL 出包需要装配外部签名接口：--assembly-signing-command <signtool> --assembly-signing-key-id <kid>（本地演练可用 --assembly-signing-key-file）" >&2
        exit 2
    fi
fi
VERSION="${VERSION:-$(git -C "$ROOT" describe --tags --always 2>/dev/null || date +%Y%m%d)}"
PKG="sandadmin-$VERSION"
mkdir -p "$DIST"
WORK="$(mktemp -d "$DIST/.build-$PKG.XXXXXX")"
OUT="$DIST/$PKG.tar.gz"
TMP_RELEASE_DIR=""
PUBLISH_PID=""
cleanup_build_dirs() {
    if [ -n "${TMP_RELEASE_DIR:-}" ] && [ -d "$TMP_RELEASE_DIR" ]; then
        rm -rf "$TMP_RELEASE_DIR"
    fi
    # 失败的上一轮可能已把随包装配固化成只读；清理构建临时树前先恢复属主写权限。
    if [ -n "${WORK:-}" ] && [ -d "$WORK/$PKG/server/assembly" ]; then
        chmod -R u+w "$WORK/$PKG/server/assembly" 2>/dev/null || true
    fi
    if [ -n "${WORK:-}" ] && [ -d "$WORK" ]; then
        rm -rf "$WORK"
    fi
}
handle_build_signal() {
    local status="$1"
    if [ -n "${PUBLISH_PID:-}" ] && kill -0 "$PUBLISH_PID" 2>/dev/null; then
        # 非交互 shell 后台子进程默认忽略 SIGINT；统一向发布子进程发送 SIGTERM，
        # 确保无论处于启动窗口、排队等锁还是提交阶段都能立即中止并回滚。
        kill -s TERM "$PUBLISH_PID" 2>/dev/null || true
        wait "$PUBLISH_PID" 2>/dev/null || true
        PUBLISH_PID=""
    fi
    cleanup_build_dirs
    exit "$status"
}
trap 'cleanup_build_dirs' EXIT
trap 'handle_build_signal 130' INT
trap 'handle_build_signal 143' TERM
trap 'handle_build_signal 129' HUP

echo "== 1/9 导出 HEAD 到 $WORK"
git -C "$ROOT" archive --format=tar "--prefix=$PKG/" HEAD | tar -x -C "$WORK"
SRC="$WORK/$PKG"

echo "== 2/9 校验并注入插件签名信任根，剔除开发专用代码并标记编译制品"
if [ -n "$TRUST_ROOT" ]; then
    php "$ROOT/tools/package-trust-root-check.php" "$TRUST_ROOT" --require-official
    cp "$TRUST_ROOT" "$SRC/server/plugin/sandadmin/config/package-trust-root.json"
    chmod 0644 "$SRC/server/plugin/sandadmin/config/package-trust-root.json"
    echo "PASS 已注入受控插件签名信任根"
else
    php "$ROOT/tools/package-trust-root-check.php" "$SRC/server/plugin/sandadmin/config/package-trust-root.json"
    echo "WARN 未指定 --package-trust-root，制品信任根不含正式官方公钥，官方签名包将 fail-closed"
fi
php "$ROOT/tools/strip-dev.php" "$SRC"
printf '%s\n' '{"build_kind":"compiled"}' > "$SRC/server/build-manifest.json"

echo "== 3/9 composer install --no-dev --optimize-autoloader"
# 框架与 webman/console 的安装骨架在部分环境会覆盖 server/start.php、server/webman；
# 先保住仓内入口，composer 结束后立即恢复，否则制品会丢失启动前的装配校验、安装命令
# 预检分流与外置布局引导。
cp -p "$SRC/server/webman" "$WORK/sand-webman"
cp -p "$SRC/server/start.php" "$WORK/sand-start.php"
( cd "$SRC/server" && composer install --no-dev --optimize-autoloader --no-interaction )
cp -p "$WORK/sand-webman" "$SRC/server/webman"
cp -p "$WORK/sand-start.php" "$SRC/server/start.php"
rm -f "$WORK/sand-webman" "$WORK/sand-start.php"

# 骨架发布脚本会回填 windows.php、插件前端测试文件等，需按清单宽容复剔
php "$ROOT/tools/strip-dev.php" "$SRC" --reapply
# 契约内的独立 dev MCP 工具与 mcp:dev scope 已由哨兵从 openapi.yaml 剔除；
# vendor 就绪后在制品内重跑契约构建，让 PHP/TS 注册表按生产契约重生成。
( cd "$SRC" && php tools/contract-build )
# contract-build 会按开发态全量产物重新铺测试骨架；复剔后再进 vendor/前端剔除链。
php "$ROOT/tools/strip-dev.php" "$SRC" --reapply

ASSEMBLY_PACKAGE_PLUGINS=""
if [ "${#ASSEMBLY_PLUGIN_PACKAGES[@]}" -gt 0 ]; then
    echo "== 4/9 前置：验签并注入受管插件离线包"
    # 在最终 dump-autoload 与前端收集前落位；zip/签名侧车只作输入，不进制品。
    ASSEMBLY_PACKAGE_PLUGINS="$(php "$ROOT/tools/release-plugin-unpack.php" --src "$SRC" "${ASSEMBLY_PLUGIN_PACKAGES[@]}")"
fi

echo "== 4/9 剔除第三方测试文件与 vendor 非运行文件"
# 第三方包自带的测试文件（*.test.*、*.spec.*、__tests__、前端载荷内 tests/）
php "$ROOT/tools/strip-vendor-tests.php" "$SRC"
# vendor 非运行文件：tests/docs/示例/CI 元信息等按名单剔除，autoload 覆盖路径豁免
php "$ROOT/tools/strip-vendor-extra.php" "$SRC"
# 剔除后重建类映射，清掉指向已删文件的 optimized classmap 项
( cd "$SRC/server" && composer dump-autoload --no-dev --optimize --no-interaction )
# 免登录入口兜底：剔除链与类映射重建都跑完后，全包（含 vendor/plugin，
# check-dev-refs 的 DEV_REF_SKIP 不覆盖这两处）再扫一遍 dev 链符号；
# 必须在 dump-autoload 之后，否则 classmap 里的已删文件条目会误报
php "$ROOT/tools/check-no-dev-login.php" --dir "$SRC"

echo "== 5/9 admin-web/ 前端构建（剔除后源码 → dist → 并入 server/public）"
# 发布包必须带构建产物，Node/pnpm 不满足直接失败
node -e 'const [m,n]=process.versions.node.split(".").map(Number);process.exit(m>20||(m===20&&n>=19)?0:1)' \
    || { echo "FAIL 需要 Node ≥20.19（当前 $(node -v 2>/dev/null || echo 未安装)）" >&2; exit 1; }
command -v pnpm >/dev/null 2>&1 \
    || { echo "FAIL 需要 pnpm（admin-web/package.json 固定 pnpm@12.16.1）" >&2; exit 1; }
( cd "$SRC/admin-web" && pnpm install --frozen-lockfile )
# 哨兵剔除后再过一遍类型检查，挡住剔除留下的悬空引用
( cd "$SRC/admin-web" && pnpm typecheck )
( cd "$SRC/admin-web" && pnpm build )
# 产物是单行压缩文件，mcp/dev 相邻复合才算 dev 符号（.* 跨度误命中真业务词）
if grep -rilE 'dev[-_]?login|devEnter|devSurface|SAND-DEV|dev[-_]?mcp|mcp[-_]?dev|SAND_MCP' "$SRC/admin-web/dist"; then
    echo "FAIL 前端构建产物含 dev 符号" >&2
    exit 1
fi
# webman 以 server/public 为静态根：index.html 落在根上，/ 即 SPA 登录入口
cp -R "$SRC/admin-web/dist/." "$SRC/server/public/"
# msw postinstall 会往 public/ 重新铺 mockServiceWorker.js，一并清掉
rm -rf "$SRC/admin-web/node_modules" "$SRC/admin-web/dist" "$SRC/admin-web/public/mockServiceWorker.js"

echo "== 6/9 生成已签名的不可变装配并原子激活"
# 装配绑定宿主文件摘要：必须排在全部剔除、依赖安装与配置落位之后。
# 编译制品的装配开关也必须随包签名登记；否则启动门禁会把后补开关当未登记 PHP 拒启。
mkdir -p "$SRC/server/config/plugin/sandadmin"
cat > "$SRC/server/config/plugin/sandadmin/assembly.php" <<'PHP'
<?php

declare(strict_types=1);

return [
    'enabled' => true,
];
PHP
if [ -z "$SIGNING_KEY" ] && [ -z "$SIGNING_COMMAND" ]; then
    SIGNING_KEY="$WORK/selfcheck.key"
    SIGNING_KID="selfcheck-ephemeral"
    php -r '
$pair = sodium_crypto_sign_keypair();
file_put_contents($argv[1], base64_encode(sodium_crypto_sign_secretkey($pair)));
$trust = json_decode((string) file_get_contents($argv[2]), true);
$trust["keys"][] = ["kid" => $argv[3], "alg" => "Ed25519", "public_key" => base64_encode(sodium_crypto_sign_publickey($pair))];
file_put_contents($argv[2], json_encode($trust, JSON_PRETTY_PRINT));
' "$SIGNING_KEY" "$SRC/server/plugin/sandadmin/config/package-trust-root.json" "$SIGNING_KID"
fi
ASSEMBLY="$SRC/server/assembly"
ASSEMBLY_SIGN_ARGS=(--signing-key-id "$SIGNING_KID")
if [ -n "$SIGNING_COMMAND" ]; then
    ASSEMBLY_SIGN_ARGS+=(--signing-command "$SIGNING_COMMAND")
else
    ASSEMBLY_SIGN_ARGS+=(--signing-key-file "$SIGNING_KEY")
fi
PLUGIN_SET_MODE="host_baseline"
ASSEMBLY_PLUGIN_ARGS=()
ASSEMBLY_EFFECTIVE_PLUGINS="$ASSEMBLY_MANAGED_PLUGINS"
if [ "$ASSEMBLY_MANAGED_FROM_LEDGER" = "1" ]; then
    # 只读原工作树的构建期数据库配置；export 树里没有也不该有 .env。
    ASSEMBLY_EFFECTIVE_PLUGINS="$(SAND_BUILD_SOURCE_SERVER="$ROOT/server" \
        SAND_BUILD_EXPORT_SERVER="$SRC/server" php -r '
require getenv("SAND_BUILD_EXPORT_SERVER") . "/vendor/autoload.php";
$source = getenv("SAND_BUILD_SOURCE_SERVER");
if (is_string($source) && is_file($source . "/.env") && class_exists(\Dotenv\Dotenv::class)) {
    if (method_exists(\Dotenv\Dotenv::class, "createUnsafeMutable")) {
        \Dotenv\Dotenv::createUnsafeMutable($source)->load();
    } else {
        \Dotenv\Dotenv::createMutable($source)->load();
    }
}
try {
    $plugins = Sandadmin\Contract\Build\AssemblyPluginSetProvider::installedPluginsForServer((string) getenv("SAND_BUILD_EXPORT_SERVER"));
    echo implode(",", $plugins);
} catch (\Throwable $error) {
    fwrite(STDERR, "FAIL " . $error->getMessage() . "\n");
    exit(1);
}
')"
    PLUGIN_SET_MODE="instance"
    ASSEMBLY_PLUGIN_ARGS+=(--managed-plugins "$ASSEMBLY_EFFECTIVE_PLUGINS" --refresh-host-artifacts)
elif [ -n "$ASSEMBLY_MANAGED_PLUGINS" ]; then
    PLUGIN_SET_MODE="instance"
    ASSEMBLY_PLUGIN_ARGS+=(--managed-plugins "$ASSEMBLY_EFFECTIVE_PLUGINS" --refresh-host-artifacts)
elif [ -n "$ASSEMBLY_PACKAGE_PLUGINS" ]; then
    ASSEMBLY_EFFECTIVE_PLUGINS="$ASSEMBLY_PACKAGE_PLUGINS"
    PLUGIN_SET_MODE="instance"
    ASSEMBLY_PLUGIN_ARGS+=(--managed-plugins "$ASSEMBLY_EFFECTIVE_PLUGINS" --refresh-host-artifacts)
fi
php "$SRC/tools/contract-build" --assembly "$ASSEMBLY" --build-kind compiled \
    --plugin-set-mode "$PLUGIN_SET_MODE" ${ASSEMBLY_PLUGIN_ARGS[@]+"${ASSEMBLY_PLUGIN_ARGS[@]}"} \
    "${ASSEMBLY_SIGN_ARGS[@]}" --activate
# 发布租约只是出包临界区状态，不是运行配置；严禁随制品归档。
rm -rf "$ASSEMBLY/.publish"
# 编译制品的装配根是不可变随包制品；打包前固化为只读，启动门禁按同口径复核。
chmod -R a-w "$ASSEMBLY"

echo "== 7/9 自检：清单路径不存在、compiled 构建清单、无开发构建标记、无 .env/密钥残留"
php "$ROOT/tools/strip-dev.php" "$SRC" --verify
php -r '
$file = $argv[1];
$content = is_file($file) ? file_get_contents($file) : false;
$decoded = is_string($content) ? json_decode($content, true) : null;
if (!is_array($decoded) || ($decoded["build_kind"] ?? null) !== "compiled") {
    fwrite(STDERR, "FAIL server/build-manifest.json 未标记 compiled\n");
    exit(1);
}
echo "PASS server/build-manifest.json 为 compiled\n";
' "$SRC/server/build-manifest.json"
if find "$SRC" -name '.sand-dev-build' | grep -q .; then
    echo "FAIL 产物含 .sand-dev-build 标记" >&2
    exit 1
fi
# .env 与密钥文件不得残留
if find "$SRC" \( -name '.env' -o -name '*.key' -o -name '*.pem' \) -print | grep -q .; then
    echo "FAIL 产物含 .env/密钥类文件" >&2
    exit 1
fi
# 装配发布租约目录不得进包；运行期重新发布时才按需重建为 0755。
if find "$SRC" -type d -name '.publish' -print | grep -q .; then
    echo "FAIL 产物含 .publish 装配发布租约目录" >&2
    exit 1
fi
# 第三方测试文件不得进包（剔除漏网的兜底断言）
left=$(find "$SRC" \( -name '*.test.*' -o -name '*.spec.*' -o -name '__tests__' \) -print)
if [ -n "$left" ]; then
    echo "FAIL 产物含第三方测试文件：" >&2
    echo "$left" >&2
    exit 1
fi
# 发布包零旧前端载荷、零 output/、零临时日志；这些是普通人解压后最
# 容易误当成运行文件的杂物，必须在构建侧 fail-closed。
if find "$SRC" \( -iname '*sandadmin-artd*' -o -type d -name output \) -print | grep -q . \
    || grep -ril 'sandadmin-artd' "$SRC" >/dev/null 2>&1; then
    echo "FAIL 产物含 0.x 旧前端载荷或 output/ 目录" >&2
    exit 1
fi
left=$(find "$SRC" -type f \( -name '*.log' -o -name '*.tmp' -o -name 'npm-debug.log*' -o -name 'pnpm-debug.log*' \) -print)
if [ -n "$left" ]; then
    echo "FAIL 产物含临时日志或临时文件：" >&2
    echo "$left" >&2
    exit 1
fi
# vendor 必须全部来自 Composer 可分发包：无自定义 repository、无本地 path 包、
# 无 0.x 自有载荷；installed.json 缺 dist 元数据的包按未发包代码处理。
php -r '
$src = $argv[1];
$composer = json_decode((string) file_get_contents($src . "/server/composer.json"), true);
$repositories = is_array($composer) ? ($composer["repositories"] ?? []) : [];
if ((is_array($repositories) && count($repositories) > 0) || is_object($repositories)) {
    fwrite(STDERR, "FAIL server/composer.json 含自定义 repository，无法证明 vendor 全部来自 Packagist\n");
    exit(1);
}
$installed = json_decode((string) file_get_contents($src . "/server/vendor/composer/installed.json"), true);
$packages = is_array($installed) ? ($installed["packages"] ?? []) : [];
if (!is_array($packages)) {
    fwrite(STDERR, "FAIL vendor/composer/installed.json 形状非法\n");
    exit(1);
}
foreach ($packages as $package) {
    if (!is_array($package)) {
        continue;
    }
    $name = is_string($package["name"] ?? null) ? $package["name"] : "";
    if (in_array($name, ["supdger/sand-core", "supdger/sand-package"], true)) {
        fwrite(STDERR, "FAIL vendor 混入 0.x 自有载荷 {$name}\n");
        exit(1);
    }
    if (!is_array($package["dist"] ?? null)) {
        fwrite(STDERR, "FAIL vendor 包 {$name} 缺少 dist 元数据，疑似未发包代码\n");
        exit(1);
    }
}
echo "PASS vendor 全部具备 Composer dist 元数据且无自有旧载荷\n";
' "$SRC"
# 前端构建产物已并入 server/public；源码与压缩产物都不得回指上级 contract/，
# 否则把 server/ 单独放到托管位置时会断链。
if grep -R -n -F '../contract' "$SRC/admin-web" "$SRC/server/public" >/dev/null 2>&1; then
    echo "FAIL 前端产物仍依赖上级 ../contract/" >&2
    exit 1
fi
# vendor 非运行文件剔除的兜底：无名单内残留，且重建后的类映射
# 不指向任何已删文件（autoload 豁免口径误判的最后防线）
php "$ROOT/tools/strip-vendor-extra.php" "$SRC" --verify
php "$ROOT/tools/strip-vendor-extra.php" "$SRC" --check-classmap

# 权威发行清单必须由发包链现场生成：全量文件 + sha256 + 软链接目标 +
# 开发期 CRUD MCP 零残留校验声明。清单缺失、形状非法、文件漂移或 hash
# 不符都会让发行制品门禁非零退出，发包直接失败。
echo "== 7.1/9 生成权威发行清单"
RELEASE_MANIFEST="$WORK/$PKG.release-manifest.json"
php "$ROOT/tools/build-release-manifest.php" --src="$SRC" --out="$RELEASE_MANIFEST" --package="$PKG"
if [ ! -s "$RELEASE_MANIFEST" ]; then
    echo "FAIL 权威发行清单未生成或为空" >&2
    exit 1
fi

# 发行制品门禁先检查实际待发目录：开发 MCP/dev 链、密钥、测试夹具、
# 实际安装依赖载荷、Webman 目录契约、剔除清单与权威发行清单交叉比对，任一违例直接阻断出包。
echo "== 7.2/9 发行制品门禁（归档前实际待发目录）"
php "$ROOT/tools/check-release-artifact.php" \
    --artifact="$SRC" \
    --strip-manifest="$ROOT/tools/dev-only-paths.txt" \
    --release-manifest="$RELEASE_MANIFEST"

echo "== 8/9 自检：PHP 语法与 dev-only 引用扫描"
find "$SRC" -name '*.php' -not -path '*/vendor/*' -not -path '*/node_modules/*' -print0 \
    | xargs -0 -n 50 php -l > /dev/null
# 发布包里的安装命令必须仍在完整框架引导前分流；缺 .env 时应返回非零并给安装提示，
# 而不是先撞上发号/数据库启动门禁，或被 Composer 骨架覆盖后丢失退出码。
set +e
doctor_output="$(cd "$SRC/server" && php webman sand:doctor 2>&1)"
doctor_code=$?
set -e
if [ "$doctor_code" -eq 0 ] || ! printf '%s' "$doctor_output" | grep -q 'FAIL .env 文件'; then
    echo "FAIL 发布包 sand:doctor 未保留安装前预检分流" >&2
    exit 1
fi
if ! (cd "$SRC/server" && php webman sand:install --help 2>/dev/null | grep -q '单机最小化一键初始化'); then
    echo "FAIL 发布包 sand:install 入口不可用" >&2
    exit 1
fi
echo "PASS 发布包安装命令保留预检分流与非零退出码"
php "$ROOT/tools/check-dev-refs.php" --dir "$SRC"
# 前端产物已并入 server/public，免登录入口断言对全包再扫一遍
php "$ROOT/tools/check-no-dev-login.php" --dir "$SRC"
# 最终真实装载生产路由表：开发登录、开发 MCP、演示路由必须零注册
php "$ROOT/tools/check-production-routes.php" "$SRC"

echo "== 9/9 自检：生产启动守卫路径（ProductionDebugGuard）"
SAND_RELEASE_MANAGED_PLUGINS="$ASSEMBLY_EFFECTIVE_PLUGINS" \
php -r '
$root = $argv[1];
require $root . "/server/vendor/autoload.php";
require $root . "/server/plugin/sandadmin/src/Bootstrap/ProductionDebugGuard.php";
$guard = "Sandadmin\\Bootstrap\\ProductionDebugGuard";
$guard::assertSafe("production", false);
// 与守卫启动路径同口径：标记类在制品中应不存在
$dev = class_exists("Sandadmin\\Infra\\DevBuild") && Sandadmin\Infra\DevBuild::enabled();
if ($dev) {
    fwrite(STDERR, "FAIL 制品仍可解析开发构建标记\n");
    exit(1);
}
$guard::assertDevChainOff("production", $dev, getenv("SAND_DEV_LOGIN"), getenv("SAND_MCP_DEV_TOKEN"));
echo "PASS 生产启动守卫自检通过\n";
// 与装配守卫同口径复核最终制品树（零插件基线或显式实例插件集合）
$server = realpath($root . "/server");
$expectedPlugins = [];
$managedCsv = getenv("SAND_RELEASE_MANAGED_PLUGINS");
if (is_string($managedCsv) && trim($managedCsv) !== "") {
    foreach (explode(",", $managedCsv) as $item) {
        $item = trim($item);
        if ($item !== "") {
            $expectedPlugins[] = $item;
        }
    }
}
$manifest = Sandadmin\Contract\GeneratedIntegrity::assertAssembly(
    $server . "/assembly/current.json",
    Sandadmin\Contract\Build\AssemblyVerification::production(
        $server . "/plugin/sandadmin/config/package-trust-root.json",
        $expectedPlugins,
        $server,
    ),
);
echo "PASS 激活装配验签与摘要复核通过（" . $manifest["release_id"] . "）\n";
// 生产启动入口实际使用的是 Infra 快照门禁；这里按同一入口完整复核，
// 防止契约装配能验签、但启用 assembly.php 后配置/启动回调登记不足而拒启。
$kernelPaths = Sandadmin\Bootstrap\KernelLocationGuard::assert($server);
$snapshot = Sandadmin\Infra\AssemblyIntegrityGuard::verify($kernelPaths);
if (!$snapshot instanceof Sandadmin\Infra\AssemblySnapshot || $snapshot->releaseId !== $manifest["release_id"]) {
    fwrite(STDERR, "FAIL 生产启动装配快照门禁未落到同一激活代次\n");
    exit(1);
}
echo "PASS 生产启动装配快照门禁通过（" . $snapshot->releaseId . "）\n";
' "$SRC"

if [ "$SELF_CHECK" = "1" ]; then
    # --self-check 输出到独立子目录 $DIST/self-check/，与正式发行根目录完全隔离，
    # 绝不覆盖任何合法正式版本（包括带 -self-check 后缀的版本）的归档、登记或元数据。
    SELF_CHECK_DIR="$DIST/self-check"
    mkdir -p "$SELF_CHECK_DIR"
    SELF_CHECK_MANIFEST="$SELF_CHECK_DIR/$PKG.release-manifest.json"
    cp "$RELEASE_MANIFEST" "$SELF_CHECK_MANIFEST"
    php "$ROOT/tools/build-release-metadata.php" \
        --src "$SRC" \
        --dist "$SELF_CHECK_DIR" \
        --version "$VERSION" \
        --manifest "$SELF_CHECK_MANIFEST"
    cleanup_build_dirs
    # $ 变量名后紧跟全角字符时必须加大括号，否则 bash 把多字节首字节并进变量名
    echo "OK 自检通过（${PKG}，未产出制品，元数据目录：${SELF_CHECK_DIR}）"
    exit 0
fi

TMP_RELEASE_DIR="$(mktemp -d "$DIST/.release-$PKG.XXXXXX")"
# 临时归档沿用正式 basename，provenance subject 与最终制品同名；
# 门禁与元数据都先在隔离暂存目录完成，再由 tools/publish-release.php
# 持排他锁串行提交整套制品与登记，并在提交完成前保留可恢复旧版本。
TMP_OUT="$TMP_RELEASE_DIR/$PKG.tar.gz"
COPYFILE_DISABLE=1 tar --exclude='*/.publish' -czf "$TMP_OUT" -C "$WORK" "$PKG"
php "$ROOT/tools/check-release-artifact.php" \
    --artifact="$TMP_OUT" \
    --strip-manifest="$ROOT/tools/dev-only-paths.txt" \
    --release-manifest="$RELEASE_MANIFEST"
TMP_MANIFEST="$TMP_RELEASE_DIR/$PKG.release-manifest.json"
cp "$RELEASE_MANIFEST" "$TMP_MANIFEST"
# subjects 含 tar.gz、sbom 与 release-manifest 的 sha256，须在 $WORK 清理前生成
# （SBOM 读剥离副本内的 lockfile，口径与制品内容一致）
php "$ROOT/tools/build-release-metadata.php" \
    --src "$SRC" \
    --dist "$TMP_RELEASE_DIR" \
    --version "$VERSION" \
    --artifact "$TMP_OUT" \
    --manifest "$TMP_MANIFEST"

PUBLISH_ARGS=(--dist "$DIST" --stage "$TMP_RELEASE_DIR" --version "$VERSION")
if [ -n "${SAND_RELEASE_PUBLISH_FAIL_AFTER:-}" ]; then
    PUBLISH_ARGS+=(--fail-after "$SAND_RELEASE_PUBLISH_FAIL_AFTER")
fi
if [ -n "${SAND_RELEASE_PUBLISH_CRASH_AFTER:-}" ]; then
    PUBLISH_ARGS+=(--crash-after "$SAND_RELEASE_PUBLISH_CRASH_AFTER")
fi
if [ -n "${SAND_RELEASE_PUBLISH_HOLD_LOCK_MS:-}" ]; then
    PUBLISH_ARGS+=(--hold-lock-ms "$SAND_RELEASE_PUBLISH_HOLD_LOCK_MS")
fi
php "$ROOT/tools/publish-release.php" "${PUBLISH_ARGS[@]}" &
PUBLISH_PID=$!
PUBLISH_CODE=0
wait "$PUBLISH_PID" || PUBLISH_CODE=$?
PUBLISH_PID=""
if [ "$PUBLISH_CODE" -ne 0 ]; then
    exit "$PUBLISH_CODE"
fi

echo "OK $OUT"
