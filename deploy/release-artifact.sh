#!/usr/bin/env bash
# 裸机/宝塔生产制品安装与升级。安装只做干净制品落盘；升级严格按
# 候选制品预检 → 停流量入口 → 切换制品 → 受控迁移 → 启动 → /health/ready 的顺序执行。
# 预检核对签名装配、插件账本与插件文件；不通过时不停服、不切换、不迁移。
# 用法：
#   deploy/release-artifact.sh install <制品.tar.gz> <部署根目录>
#   deploy/release-artifact.sh upgrade <制品.tar.gz> <部署根目录> --recovery-point=<备份或快照引用> [--systemd-service=<服务名>|--supervisor-program=<程序名>]
# PHP_BIN 可指定宝塔具体 PHP 8.4 路径；SAND_HEALTH_READY_URL 可覆盖就绪探针地址。
set -euo pipefail

MODE=${1:-}
if [ "$MODE" != "install" ] && [ "$MODE" != "upgrade" ]; then
  sed -n '2,10p' "$0" | sed 's/^# \{0,1\}//' >&2
  exit 2
fi
shift

ARTIFACT=${1:-}
BASE_INPUT=${2:-}
if [ -z "$ARTIFACT" ] || [ -z "$BASE_INPUT" ]; then
  echo "FAIL 缺少制品或部署根目录" >&2
  exit 2
fi
shift 2 || true

RECOVERY_POINT=""
SYSTEMD_SERVICE=""
SUPERVISOR_PROGRAM=""
while [ "$#" -gt 0 ]; do
  case "$1" in
    --recovery-point=*) RECOVERY_POINT=${1#*=} ;;
    --systemd-service=*) SYSTEMD_SERVICE=${1#*=} ;;
    --supervisor-program=*) SUPERVISOR_PROGRAM=${1#*=} ;;
    *) echo "FAIL 未知参数：$1" >&2; exit 2 ;;
  esac
  shift
done

if [ -n "$SYSTEMD_SERVICE" ] && [ -n "$SUPERVISOR_PROGRAM" ]; then
  echo "FAIL --systemd-service 与 --supervisor-program 只能二选一。" >&2
  exit 2
fi
if [ "$MODE" = "upgrade" ] && [ -z "$RECOVERY_POINT" ]; then
  echo "FAIL 升级必须传 --recovery-point=<数据库备份或快照引用>；拿不到恢复点就暂停升级。" >&2
  exit 2
fi
if [ ! -f "$ARTIFACT" ]; then
  echo "FAIL 制品不存在：$ARTIFACT" >&2
  exit 2
fi

PHP_BIN=${PHP_BIN:-php}
command -v "$PHP_BIN" >/dev/null 2>&1 || {
  echo "FAIL 找不到 PHP：$PHP_BIN" >&2
  exit 2
}
command -v tar >/dev/null 2>&1 || { echo "FAIL 找不到 tar" >&2; exit 2; }

mkdir -p "$BASE_INPUT"
BASE=$(cd "$BASE_INPUT" && pwd)
ARTIFACT_DIR=$(cd "$(dirname "$ARTIFACT")" && pwd)
ARTIFACT="$ARTIFACT_DIR/$(basename "$ARTIFACT")"
RELEASES="$BASE/releases"
SHARED_RUNTIME="$BASE/shared/runtime"
mkdir -p "$RELEASES" "$SHARED_RUNTIME"

if [ "$MODE" = "install" ] && [ -e "$BASE/current" ]; then
  echo "FAIL $BASE/current 已存在；要升级请使用 upgrade。" >&2
  exit 1
fi
if [ "$MODE" = "upgrade" ] && [ ! -L "$BASE/current" ]; then
  echo "FAIL $BASE/current 不是既有制品链接；请先备份，再按安装文档整理成制品目录。" >&2
  exit 1
fi

artifact_top() {
  local top
  top=$(tar -tzf "$ARTIFACT" 2>/dev/null | head -n 1 | cut -d/ -f1)
  if [ -z "$top" ] || [ "$top" = "." ] || [[ "$top" == *..* ]]; then
    echo "FAIL 制品顶层目录非法" >&2
    exit 1
  fi
  printf '%s\n' "$top"
}

validate_release() {
  local release_dir=$1
  "$PHP_BIN" "$release_dir/tools/check-production-routes.php" "$release_dir"
}

# 制品内的装配目录整体只读，非 root 直接 rm -rf 会因目录不可写残留半截树。
remove_tree() {
  [ -d "$1" ] || return 0
  chmod -R u+w "$1" 2>/dev/null || true
  rm -rf "$1"
}

preflight_release() {
  local release_dir=$1 checker="$1/server/plugin/sandadmin/bin/assembly-check.php"
  if [ ! -f "$checker" ]; then
    echo "FAIL 制品缺少升级前预检入口：plugin/sandadmin/bin/assembly-check.php" >&2
    return 1
  fi
  (cd "$release_dir/server" && "$PHP_BIN" plugin/sandadmin/bin/assembly-check.php)
}

prepare_release() {
  local release_dir=$1
  rm -rf "$release_dir/server/runtime"
  ln -s "$SHARED_RUNTIME" "$release_dir/server/runtime"
  if [ -f "$BASE/current/server/.env" ] && ! cmp -s "$BASE/current/server/.env" "$release_dir/server/.env" 2>/dev/null; then
    cp -p "$BASE/current/server/.env" "$release_dir/server/.env"
  fi
}

extract_release() {
  local top target tmp count
  top=$(artifact_top)
  target="$RELEASES/$top"
  if [ -d "$target" ]; then
    # 迁移失败后的安全重试会再次执行同一制品；复用前仍重新校验和接线。
    validate_release "$target" >&2 || return 1
    prepare_release "$target" || return 1
    printf '%s\n' "$target"
    return 0
  fi
  tmp="$RELEASES/.incoming.$$"
  remove_tree "$tmp"
  mkdir -p "$tmp"
  if ! tar -xzf "$ARTIFACT" -C "$tmp"; then
    remove_tree "$tmp"
    echo "FAIL 制品解包失败，未发布半截目录" >&2
    return 1
  fi
  count=$(find "$tmp" -mindepth 1 -maxdepth 1 | wc -l)
  if [ "$count" -ne 1 ] || [ ! -d "$tmp/$top" ]; then
    remove_tree "$tmp"
    echo "FAIL 制品必须只含一个顶层目录" >&2
    exit 1
  fi
  if ! validate_release "$tmp/$top" >&2; then
    remove_tree "$tmp"
    return 1
  fi
  if ! prepare_release "$tmp/$top"; then
    remove_tree "$tmp"
    return 1
  fi
  if ! mv "$tmp/$top" "$target"; then
    remove_tree "$tmp"
    echo "FAIL 制品发布到 releases 失败" >&2
    return 1
  fi
  remove_tree "$tmp"
  printf '%s\n' "$target"
}

switch_current() {
  local release_name=$1 tmp_link
  tmp_link="$BASE/.current.new.$$"
  ln -sfn "releases/$release_name" "$tmp_link"
  if ! "$PHP_BIN" -r 'rename($argv[1], $argv[2]) || exit(1);' "$tmp_link" "$BASE/current"; then
    rm -f "$tmp_link"
    echo "FAIL 切换 current 制品链接失败" >&2
    exit 1
  fi
}

stop_service() {
  if [ -n "$SYSTEMD_SERVICE" ]; then
    if systemctl stop "$SYSTEMD_SERVICE"; then
      return 0
    fi
    return 1
  fi
  if [ -n "$SUPERVISOR_PROGRAM" ]; then
    if command -v supervisorctl >/dev/null 2>&1 && supervisorctl stop "$SUPERVISOR_PROGRAM"; then
      return 0
    fi
    return 1
  fi
  if [ -f "$BASE/current/server/start.php" ]; then
    (cd "$BASE/current/server" && "$PHP_BIN" start.php stop)
  fi
}

start_service() {
  local release_dir=$1
  if [ -n "$SYSTEMD_SERVICE" ]; then
    if systemctl start "$SYSTEMD_SERVICE"; then
      return 0
    fi
    return 1
  fi
  if [ -n "$SUPERVISOR_PROGRAM" ]; then
    if command -v supervisorctl >/dev/null 2>&1 && supervisorctl start "$SUPERVISOR_PROGRAM"; then
      return 0
    fi
    return 1
  fi
  (cd "$release_dir/server" && "$PHP_BIN" start.php start -d)
}

wait_ready() {
  local release_dir=$1 attempt
  for attempt in $(seq 1 "${SAND_READY_ATTEMPTS:-30}"); do
    if "$PHP_BIN" "$release_dir/deploy/health-ready.php" >/dev/null 2>&1; then
      echo "PASS /health/ready 已就绪"
      return 0
    fi
    sleep 1
  done
  return 1
}

if [ "$MODE" = "install" ]; then
  if ! RELEASE_DIR=$(extract_release); then
    echo "FAIL 制品解包或生产校验失败，未安装。" >&2
    exit 1
  fi
  switch_current "$(basename "$RELEASE_DIR")"
  echo "PASS 生产制品已安装到 $RELEASE_DIR"
  echo "下一步：启动后端，用 SSH 回环隧道完成网页安装；不要把安装向导暴露到公网。"
  exit 0
fi

echo "== 解包并校验新版生产制品"
CANDIDATE_TOP=$(artifact_top)
CANDIDATE_REUSED=0
if [ -d "$RELEASES/$CANDIDATE_TOP" ]; then
  CANDIDATE_REUSED=1
fi
if ! RELEASE_DIR=$(extract_release); then
  echo "FAIL 制品解包或生产校验失败，未停止服务、未执行迁移。" >&2
  exit 1
fi
RELEASE_NAME=$(basename "$RELEASE_DIR")
echo "PASS 制品校验通过：$RELEASE_NAME"

echo "== 预检候选制品：签名装配、插件账本、插件文件"
if ! preflight_release "$RELEASE_DIR"; then
  # 只清本次新解包的目录：重新出的同名制品才能被解开；原有目录可能是现役版或回退目标。
  if [ "$CANDIDATE_REUSED" = "0" ]; then
    remove_tree "$RELEASE_DIR"
  else
    echo "提示：本次复用了已存在的 ${RELEASE_DIR}；要换同名新制品，先确认它不是现役版或回退目标再移走。" >&2
  fi
  echo "FAIL 候选制品与当前实例不匹配；未停止服务、未切换制品、未执行迁移。" >&2
  echo "实例装过插件时，请用含全部已装插件的实例制品升级：在构建机给 tools/build-release.sh 逐个加 --assembly-plugin-package <插件.zip>。" >&2
  exit 1
fi

echo "== 停止当前服务，阻止升级期间接流量"
if ! stop_service; then
  echo "FAIL 当前服务未能停止；未切换制品、未执行迁移。" >&2
  exit 1
fi

switch_current "$RELEASE_NAME"
echo "PASS current 已指向 $RELEASE_NAME"

echo "== 执行受控增量迁移"
set +e
(cd "$RELEASE_DIR/server" && "$PHP_BIN" plugin/sandadmin/bin/migrate.php up --recovery-point="$RECOVERY_POINT")
MIGRATION_CODE=$?
set -e
if [ "$MIGRATION_CODE" -ne 0 ]; then
  echo "FAIL 迁移未完成（退出码 ${MIGRATION_CODE}）；服务保持停止，新版不会接流量。" >&2
  echo "安全重试：修好数据库或按 migrate.php diagnose/reconcile 输出结案后，重跑同一条 upgrade 命令。" >&2
  exit "$MIGRATION_CODE"
fi
echo "PASS 迁移完成"

echo "== 对账内置管理角色权限"
set +e
(cd "$RELEASE_DIR/server" && "$PHP_BIN" webman sand:reconcile-admin)
RECONCILE_CODE=$?
set -e
if [ "$RECONCILE_CODE" -ne 0 ]; then
  echo "FAIL 内置管理角色权限对账未完成（退出码 ${RECONCILE_CODE}）；服务保持停止，新版不会接流量。" >&2
  echo "安全重试：修好数据库后重跑同一条 upgrade 命令；对账是幂等步骤。" >&2
  exit "$RECONCILE_CODE"
fi
echo "PASS 内置管理角色权限对账完成"

echo "== 启动新版并等待 /health/ready"
if ! start_service "$RELEASE_DIR"; then
  echo "FAIL 新版启动失败；请查看日志，未确认就绪前不要恢复外部流量入口。" >&2
  exit 1
fi
if ! wait_ready "$RELEASE_DIR"; then
  echo "FAIL /health/ready 未就绪；正在停止服务以保持阻断。" >&2
  stop_service || true
  echo "FAIL 已阻断升级；修好后就地重跑同一条 upgrade 命令。" >&2
  exit 1
fi

echo "PASS 升级完成：迁移先于接流量，/health/ready 已就绪"
