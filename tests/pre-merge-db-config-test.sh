#!/usr/bin/env bash
# pre-merge.sh 数据库目标 fail-closed 回归：用最小临时仓库验证非法配置
# 在进入任何门禁、数据库探针或 PHPUnit 前退出，合法唯一配置继续放行。
# 运行：bash tests/pre-merge-db-config-test.sh
set -uo pipefail

REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
WORK="$(mktemp -d -t sandadmin-pre-merge-db-test.XXXXXX)"
trap 'rm -rf "$WORK"' EXIT

FIXTURE="$WORK/fixture"
MARKERS="$WORK/markers"
mkdir -p "$FIXTURE/tools" "$FIXTURE/server/vendor/bin" "$MARKERS"
cp "$REPO/tools/pre-merge.sh" "$FIXTURE/tools/pre-merge.sh"

cat > "$FIXTURE/tools/check-db-change.php" <<'PHP'
<?php
$markerDir = getenv('PRE_MERGE_TEST_MARKERS');
if (is_string($markerDir) && $markerDir !== '' && in_array('--probe', $argv, true)) {
    file_put_contents($markerDir . '/db-probe', 'probe');
}
exit(0);
PHP

cat > "$FIXTURE/server/vendor/bin/phpunit" <<'SH'
#!/usr/bin/env bash
printf 'phpunit\n' > "${PRE_MERGE_TEST_MARKERS}/phpunit"
exit 0
SH
chmod +x "$FIXTURE/server/vendor/bin/phpunit"

PASSED=0
FAILED=0

expect() {
    local name="$1" want="$2" got="$3"
    if [ "$want" = "$got" ]; then
        PASSED=$((PASSED + 1))
        echo "PASS $name"
    else
        FAILED=$((FAILED + 1))
        echo "FAIL ${name}：期望 ${want}，实际 ${got}"
    fi
}

expect_file_absent() {
    local name="$1" path="$2"
    if [ ! -e "$path" ]; then
        PASSED=$((PASSED + 1))
        echo "PASS $name"
    else
        FAILED=$((FAILED + 1))
        echo "FAIL ${name}：不应生成 ${path}"
    fi
}

expect_file_present() {
    local name="$1" path="$2"
    if [ -e "$path" ]; then
        PASSED=$((PASSED + 1))
        echo "PASS $name"
    else
        FAILED=$((FAILED + 1))
        echo "FAIL ${name}：应生成 ${path}"
    fi
}

expect_log_absent() {
    local name="$1" pattern="$2" log="$3"
    if ! grep -q "$pattern" "$log"; then
        PASSED=$((PASSED + 1))
        echo "PASS $name"
    else
        FAILED=$((FAILED + 1))
        echo "FAIL ${name}：日志不应包含 ${pattern}"
    fi
}

expect_log_present() {
    local name="$1" pattern="$2" log="$3"
    if grep -q "$pattern" "$log"; then
        PASSED=$((PASSED + 1))
        echo "PASS $name"
    else
        FAILED=$((FAILED + 1))
        echo "FAIL ${name}：日志应包含 ${pattern}"
    fi
}

clear_markers() {
    rm -f "$MARKERS/db-probe" "$MARKERS/phpunit"
}

run_outer_regression() {
    local name="$1" log="$2"
    shift 2
    if "$@" >"$log" 2>&1; then
        PASSED=$((PASSED + 1))
        echo "PASS $name"
    else
        FAILED=$((FAILED + 1))
        echo "FAIL ${name}：外层环境下的回归脚本未通过，日志如下"
        sed 's/^/  /' "$log"
    fi
}

if [ "${PRE_MERGE_DB_CONFIG_TEST_INNER:-}" != "1" ]; then
    run_outer_regression "pgsql 外层合法完整档下全部用例通过" "$WORK/outer-pgsql.log" \
        env \
        PRE_MERGE_DB=pgsql \
        PRE_MERGE_DB_HOST=127.0.0.1 \
        PRE_MERGE_DB_PORT=5432 \
        PRE_MERGE_DB_NAME=sand_test \
        PRE_MERGE_DB_USER=postgres \
        PRE_MERGE_DB_PASSWORD= \
        SAND_TEST_DB_URL='pgsql://postgres@127.0.0.1:5432/sand_test' \
        SAND_TEST_PGSQL_URL='pgsql://postgres@127.0.0.1:5432/sand_test' \
        SAND_TEST_MYSQL_URL='mysql://root@127.0.0.1:3306/sand_test' \
        PRE_MERGE_DB_CONFIG_TEST_INNER=1 \
        bash "$REPO/tests/pre-merge-db-config-test.sh"

    run_outer_regression "mysql84 外层合法完整档下全部用例通过" "$WORK/outer-mysql84.log" \
        env \
        PRE_MERGE_DB=mysql84 \
        PRE_MERGE_DB_HOST=127.0.0.1 \
        PRE_MERGE_DB_PORT=3306 \
        PRE_MERGE_DB_NAME=sand_test \
        PRE_MERGE_DB_USER=root \
        PRE_MERGE_DB_PASSWORD= \
        SAND_TEST_DB_URL='mysql://root@127.0.0.1:3306/sand_test' \
        SAND_TEST_PGSQL_URL='pgsql://postgres@127.0.0.1:5432/sand_test' \
        SAND_TEST_MYSQL_URL='mysql://root@127.0.0.1:3306/sand_test' \
        PRE_MERGE_DB_CONFIG_TEST_INNER=1 \
        bash "$REPO/tests/pre-merge-db-config-test.sh"

    echo
    echo "通过 ${PASSED}，失败 ${FAILED}"
    if [ "$FAILED" -eq 0 ]; then
        exit 0
    fi
    exit 1
fi

DB_CONFIG_VARS=(
    PRE_MERGE_DB
    PRE_MERGE_DB_HOST
    PRE_MERGE_DB_PORT
    PRE_MERGE_DB_NAME
    PRE_MERGE_DB_USER
    PRE_MERGE_DB_PASSWORD
    SAND_TEST_DB_URL
    SAND_TEST_PGSQL_URL
    SAND_TEST_MYSQL_URL
)

run_pre_merge() {
    local log="$1"
    shift
    (
        cd "$FIXTURE" || exit 99
        unset "${DB_CONFIG_VARS[@]}"
        PRE_MERGE_TEST_MARKERS="$MARKERS" \
        SAND_TEST_ONLINE_PLAN=online-plan \
        "$@" bash tools/pre-merge.sh --full
    ) >"$log" 2>&1
    echo $?
}

OTHER_DB_URL='pgsql://postgres@127.0.0.1:5432/other'
VALID_DB_URL='pgsql://postgres@127.0.0.1:5432/sand_test'

clear_markers
CODE="$(run_pre_merge "$WORK/missing.log" env SAND_TEST_DB_URL="$OTHER_DB_URL")"
expect "缺少 PRE_MERGE_DB 立即非零退出" 2 "$CODE"
expect_file_absent "缺少 PRE_MERGE_DB 不启动数据库探针" "$MARKERS/db-probe"
expect_file_absent "缺少 PRE_MERGE_DB 不启动 PHPUnit" "$MARKERS/phpunit"
expect_log_absent "缺少 PRE_MERGE_DB 不进入后续门禁" '===== PHP 语法检查' "$WORK/missing.log"
expect_log_present "缺少 PRE_MERGE_DB 输出失败原因" 'PRE_MERGE_DB 未设置' "$WORK/missing.log"

clear_markers
CODE="$(run_pre_merge "$WORK/invalid.log" env PRE_MERGE_DB=sqlite SAND_TEST_DB_URL="$OTHER_DB_URL")"
expect "非法 PRE_MERGE_DB 立即非零退出" 2 "$CODE"
expect_file_absent "非法 PRE_MERGE_DB 不启动数据库探针" "$MARKERS/db-probe"
expect_file_absent "非法 PRE_MERGE_DB 不启动 PHPUnit" "$MARKERS/phpunit"
expect_log_absent "非法 PRE_MERGE_DB 不进入后续门禁" '===== PHP 语法检查' "$WORK/invalid.log"
expect_log_present "非法 PRE_MERGE_DB 输出失败原因" 'PRE_MERGE_DB 只接受 pgsql|mysql84' "$WORK/invalid.log"

clear_markers
CODE="$(run_pre_merge "$WORK/conflict.log" env PRE_MERGE_DB=pgsql SAND_TEST_DB_URL="$OTHER_DB_URL")"
expect "冲突数据库目标立即非零退出" 2 "$CODE"
expect_file_absent "冲突数据库目标不启动数据库探针" "$MARKERS/db-probe"
expect_file_absent "冲突数据库目标不启动 PHPUnit" "$MARKERS/phpunit"
expect_log_absent "冲突数据库目标不进入后续门禁" '===== PHP 语法检查' "$WORK/conflict.log"
expect_log_present "冲突数据库目标输出失败原因" '拒绝模糊配置' "$WORK/conflict.log"

clear_markers
CODE="$(run_pre_merge "$WORK/valid-unset.log" env PRE_MERGE_DB=pgsql)"
expect "仅 PRE_MERGE_DB 的合法配置通过数据库校验" 1 "$CODE"
expect_log_present "仅 PRE_MERGE_DB 的合法配置进入后续门禁" '===== PHP 语法检查' "$WORK/valid-unset.log"
expect_file_present "仅 PRE_MERGE_DB 的合法配置可执行数据库探针" "$MARKERS/db-probe"
expect_file_present "仅 PRE_MERGE_DB 的合法配置可执行 PHPUnit" "$MARKERS/phpunit"
expect_log_absent "仅 PRE_MERGE_DB 的合法配置无数据库配置失败" 'FAIL: PRE_MERGE_DB' "$WORK/valid-unset.log"

clear_markers
CODE="$(run_pre_merge "$WORK/valid-matching.log" env PRE_MERGE_DB=pgsql SAND_TEST_DB_URL="$VALID_DB_URL")"
expect "一致数据库目标通过数据库校验" 1 "$CODE"
expect_log_present "一致数据库目标进入后续门禁" '===== PHP 语法检查' "$WORK/valid-matching.log"
expect_file_present "一致数据库目标可执行数据库探针" "$MARKERS/db-probe"
expect_file_present "一致数据库目标可执行 PHPUnit" "$MARKERS/phpunit"
expect_log_absent "一致数据库目标无数据库配置失败" 'FAIL: PRE_MERGE_DB' "$WORK/valid-matching.log"

echo
echo "通过 ${PASSED}，失败 ${FAILED}"
[ "$FAILED" -eq 0 ]
