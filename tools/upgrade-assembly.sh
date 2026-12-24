#!/usr/bin/env bash
# 生产实例升级后的装配收口：读取权威插件安装账本，用新宿主文件重编
# instance 装配，经外部签名接口签名，验签后原子激活。必须在启动新制品前执行。
#
#   tools/upgrade-assembly.sh --signing-command <signtool> --signing-key-id <kid>
#       [--managed-plugins <csv>] [--release-id <id>] [--expected-previous <id>]
#       [--max-connections <n>] [--worker-processes <n>]
#
# 也可用 SAND_ASSEMBLY_SIGNING_COMMAND 与 SAND_ASSEMBLY_SIGNING_KEY_ID 提供
# 签名接口。默认按 server/.env/环境中的宿主数据库配置读取已安装插件账本；
# 签名程序收到 <待签载荷文件> <kid>，stdout 只返回 alg/kid/sig JSON 信封。
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SERVER="$ROOT/server"
ASSEMBLY="$SERVER/config/plugin/sandadmin/assembly"
TRUST_ROOT="$SERVER/plugin/sandadmin/config/package-trust-root.json"
SIGNING_COMMAND="${SAND_ASSEMBLY_SIGNING_COMMAND:-}"
SIGNING_KID="${SAND_ASSEMBLY_SIGNING_KEY_ID:-}"
MANAGED_PLUGINS=""
RELEASE_ID=""
EXPECTED_PREVIOUS=""
EXPECTED_EXPLICIT=0
MAX_CONNECTIONS=""
WORKER_PROCESSES=""

while [ "$#" -gt 0 ]; do
    case "$1" in
        --signing-command|--signing-key-id|--managed-plugins|--release-id|--expected-previous|--max-connections|--worker-processes)
            if [ "$#" -lt 2 ]; then
                echo "FAIL $1 缺少参数值" >&2
                exit 2
            fi
            case "$1" in
                --signing-command) SIGNING_COMMAND="$2" ;;
                --signing-key-id) SIGNING_KID="$2" ;;
                --managed-plugins) MANAGED_PLUGINS="$2" ;;
                --release-id) RELEASE_ID="$2" ;;
                --expected-previous) EXPECTED_PREVIOUS="$2"; EXPECTED_EXPLICIT=1 ;;
                --max-connections) MAX_CONNECTIONS="$2" ;;
                --worker-processes) WORKER_PROCESSES="$2" ;;
            esac
            shift 2
            ;;
        --help|-h)
            sed -n '2,10p' "$0" | sed 's/^# \{0,1\}//'
            exit 0
            ;;
        *)
            echo "未知参数：$1" >&2
            exit 2
            ;;
    esac
done

if [ -z "$SIGNING_COMMAND" ] || [ -z "$SIGNING_KID" ]; then
    echo "FAIL 需要外部签名接口：--signing-command <signtool> --signing-key-id <kid>" >&2
    exit 2
fi
if [[ "$SIGNING_COMMAND" == */* ]]; then
    if [ ! -x "$SIGNING_COMMAND" ]; then
        echo "FAIL 外部签名程序不可执行：$SIGNING_COMMAND" >&2
        exit 2
    fi
elif ! command -v "$SIGNING_COMMAND" >/dev/null 2>&1; then
    echo "FAIL 外部签名程序不在 PATH 或不可执行：$SIGNING_COMMAND" >&2
    exit 2
fi
if [ ! -f "$TRUST_ROOT" ]; then
    echo "FAIL 缺少装配签名信任根：$TRUST_ROOT" >&2
    exit 1
fi

# 激活门禁与启动门禁必须使用同一组实例容量输入。默认在 server/ 目录按
# Webman 同一路径读 .env 与 process 配置；显式参数只作为自动化环境覆盖。
LIMITS_JSON="$(cd "$SERVER" && php <<'PHP'
<?php

declare(strict_types=1);

require getcwd() . '/vendor/autoload.php';
if (class_exists(Dotenv\Dotenv::class) && is_file(getcwd() . '/.env')) {
    if (method_exists(Dotenv\Dotenv::class, 'createUnsafeImmutable')) {
        Dotenv\Dotenv::createUnsafeImmutable(getcwd())->load();
    } else {
        Dotenv\Dotenv::createMutable(getcwd())->load();
    }
}
Webman\Config::load(getcwd() . '/config', ['route', 'container']);
$workers = config('process.webman.count', 1);
$max = getenv('SAND_DB_TOTAL_CONNECTIONS');
echo json_encode([
    'workers' => is_int($workers) ? $workers : 1,
    'max' => is_string($max) ? $max : '',
], JSON_UNESCAPED_SLASHES);
PHP
)" || {
    echo "FAIL 无法读取实例进程数与数据库连接容量配置" >&2
    exit 1
}
if [ -z "$WORKER_PROCESSES" ]; then
    WORKER_PROCESSES="$(php -r '$d = json_decode((string) $argv[1], true); echo is_array($d) && is_int($d["workers"] ?? null) ? $d["workers"] : "";' "$LIMITS_JSON")"
fi
if [ -z "$MAX_CONNECTIONS" ]; then
    MAX_CONNECTIONS="$(php -r '$d = json_decode((string) $argv[1], true); echo is_array($d) && is_string($d["max"] ?? null) ? $d["max"] : "";' "$LIMITS_JSON")"
fi
if ! [[ "$WORKER_PROCESSES" =~ ^[1-9][0-9]*$ ]]; then
    echo "FAIL Worker 进程数必须为正整数" >&2
    exit 2
fi
if [ -n "$MAX_CONNECTIONS" ] && ! [[ "$MAX_CONNECTIONS" =~ ^[1-9][0-9]*$ ]]; then
    echo "FAIL 数据库连接容量必须为正整数" >&2
    exit 2
fi

POINTER="$ASSEMBLY/current.json"
if [ "$EXPECTED_EXPLICIT" = "0" ]; then
    if [ -f "$POINTER" ]; then
        if ! EXPECTED_PREVIOUS="$(php -r '$d = json_decode((string) file_get_contents($argv[1]), true); $id = is_array($d) ? ($d["release_id"] ?? null) : null; if (!is_string($id) || $id === "") { exit(1); } echo $id;' "$POINTER")"; then
            echo "FAIL 当前装配指针损坏；核对后用 --expected-previous 显式登记恢复来源" >&2
            exit 1
        fi
    else
        EXPECTED_PREVIOUS=""
    fi
fi

MANAGED_ARGS=()
if [ -n "$MANAGED_PLUGINS" ]; then
    MANAGED_ARGS+=(--managed-plugins "$MANAGED_PLUGINS")
else
    MANAGED_ARGS+=(--managed-plugins-from-ledger)
fi

# 宿主聚合产物刷新、候选签名验证与指针激活放在同一次 contract-build 事务里：
# 候选失败或激活失败会恢复原宿主产物，不让现役装配在重启时被摘要门禁拒启。
ARGS=(
    --assembly "$ASSEMBLY"
    --build-kind compiled
    --plugin-set-mode instance
    --signing-command "$SIGNING_COMMAND"
    --signing-key-id "$SIGNING_KID"
    --trust-root "$TRUST_ROOT"
    --activate
    --refresh-host-artifacts
    --expected-previous "$EXPECTED_PREVIOUS"
    "${MANAGED_ARGS[@]}"
)
if [ -n "$MAX_CONNECTIONS" ]; then
    ARGS+=(--max-connections "$MAX_CONNECTIONS" --worker-processes "$WORKER_PROCESSES")
fi
if [ -n "$RELEASE_ID" ]; then
    ARGS+=(--release-id "$RELEASE_ID")
fi

php "$ROOT/tools/contract-build" "${ARGS[@]}"
echo "OK 实例插件装配已重编、验签并激活；现在可以启动或重载服务"
