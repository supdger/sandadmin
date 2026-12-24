#!/usr/bin/env bash
# 生产实例升级后的装配收口：读取权威插件安装账本，用新宿主文件重编
# instance 装配，经外部签名接口签名，验签后原子激活。必须在启动新制品前执行。
#
#   tools/upgrade-assembly.sh --signing-command <signtool> --signing-key-id <kid>
#       [--managed-plugins <csv>] [--release-id <id>] [--expected-previous <id>]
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

while [ "$#" -gt 0 ]; do
    case "$1" in
        --signing-command|--signing-key-id|--managed-plugins|--release-id|--expected-previous)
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

# 先把宿主与插件的契约生成物刷到同一实例插件集合；随后的装配候选会登记
# 这些文件摘要，激活门禁逐字节复核，避免宿主生成物和装配成员混代次。
php "$ROOT/tools/contract-build" "${MANAGED_ARGS[@]}"

ARGS=(
    --assembly "$ASSEMBLY"
    --build-kind compiled
    --plugin-set-mode instance
    --signing-command "$SIGNING_COMMAND"
    --signing-key-id "$SIGNING_KID"
    --trust-root "$TRUST_ROOT"
    --activate
    --expected-previous "$EXPECTED_PREVIOUS"
    "${MANAGED_ARGS[@]}"
)
if [ -n "$RELEASE_ID" ]; then
    ARGS+=(--release-id "$RELEASE_ID")
fi

php "$ROOT/tools/contract-build" "${ARGS[@]}"
echo "OK 实例插件装配已重编、验签并激活；现在可以启动或重载服务"
