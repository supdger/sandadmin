#!/usr/bin/env bash
# 合并前本地门禁：与 .github/workflows/merge-gates*.yml 同一套命令。
# 任何一项不过即非零退出；全部通过才允许合并。
#
# 用法：
#   tools/pre-merge.sh                    # 同 --fast
#   tools/pre-merge.sh --fast             # 快档：php -l + 模块测试目录检查
#                                         #       + 契约一致性 + 路由权限门禁
#                                         #       + 危险函数白名单扫描
#                                         #       + 输入输出三条禁令扫描
#                                         #       + 出站 HTTP 原语扫描
#                                         #       + 测试完整性与豁免只减不增
#                                         #       + 数据库目标 fail-closed 回归
#                                         #       + dev-only 引用门禁
#                                         #       + 双库迁移内容门禁
#                                         #       + TypePHP 禁用写法 diff 扫描
#                                         #       + strict types + PHPStan + deptrac
#                                         #       + 命名自查 + 基线只减不增
#                                         #       + 前端三道 + PHPUnit unit
#                                         #       套件（不需要数据库）
#   tools/pre-merge.sh --full             # 慢档口径：--fast 全部内容 + PHPUnit 全套
#                                         #       + 改动行覆盖率门禁（需先配库，见下）
#   tools/pre-merge.sh --typephp          # 追加 TypePHP 可选编译验证；找不到
#                                         #       编译器或项目文件时跳过不阻塞
#                                         #       （ADR-23：工具链稳定前编译
#                                         #       门禁是可选的）
#   PRE_MERGE_DB=pgsql tools/pre-merge.sh --full
#
# 数据库由环境变量配置（本脚本不启动容器、不建库）：
#   PRE_MERGE_DB            --full 必填：pgsql | mysql84（MySQL 最低 8.4 LTS）
#   PRE_MERGE_DB_HOST       默认 127.0.0.1
#   PRE_MERGE_DB_PORT       默认按库种：pgsql=5432，mysql84=3306
#   PRE_MERGE_DB_NAME       默认 sand_test
#   PRE_MERGE_DB_USER       默认 postgres（pgsql）/ root（mysql84）
#   PRE_MERGE_DB_PASSWORD   默认空
#   PRE_MERGE_BASE          命名 diff 检查的对照 ref，默认 origin/main。
#
# 现状提醒：本脚本不直接执行目录 SQL。铺库必须先在外部用统一迁移执行器
# server/plugin/sandadmin/bin/migrate.php 走账本；空库、半成品库或账本不一致会让集成测试如实失败。
#
# 依赖：php + composer（server/vendor 已装）、python3、pnpm（admin-web/ 存在时）。

set -uo pipefail

MODE=fast
TYPEPHP=0
for arg in "$@"; do
  case "$arg" in
    --fast)    MODE=fast ;;
    --full)    MODE=full ;;
    --typephp) TYPEPHP=1 ;;
    *) echo "未知参数：${arg}" >&2
       echo "用法：$0 [--fast|--full] [--typephp]" >&2
       exit 2 ;;
  esac
done

cd "$(dirname "$0")/.."
ROOT=$(pwd)
FAILED=0

step() {
  printf '\n===== %s =====\n' "$1"
}

fail() {
  printf 'FAIL: %s\n' "$1" >&2
  FAILED=1
}

fail_closed() {
  printf 'FAIL: %s\n' "$1" >&2
  exit 2
}

if [ "$MODE" = full ]; then
  if [ -z "${PRE_MERGE_DB:-}" ]; then
    cat >&2 <<'EOF'
未配置数据库：设 PRE_MERGE_DB=pgsql|mysql84 后重跑。
例：PRE_MERGE_DB=pgsql PRE_MERGE_DB_PORT=15432 \
    PRE_MERGE_DB_USER=postgres PRE_MERGE_DB_PASSWORD=<口令> tools/pre-merge.sh --full
铺库请先在外部用 server/plugin/sandadmin/bin/migrate.php 走统一迁移账本。
EOF
    fail_closed "PRE_MERGE_DB 未设置"
  else
    case "$PRE_MERGE_DB" in
      pgsql)   DEF_PORT=5432; DEF_USER=postgres; SCHEME=pgsql ;;
      mysql84) DEF_PORT=3306; DEF_USER=root;     SCHEME=mysql ;;
      *) fail_closed "PRE_MERGE_DB 只接受 pgsql|mysql84（当前：${PRE_MERGE_DB}）" ;;
    esac
    DB_HOST=${PRE_MERGE_DB_HOST:-127.0.0.1}
    DB_PORT=${PRE_MERGE_DB_PORT:-$DEF_PORT}
    DB_NAME=${PRE_MERGE_DB_NAME:-sand_test}
    DB_USER=${PRE_MERGE_DB_USER:-$DEF_USER}
    DB_PASS=${PRE_MERGE_DB_PASSWORD:-}
    RESOLVED_DB_URL="${SCHEME}://${DB_USER}${DB_PASS:+:${DB_PASS}}@${DB_HOST}:${DB_PORT}/${DB_NAME}"
    if [ -n "${SAND_TEST_DB_URL:-}" ] && [ "$SAND_TEST_DB_URL" != "$RESOLVED_DB_URL" ]; then
      fail_closed "PRE_MERGE_DB 与 SAND_TEST_DB_URL 指向不同目标，拒绝模糊配置"
    fi
    export SAND_TEST_DB_URL="$RESOLVED_DB_URL"
    echo "SAND_TEST_DB_URL=${SCHEME}://${DB_USER}@${DB_HOST}:${DB_PORT}/${DB_NAME}（口令不回显）"
  fi
fi

# ---------- 1. PHP 语法检查 ----------
step "PHP 语法检查（宿主薄壳 + plugin/sandadmin）"
(cd server && find app config support plugin/sandadmin/src plugin/sandadmin/app plugin/sandadmin/config -name '*.php' -print0 | xargs -0 -n 50 php -l > /dev/null) \
  || fail "php -l"

# ---------- 2. 模块测试目录检查 ----------
step "模块测试目录检查（src/Module ↔ tests/{Unit,Integration}/Module）"
php tools/check-module-tests.php || fail "check-module-tests"

# ---------- 3. 契约一致性 ----------
step "契约一致性（产物与 contract/openapi.yaml 逐字节比对）"
php tools/contract-build --check || fail "contract-build --check"

# ---------- 4. 路由权限门禁 ----------
step "路由权限门禁（x-permission 声明 + handler 判定 + dev 路由）"
php tools/check-route-permission.php || fail "check-route-permission"

# ---------- 5. 危险函数白名单扫描 ----------
step "危险函数白名单扫描"
(cd server && php plugin/sandadmin/tests/security/scan-dangerous-functions.php) || fail "scan-dangerous-functions"

# ---------- 6. 输入输出三条禁令扫描 ----------
step "输入输出三条禁令扫描"
(cd server && php plugin/sandadmin/tests/security/scan-input-bans.php) || fail "scan-input-bans"

# ---------- 7. 出站 HTTP 原语扫描 ----------
step "出站 HTTP 原语扫描（唯一豁免 src/Infra/Http/）"
(cd server && php plugin/sandadmin/tests/security/scan-outbound-http.php) || fail "scan-outbound-http"

# ---------- 8. 测试完整性与静态豁免只减不增 ----------
step "测试完整性与静态豁免只减不增"
php tools/check-test-integrity.php --base "${PRE_MERGE_BASE:-origin/main}" || fail "check-test-integrity"

# ---------- 8.1 数据库目标 fail-closed 回归 ----------
step "数据库目标 fail-closed 回归"
bash tests/pre-merge-db-config-test.sh || fail "pre-merge-db-config-test"

# ---------- 9. dev-only 引用门禁 ----------
step "dev-only 引用门禁（tools/dev-only-paths.txt）"
php tools/check-dev-refs.php || fail "check-dev-refs"

# ---------- 8.2 核心纯净度与发行制品门禁自测 ----------
step "核心纯净度与发行制品检查器自测（含 strict 阻断夹具）"
php tests/purity/run.php || fail "tests/purity/run.php"

# N10 SandAI 剥离合入前，当前仓库仍保留 Ai 业务实现；这里用 audit 做机器可读盘点。
# strict 模式的阻断语义不由本步骤豁免：tests/purity/run.php 每个 strict 夹具都强制验证非零拦截。
step "核心纯净度盘点（N10 前 audit；strict 阻断由自测门禁验证）"
PURITY_REPORT=$(mktemp)
if php tools/check-core-purity.php --mode=audit --json > "$PURITY_REPORT"; then
  php -r '$f=$argv[1]; $d=json_decode((string) file_get_contents($f), true); if (!is_array($d) || !isset($d["summary"]["violations"])) { fwrite(STDERR, "FAIL core purity audit 报告非法" . PHP_EOL); exit(1); } echo "核心纯净度 audit 违例数：" . $d["summary"]["violations"] . "（N10 剥离后切 strict）" . PHP_EOL;' "$PURITY_REPORT" \
    || fail "check-core-purity audit 报告"
else
  fail "check-core-purity audit"
fi
rm -f "$PURITY_REPORT"

# ---------- 9. 双库迁移内容门禁 ----------
step "双库迁移内容门禁（连续序号、配对、冻结摘要、结构单元、外键同型）"
php tools/check-db-schema.php || fail "check-db-schema"
if [ -n "${SAND_TEST_ONLINE_PLAN:-}" ]; then
  step "大表在线变更预检（SAND_TEST_ONLINE_PLAN 指定的测试计划）"
  ONLINE_PLAN_ARGS=(--plan="$SAND_TEST_ONLINE_PLAN")
  if [ "$MODE" = full ]; then
    if [ -z "${SAND_TEST_DB_URL:-}" ]; then
      fail "check-db-change --full 缺少已解析的唯一数据库目标 SAND_TEST_DB_URL"
    else
      ONLINE_PLAN_ARGS+=(--probe)
    fi
  fi
  APP_ENV=test php tools/check-db-change.php "${ONLINE_PLAN_ARGS[@]}" || fail "check-db-change"
fi

# ---------- 10. TypePHP 禁用写法扫描（diff 模式） ----------
# 存量 --all 全量会报既有可变调用/动态 include（36 条，整改是另一项工作），
# 门禁先卡增量：只查未提交改动与相对 main 差异里新增的行（typephp.md「改到哪合规到哪」）。
step "TypePHP 禁用写法扫描（diff 模式）"
php tools/typephp_check.php || fail "typephp_check"

# ---------- 11. strict types 与禁用写法 ----------
step "strict types 与禁用写法"
tools/check-strict-types.sh || fail "check-strict-types"

# ---------- 12. PHPStan level max ----------
step "PHPStan level max"
if [ ! -x server/vendor/bin/phpstan ]; then
  fail "server/vendor 未安装，先跑 cd server && composer install"
else
  (cd server && vendor/bin/phpstan analyse -c plugin/sandadmin/phpstan.neon.dist --no-progress --memory-limit=512M) || fail "phpstan"
fi

# ---------- 13. deptrac 依赖方向 ----------
step "deptrac 依赖方向（内核不依赖插件层）"
if [ ! -x server/vendor/bin/deptrac ]; then
  fail "deptrac 未安装，先跑 cd server && composer install"
else
  (cd server && vendor/bin/deptrac analyse --config-file=plugin/sandadmin/deptrac.yaml) || fail "deptrac"
fi

# ---------- 14. 命名自查（diff 口径） ----------
step "命名自查（diff：${PRE_MERGE_BASE:-origin/main}...HEAD）"
BASE=${PRE_MERGE_BASE:-origin/main}
if ! git rev-parse --verify "$BASE" >/dev/null 2>&1; then
  fail "找不到对照 ref：${BASE}（先 git fetch，或用 PRE_MERGE_BASE 指定）"
else
  DIFF=$(git diff -U0 "$BASE"...HEAD)
  echo "$DIFF" | python3 tools/naming_check.py code --allow naming-allow.txt --diff - \
    || fail "naming_check code"
  echo "$DIFF" | python3 tools/naming_check.py notes --diff - \
    || fail "naming_check notes"
  echo "$DIFF" | python3 tools/naming_check.py terms tools/naming-terms.tsv --allow naming-allow.txt --diff - \
    || fail "naming_check terms"
  MIGRATIONS=$(git diff --name-only --diff-filter=AM "$BASE"...HEAD -- 'server/plugin/sandadmin/database/migrations/*.sql' || true)
  if [ -n "$MIGRATIONS" ]; then
    # shellcheck disable=SC2086
    python3 tools/naming_check.py sql --allow naming-allow.txt $MIGRATIONS || fail "naming_check sql"
  fi

  # 基线只减不增：对照 BASE 行数不得变多；判定口径（含 BASE 侧
  # pre-merge.sh 缺失时的 fail-closed 与首次登记 bootstrap）收敛在
  # tools/check-baseline-shrink.sh，本地与 CI 同一份实现。
  step "基线只减不增（对照 ${BASE}）"
  # 显式传文件清单：BASE 侧 bootstrap 判据 grep 的是 pre-merge.sh 本文，
  # strict-types-baseline 字样必须留在本文件里，否则闸永远停在 bootstrap。
  tools/check-baseline-shrink.sh "$BASE" \
    server/plugin/sandadmin/phpstan-baseline.neon tools/strict-types-baseline.txt naming-allow.txt \
    || fail "基线只减不增（BASE=${BASE}）"

  if git cat-file -e "$BASE":tools/error-i18n-baseline.json 2>/dev/null; then
    ERROR_I18N_BASE=$(mktemp)
    git show "$BASE":tools/error-i18n-baseline.json > "$ERROR_I18N_BASE" \
      && php tools/check-error-i18n.php --check-baseline-shrink "$ERROR_I18N_BASE" \
      || fail "error-i18n 基线只减不增（BASE=${BASE}）"
    rm -f "$ERROR_I18N_BASE"
  else
    step "error-i18n 首次登记：对照 ${BASE} 源码扫描只减不增"
    ERROR_I18N_BASE_TREE=$(mktemp -d)
    if git archive "$BASE" server | tar -x -C "$ERROR_I18N_BASE_TREE"; then
      php tools/check-error-i18n.php --check-scan-shrink "$ERROR_I18N_BASE_TREE" \
        || fail "error-i18n 相对目标分支源码只减不增（BASE=${BASE}）"
    else
      fail "无法展开 BASE=${BASE} 的 server 源码用于 error-i18n 对照"
    fi
    rm -rf "$ERROR_I18N_BASE_TREE"
  fi
fi

# ---------- 15. 前端三道（admin-web/ 存在才跑） ----------
if [ -d admin-web ]; then
  step "前端：pnpm install --frozen-lockfile"
  (cd admin-web && pnpm install --frozen-lockfile) || fail "pnpm install"
  step "前端：tsc --noEmit"
  (cd admin-web && pnpm typecheck) || fail "tsc --noEmit"
  step "前端：eslint"
  (cd admin-web && pnpm lint) || fail "eslint"
  step "前端：vitest run"
  (cd admin-web && pnpm test) || fail "vitest"
fi

# ---------- 16. PHPUnit ----------
if [ "$MODE" = fast ]; then
  # 快档只跑 unit 套件：不需要数据库，三库矩阵/集成用例归 --full。
  step "PHPUnit unit 套件（--fast，无需数据库）"
  if [ ! -x server/vendor/bin/phpunit ]; then
    fail "server/vendor 未安装，先跑 cd server && composer install"
  else
    (cd server && vendor/bin/phpunit -c plugin/sandadmin/phpunit.xml.dist --testsuite unit) || fail "phpunit --testsuite unit"
  fi
else
step "PHPUnit（--full 全套，需配库）"
if [ -n "${SAND_TEST_DB_URL:-}" ]; then
  (cd server && vendor/bin/phpunit -c plugin/sandadmin/phpunit.xml.dist) || fail "phpunit"
fi

# 自跑 phpunit --coverage-clover 算改动行覆盖率，不依赖上面的全套运行；
# 无 pcov/xdebug 时它自己退 3，与 main 版一样在 --full 下必跑
step "改动行覆盖率门禁（tools/test-gate.json）"
php tools/check-diff-coverage.php || fail "check-diff-coverage"
fi

# ---------- 17. TypePHP 可选编译验证（--typephp 才跑） ----------
if [ "$TYPEPHP" = "1" ]; then
  step "TypePHP 可选编译验证"
  # 查找顺序：TYPEPHP_BIN 环境变量 → PATH 里的 typephp → ~/agent-work/grokbot/webman-typephp 下可执行文件
  TYPEPHP_BIN_FOUND="${TYPEPHP_BIN:-}"
  if [ -z "$TYPEPHP_BIN_FOUND" ] || [ ! -x "$TYPEPHP_BIN_FOUND" ]; then
      TYPEPHP_BIN_FOUND="$(command -v typephp 2>/dev/null || true)"
  fi
  if [ -z "$TYPEPHP_BIN_FOUND" ] && [ -d "$HOME/agent-work/grokbot/webman-typephp" ]; then
      TYPEPHP_BIN_FOUND="$(find "$HOME/agent-work/grokbot/webman-typephp" -maxdepth 4 -type f \
          \( -name 'typephp' -o -name 'tpc' -o -name 'tpc.php' \) -perm +111 2>/dev/null | head -1 || true)"
  fi
  if [ -z "$TYPEPHP_BIN_FOUND" ]; then
      echo "未找到 TypePHP 编译器，跳过可选编译"
  else
      # tpc 需要一个 TypePHP 项目文件（webman-typephp 插件的 typephp:compile 生成，
      # 或手工提供并用 TYPEPHP_PROJECT 指定）；编译产物只进 .typephp/build/，不改任何源文件。
      TYPEPHP_PROJECT="${TYPEPHP_PROJECT:-$ROOT/server/.typephp/project.php}"
      if [ ! -f "$TYPEPHP_PROJECT" ]; then
          echo "已找到 TypePHP 编译器（${TYPEPHP_BIN_FOUND}），但没有项目文件（${TYPEPHP_PROJECT}），跳过可选编译"
      elif [[ "$TYPEPHP_BIN_FOUND" == *.php ]]; then
          php "$TYPEPHP_BIN_FOUND" "$TYPEPHP_PROJECT" --no-progress \
              || echo "WARN TypePHP 可选编译未通过（工具链技术预览期不阻塞门禁）"
      else
          "$TYPEPHP_BIN_FOUND" "$TYPEPHP_PROJECT" --no-progress \
              || echo "WARN TypePHP 可选编译未通过（工具链技术预览期不阻塞门禁）"
      fi
  fi
fi

step "结果"
if [ "$FAILED" -eq 0 ]; then
  echo "全部门禁通过"
else
  echo "存在未过项，见上面 FAIL 标记" >&2
fi
exit "$FAILED"
