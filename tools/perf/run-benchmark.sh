#!/usr/bin/env bash
# SandAdmin 1.x Workerman 压测矩阵入口。
# 用法：tools/perf/run-benchmark.sh [--quick|--full] [php bench-orchestrator.php 参数]
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/../.." && pwd)
OUTPUT=""
SELF_TEST=0
DB_TYPE=pgsql
ARGS=()

usage() {
  cat <<'EOF'
用法：tools/perf/run-benchmark.sh [选项]

压测矩阵：
  场景 A 健康检查与轻量接口吞吐
  场景 B 登录事务、菜单权限树与分页列表并发读取
  场景 C 持续流量下 Workerman 平滑 reload 零中断验证
  场景 D 常驻内存 RSS 斜率泄漏检测

常用选项：
  --quick                 快档（默认，目标 60 秒内）
  --full                  全档长压测
  --output=目录           原始结果与 report.json/report.md 输出目录
  --base-url=URL          默认 http://127.0.0.1:8791
  --db-type=pgsql|mysql84 数据库类型标注
  --db-version=15|17|8.4   数据库版本标注
  --duration=秒 --concurrency=数 --rounds=数 --login-rate=次/秒
  --threshold=场景.键=值  覆盖门禁阈值，可重复
  --isolation-token=令牌  隔离实例令牌；也可用 SAND_PERF_ISOLATION_TOKEN
  --self-test             用 dry-run 夹具验证脚本链路与报告格式，临时产物自动清理
  --help                  显示帮助

真实鉴权压测：传 --username，并用 SAND_PERF_PASSWORD/SAND_PERF_DB_URL 环境变量；或 SAND_PERF_SESSION_COOKIE + --skip-login。SAND_PERF_DB_URL 始终必需，用于隔离数据库归属核验。
完整参数：php tools/perf/bench-orchestrator.php --help
EOF
}

for arg in "$@"; do
  case "$arg" in
    --help) usage; exit 0 ;;
    --self-test) SELF_TEST=1 ;;
    --output=*) OUTPUT=${arg#--output=} ;;
    --db-type=*) DB_TYPE=${arg#--db-type=}; ARGS+=("$arg") ;;
    --base-url=*|--db-version=*|--duration=*|--concurrency=*|--rounds=*|--login-rate=*|--username=*|--server-root=*|--threshold=*|--isolation-token=*|--quick|--full|--skip-login|--dry-run)
      ARGS+=("$arg") ;;
    *)
      echo "未知或不支持的参数（参数值已隐藏）" >&2
      echo "执行 tools/perf/run-benchmark.sh --help 查看用法" >&2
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
  TMP_DIR=$(mktemp -d /tmp/sand-perf-bench-selftest.XXXXXX)
  cleanup() { rm -rf "$TMP_DIR"; }
  trap cleanup EXIT
  php "$ROOT/tools/perf/bench-orchestrator.php" --output="$TMP_DIR" --dry-run "${ARGS[@]}" >/dev/null
  php "$ROOT/tools/perf/generate-report.php" --input="$TMP_DIR" --db-type="$DB_TYPE" >/dev/null
  test -s "$TMP_DIR/report.json"
  test -s "$TMP_DIR/report.md"
  echo "压测套件自测 PASS（临时目录已清理）"
  exit 0
fi

if [ -z "$OUTPUT" ]; then
  OUTPUT="$ROOT/server/runtime/perf/$(date -u +%Y%m%dT%H%M%SZ)-benchmark"
fi
mkdir -p "$OUTPUT"
STAGE=$(mktemp -d /tmp/sand-perf-bench-run.XXXXXX)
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
  for file in benchmark-result.json report.json report.md; do
    if [ -f "$STAGE/$file" ] || [ -f "$OUTPUT/$file" ]; then
      needed=1
    fi
  done
  if [ "$needed" = 0 ]; then
    return 0
  fi
  local archive="$OUTPUT/rejected-$(date -u +%Y%m%dT%H%M%SZ)-$$"
  mkdir -p "$archive/previous" "$archive/current" || return 1
  for file in benchmark-result.json report.json report.md; do
    if [ -f "$STAGE/$file" ]; then
      cp "$STAGE/$file" "$archive/current/$file" || return 1
    fi
    if [ -f "$OUTPUT/$file" ]; then
      mv "$OUTPUT/$file" "$archive/previous/$file" || return 1
    fi
  done
  echo "本次运行未产出完整结果，既有审计产物已归档到 $archive" >&2
}
if [ -f "$OUTPUT/chaos-result.json" ]; then
  if [ ! -r "$OUTPUT/chaos-result.json" ]; then
    echo "既有 chaos 原始结果不可读，未开始运行，既有审计产物保持不变" >&2
    exit 2
  fi
  if valid_json_file "$OUTPUT/chaos-result.json"; then
    cp "$OUTPUT/chaos-result.json" "$STAGE/chaos-result.json"
  else
    if ! corrupt_archive=$(quarantine_corrupt_file "$OUTPUT/chaos-result.json"); then
      echo "既有 chaos 原始结果损坏且归档失败，未开始运行，既有审计产物保持不变" >&2
      exit 1
    fi
    echo "既有 chaos 原始结果不是合法 JSON，已归档到 $corrupt_archive，本次报告不合并它" >&2
  fi
fi
BENCH_STATUS=0
php "$ROOT/tools/perf/bench-orchestrator.php" --output="$STAGE" "${ARGS[@]}" >/dev/null || BENCH_STATUS=$?
REPORT_STATUS=0
if [ -s "$STAGE/benchmark-result.json" ]; then
  php "$ROOT/tools/perf/generate-report.php" --input="$STAGE" --db-type="$DB_TYPE" >/dev/null || REPORT_STATUS=$?
fi
if [ -s "$STAGE/benchmark-result.json" ] && [ -s "$STAGE/report.json" ] && [ -s "$STAGE/report.md" ]; then
  cp "$STAGE/benchmark-result.json" "$OUTPUT/benchmark-result.json"
  cp "$STAGE/report.json" "$OUTPUT/report.json"
  cp "$STAGE/report.md" "$OUTPUT/report.md"
  php -r '$report = json_decode((string) file_get_contents($argv[1]), true); echo json_encode(["json" => $argv[2], "markdown" => $argv[3], "pass" => is_array($report) && (($report["gate"]["pass"] ?? false) === true)], JSON_UNESCAPED_SLASHES), "\n";' "$STAGE/report.json" "$OUTPUT/report.json" "$OUTPUT/report.md"
fi
if [ ! -s "$STAGE/benchmark-result.json" ] || [ ! -s "$STAGE/report.json" ] || [ ! -s "$STAGE/report.md" ]; then
  archive_incomplete_run || echo "审计产物归档失败" >&2
  if [ "$BENCH_STATUS" -ne 0 ]; then
    exit "$BENCH_STATUS"
  fi
  echo "压测结果或报告不完整，未替换正式审计产物" >&2
  exit 1
fi
if [ "$BENCH_STATUS" -ne 0 ]; then
  exit "$BENCH_STATUS"
fi
exit "$REPORT_STATUS"
