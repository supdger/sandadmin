#!/usr/bin/env bash
# 一键发版四道关门禁：所有子项都实跑，待激活能力不冒充通过。
set -u -o pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT" || exit 1

TMP="$(mktemp -d /tmp/sand-release-gate.XXXXXX)"
STEPS="$TMP/steps.tsv"
: > "$STEPS"
rm -f docs/release/high-standard-report.json docs/release/high-standard-report.md docs/release/security-checklist-matrix.json docs/release/latest-gate-report.md

run_step() {
    local key="$1"
    local title="$2"
    shift 2
    local log="$TMP/$key.log"
    echo "==> $title"
    if "$@" >"$log" 2>&1; then
        printf '%s\t%s\tpass\n' "$key" "$title" >> "$STEPS"
        echo "    通过"
    else
        printf '%s\t%s\tfail\n' "$key" "$title" >> "$STEPS"
        echo "    未通过（日志：$log）"
    fi
}

run_step high-standard "高标准成熟框架清单机器核验" \
    php tools/release-gate/check-high-standard.php \
    --json=docs/release/high-standard-report.json \
    --markdown=docs/release/high-standard-report.md

run_step security-checklist "独立安全红线自动化复查" \
    bash -c 'cd server && vendor/bin/phpunit --bootstrap tests/bootstrap.php ../tests/release-gate/SecurityChecklistTest.php'

run_step matrix-export "导出安全能力矩阵" \
    php tools/release-gate/export-security-matrix.php docs/release/security-checklist-matrix.json
if [[ -s "$TMP/matrix-export.log" ]]; then
    sed 's/^/    /' "$TMP/matrix-export.log"
fi

run_step test-integrity "测试完整性与豁免只减不增" \
    php tools/check-test-integrity.php

run_step naming-check "命名规范机器检查" \
    python3 tools/naming_check.py code

run_step dependency-audit "Composer 锁定依赖安全审计" \
    bash -c 'cd server && composer audit --locked --no-interaction'

run_step pre-merge "合并前快门禁" \
    bash tools/pre-merge.sh --fast

if [[ -f tools/perf/gate.php ]]; then
    run_step perf-chaos "真实双库压测与故障演练门禁" \
        php tools/perf/gate.php
else
    printf '%s\t%s\tpending\n' "perf-chaos" "真实双库压测与故障演练门禁" >> "$STEPS"
    echo "==> 真实双库压测与故障演练门禁"
    echo "    待激活：tools/perf/gate.php 尚未在 main"
fi

echo "==> 汇总四道关"
php tools/release-gate/write-report.php "$STEPS" docs/release/latest-gate-report.md
code=$?
echo "临时日志目录：$TMP"
exit "$code"
