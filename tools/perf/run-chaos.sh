#!/usr/bin/env bash
# SandAdmin 1.x 故障演练自动化入口。
# 用法：tools/perf/run-chaos.sh [选项]
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/../.." && pwd)
OUTPUT=""
SELF_TEST=0
DB_TYPE=pgsql
ARGS=()

usage() {
  cat <<'EOF'
用法：tools/perf/run-chaos.sh [选项]

演练：
  1. 数据库连接瞬断/重启后的自动重连恢复
  2. Redis 瞬断时的受控降级与恢复
  3. 单个 Webman Worker 异常退出后的自动拉起与状态一致性

常用选项：
  --output=目录             原始结果与 report.json/report.md 输出目录
  --base-url=URL            默认 http://127.0.0.1:8791
  --db-type=pgsql|mysql84   数据库类型标注
  --db-version=15|17|8.4     数据库版本标注
  SAND_PERF_DB_URL=URL        数据库连接 URL 环境变量（用于验证码坐标与无容器断连）
  --db-container=名称       显式指定测试数据库容器做 docker restart
  --redis-container=名称    显式指定测试 Redis 容器做 docker stop/start
  --username=账号；口令用 SAND_PERF_PASSWORD，或会话用 SAND_PERF_SESSION_COOKIE
  --isolation-token=令牌          隔离实例令牌；也可用 SAND_PERF_ISOLATION_TOKEN
  --only=database,redis,worker     只跑指定演练
  --quick / --full          快档/全档等待口径
  --self-test               dry-run 验证脚本链路和报告格式，临时产物自动清理
  --help                    显示帮助

脚本不会擅自启动新数据库/Redis 容器；只操作显式传入的已有测试容器。
完整参数：php tools/perf/chaos-orchestrator.php --help
EOF
}

for arg in "$@"; do
  case "$arg" in
    --help) usage; exit 0 ;;
    --self-test) SELF_TEST=1 ;;
    --output=*) OUTPUT=${arg#--output=} ;;
    --db-type=*) DB_TYPE=${arg#--db-type=}; ARGS+=("$arg") ;;
    --base-url=*|--db-version=*|--db-container=*|--redis-container=*|--username=*|--server-root=*|--recovery-timeout=*|--hold-ms=*|--only=*|--isolation-token=*|--quick|--full|--dry-run)
      ARGS+=("$arg") ;;
    *)
      echo "未知或不支持的参数（参数值已隐藏）" >&2
      echo "执行 tools/perf/run-chaos.sh --help 查看用法" >&2
      exit 2
      ;;
  esac
done

case "$DB_TYPE" in pgsql|mysql84) ;; *) echo "--db-type 只支持 pgsql|mysql84" >&2; exit 2 ;; esac

if ! command -v php >/dev/null 2>&1; then
  echo "找不到 php，未开始运行，既有审计产物保持不变" >&2
  exit 2
fi

if [ "$SELF_TEST" = 1 ]; then
  TMP_DIR=$(mktemp -d /tmp/sand-perf-chaos-selftest.XXXXXX)
  cleanup() { rm -rf "$TMP_DIR"; }
  trap cleanup EXIT
  php "$ROOT/tools/perf/chaos-orchestrator.php" --output="$TMP_DIR" --dry-run "${ARGS[@]}" >/dev/null
  php "$ROOT/tools/perf/generate-report.php" --input="$TMP_DIR" --db-type="$DB_TYPE" >/dev/null
  test -s "$TMP_DIR/report.json"
  test -s "$TMP_DIR/report.md"
  echo "故障演练套件自测 PASS（临时目录已清理）"
  exit 0
fi

if [ -z "$OUTPUT" ]; then
  OUTPUT="$ROOT/server/runtime/perf/$(date -u +%Y%m%dT%H%M%SZ)-chaos"
fi
mkdir -p "$OUTPUT"
STAGE=$(mktemp -d /tmp/sand-perf-chaos-run.XXXXXX)
cleanup_run() { rm -rf "$STAGE"; }
trap cleanup_run EXIT
valid_json_file() {
  php -r '$decoded = json_decode((string) file_get_contents($argv[1]), true); exit(is_array($decoded) ? 0 : 1);' "$1" >/dev/null 2>&1
}
quarantine_corrupt_file() {
  local source="$1"
  local archive="$OUTPUT/corrupt-$(date -u +%Y%m%dT%H%M%SZ)-$$"
  mkdir -p "$archive" || return 1
  mv "$source" "$archive/$(basename "$source")" || return 1
  echo "$archive/$(basename "$source")"
}
archive_incomplete_run() {
  local file needed=0
  for file in chaos-result.json report.json report.md; do
    if [ -f "$STAGE/$file" ] || [ -f "$OUTPUT/$file" ]; then
      needed=1
    fi
  done
  if [ "$needed" = 0 ]; then
    return 0
  fi
  local archive="$OUTPUT/rejected-$(date -u +%Y%m%dT%H%M%SZ)-$$"
  mkdir -p "$archive/previous" "$archive/current" || return 1
  for file in chaos-result.json report.json report.md; do
    if [ -f "$STAGE/$file" ]; then
      cp "$STAGE/$file" "$archive/current/$file" || return 1
    fi
    if [ -f "$OUTPUT/$file" ]; then
      mv "$OUTPUT/$file" "$archive/previous/$file" || return 1
    fi
  done
  echo "本次运行未产出完整结果，既有审计产物已归档到 $archive" >&2
}
if [ -f "$OUTPUT/benchmark-result.json" ]; then
  if [ ! -r "$OUTPUT/benchmark-result.json" ]; then
    echo "既有 benchmark 原始结果不可读，未开始运行，既有审计产物保持不变" >&2
    exit 2
  fi
  if valid_json_file "$OUTPUT/benchmark-result.json"; then
    cp "$OUTPUT/benchmark-result.json" "$STAGE/benchmark-result.json"
  else
    if ! corrupt_archive=$(quarantine_corrupt_file "$OUTPUT/benchmark-result.json"); then
      echo "既有 benchmark 原始结果损坏且归档失败，未开始运行，既有审计产物保持不变" >&2
      exit 1
    fi
    echo "既有 benchmark 原始结果不是合法 JSON，已归档到 $corrupt_archive，本次报告不合并它" >&2
  fi
fi
CHAOS_STATUS=0
SAND_PERF_RECOVERY_DIR="$OUTPUT" php "$ROOT/tools/perf/chaos-orchestrator.php" --output="$STAGE" "${ARGS[@]}" >/dev/null || CHAOS_STATUS=$?
REPORT_STATUS=0
if [ -s "$STAGE/chaos-result.json" ]; then
  php "$ROOT/tools/perf/generate-report.php" --input="$STAGE" --db-type="$DB_TYPE" >/dev/null || REPORT_STATUS=$?
fi
shopt -s nullglob
RECOVERY_MARKERS=("$STAGE"/recovery-*.json)
if [ "${#RECOVERY_MARKERS[@]}" -gt 0 ]; then
  cp "${RECOVERY_MARKERS[@]}" "$OUTPUT/" || {
    echo "恢复标记复制失败，未替换正式审计产物" >&2
    exit 1
  }
fi
shopt -u nullglob
if [ -s "$STAGE/chaos-result.json" ] && [ -s "$STAGE/report.json" ] && [ -s "$STAGE/report.md" ]; then
  cp "$STAGE/chaos-result.json" "$OUTPUT/chaos-result.json"
  cp "$STAGE/report.json" "$OUTPUT/report.json"
  cp "$STAGE/report.md" "$OUTPUT/report.md"
  php -r '$report = json_decode((string) file_get_contents($argv[1]), true); echo json_encode(["json" => $argv[2], "markdown" => $argv[3], "pass" => is_array($report) && (($report["gate"]["pass"] ?? false) === true)], JSON_UNESCAPED_SLASHES), "\n";' "$STAGE/report.json" "$OUTPUT/report.json" "$OUTPUT/report.md"
fi
if [ ! -s "$STAGE/chaos-result.json" ] || [ ! -s "$STAGE/report.json" ] || [ ! -s "$STAGE/report.md" ]; then
  archive_incomplete_run || echo "审计产物归档失败" >&2
  if [ "$CHAOS_STATUS" -ne 0 ]; then
    exit "$CHAOS_STATUS"
  fi
  echo "故障演练结果或报告不完整，未替换正式审计产物" >&2
  exit 1
fi
if [ "$CHAOS_STATUS" -ne 0 ]; then
  exit "$CHAOS_STATUS"
fi
exit "$REPORT_STATUS"
