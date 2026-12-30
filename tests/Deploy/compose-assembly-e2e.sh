#!/usr/bin/env bash
# 生产 Compose 装配端到端：真实构建镜像并跑 deploy/docker 下的编排，不替换任何镜像内代码。
#   tests/Deploy/compose-assembly-e2e.sh pg|mysql
# 覆盖首装就绪、存量升级就绪、已装插件遇到不匹配镜像时先拒绝、带插件镜像升级并迁移后就绪，
# 以及装配缺失或被篡改时拒启。编排项目、镜像、卷和内网段都用独立名字，结束即删。
set -euo pipefail

case "${1:-}" in
  pg) DB=pg; DB_SERVICE=postgres ;;
  mysql) DB=mysql; DB_SERVICE=mysql ;;
  *) sed -n '2,5p' "$0" | sed 's/^# \{0,1\}//' >&2; exit 2 ;;
esac

ROOT=$(cd "$(dirname "$0")/../.." && pwd)
TMP=$(cd "$(mktemp -d "${TMPDIR:-/tmp}/sand-compose-e2e.XXXXXX")" && pwd -P)
PROJECT="sand-assembly-e2e-$DB-$$"
IMAGE="$PROJECT:local"
TREE="$TMP/tree"

compose() {
  docker compose -p "$PROJECT" -f "$TREE/deploy/docker/docker-compose.$DB.yml" -f "$TMP/override.yml" \
    --env-file "$TREE/deploy/docker/.env" "$@"
}
FINISHED=0
cleanup() {
  local code=$?
  if [ -f "$TREE/deploy/docker/.env" ]; then
    compose down -v --remove-orphans >/dev/null 2>&1 || true
  fi
  docker image rm -f "$IMAGE" >/dev/null 2>&1 || true
  rm -rf "$TMP"
  # bash 3.2 遇到未定义变量中止时会把 0 带进 EXIT；没走到末尾一律按失败退出。
  if [ "$FINISHED" = 0 ] && [ "$code" = 0 ]; then
    code=1
  fi
  exit "$code"
}
trap cleanup EXIT
fail() {
  echo "FAIL $1" >&2
  compose ps -a >&2 || true
  compose logs --no-color --tail 40 installer server >&2 || true
  exit 1
}

# 只拷受版本管理的文件，构建上下文与全新检出一致；工作区未提交的修改也会被测到。
mkdir -p "$TREE"
(cd "$ROOT" && git ls-files -z --cached --others --exclude-standard | while IFS= read -r -d '' file; do
  [ ! -e "$file" ] || printf '%s\0' "$file"
done | tar --null -cf - -T -) | tar -xf - -C "$TREE"
bash "$TREE/deploy/docker/init-env.sh" >/dev/null
cat > "$TMP/override.yml" <<YAML
services:
  server:
    image: $IMAGE
    ports: !reset []
  installer:
    image: $IMAGE
YAML

up() { compose up -d --wait --wait-timeout 300 server; }

# 输出「HTTP 状态码 装配代次」；从后端容器内访问，与生产一样只走回环。
ready_state() {
  compose exec -T server php -r '
$context = stream_context_create(["http" => ["ignore_errors" => true, "timeout" => 5]]);
$body = @file_get_contents("http://127.0.0.1:8791/health/ready", false, $context);
preg_match("/ (\d{3}) /", ($http_response_header[0] ?? "") . " ", $code);
$data = json_decode((string) $body, true);
echo $code[1] ?? "000", " ", is_array($data) ? ($data["release_id"] ?? "") : "";
'
}
image_release() {
  docker run --rm --entrypoint php "$IMAGE" -r 'echo json_decode(file_get_contents("assembly/current.json"), true)["release_id"];'
}
assert_ready() {
  local expected=$1 label=$2 state
  state=$(ready_state)
  [ "$state" = "200 $expected" ] || fail "${label}：期望 200 ${expected}，实际 $state"
  echo "PASS ${label}：/health/ready 200，装配 $expected"
}
sql() {
  if [ "$DB" = pg ]; then
    compose exec -T postgres psql -U sandadmin_admin -d sandadmin -v ON_ERROR_STOP=1 -tAc "$1"
  else
    compose exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" exec mysql -N -usandadmin sandadmin -e "$1"' sh "$1"
  fi
}

echo "== [$DB] 首装"
compose build server
first_release=$(image_release)
up || fail "首装未就绪"
assert_ready "$first_release" "首装"
compose exec -T server sh -c '! touch assembly/probe 2>/dev/null && ! mv assembly assembly.moved 2>/dev/null' \
  || fail "运行账号可以改动或替换装配目录"
echo "PASS 装配目录对运行账号只读且不可替换"

echo "== [$DB] 存量升级"
printf '\n// compose e2e: next build\n' >> "$TREE/server/config/app.php"
compose build server
second_release=$(image_release)
[ "$second_release" != "$first_release" ] || fail "新镜像没有产生新装配代次"
up || fail "存量升级未就绪"
assert_ready "$second_release" "存量升级"

echo "== [$DB] 已装插件的实例遇到零插件镜像"
plugin_sha=$(php -r 'echo hash_file("sha256", $argv[1]);' "$ROOT/tests/fixtures/probe-plugins/sand-probe/manifest.json")
sql "INSERT INTO sand_system_plugin (code, name, version, host_constraint, manifest_sha256, state) VALUES ('sand-probe', '标准探针', '0.1.0', '1.0.0', '$plugin_sha', 'installed')" >/dev/null
migrations_before=$(sql 'SELECT COUNT(*) FROM sand_system_schema_migration')
if compose run --rm --no-deps -T installer php plugin/sandadmin/bin/assembly-check.php >"$TMP/preflight.log" 2>&1; then
  fail "零插件镜像的预检没有拒绝已装插件的实例"
fi
grep -q '干净宿主发行基线' "$TMP/preflight.log" || { cat "$TMP/preflight.log" >&2; fail "预检拒绝原因不明确"; }
assert_ready "$second_release" "预检拒绝后旧版仍在服务"
printf '\n// compose e2e: mismatched build\n' >> "$TREE/server/config/app.php"
compose build server
if up >"$TMP/up.log" 2>&1; then
  fail "插件不匹配的镜像仍然启动了后端"
fi
compose logs --no-color installer >"$TMP/installer.log" 2>&1
grep -q '未执行迁移，已阻断新版后端启动' "$TMP/installer.log" || fail "安装器没有在迁移前阻断"
[ "$(sql 'SELECT COUNT(*) FROM sand_system_schema_migration')" = "$migrations_before" ] || fail "被拒绝的镜像改动了迁移账本"
echo "PASS 不匹配镜像在迁移前被拒绝"

echo "== [$DB] 带插件镜像升级"
cp -R "$ROOT/tests/fixtures/probe-plugins/sand-probe" "$TREE/server/plugin/sand-probe"
if compose build server >"$TMP/undeclared.log" 2>&1; then
  fail "带了插件目录却没声明的镜像仍然构建成功"
fi
grep -q '没有列入 SAND_ASSEMBLY_MANAGED_PLUGINS' "$TMP/undeclared.log" || fail "未声明插件的构建失败原因不明确"
echo "PASS 未声明的插件目录在构建时被拦下"
printf 'SAND_ASSEMBLY_MANAGED_PLUGINS=sand-probe\n' >> "$TREE/deploy/docker/.env"
compose build server
plugin_release=$(image_release)
export SAND_UPGRADE_RECOVERY_POINT="compose-e2e-$DB"
up || fail "带插件镜像升级未就绪"
unset SAND_UPGRADE_RECOVERY_POINT
assert_ready "$plugin_release" "带插件镜像升级"
[ "$(sql "SELECT COUNT(*) FROM sand_system_schema_migration WHERE namespace = 'sand-probe' AND status = 'applied'")" -ge 1 ] \
  || fail "插件迁移没有随升级执行"

echo "== [$DB] 装配缺失或被篡改"
refuse_start() {
  local label=$1 damage=$2 code=0
  docker run --rm --user root --entrypoint sh "$IMAGE" -c "$damage && exec timeout 20 php start.php start" \
    >"$TMP/refuse.log" 2>&1 || code=$?
  if [ "$code" = 0 ] || [ "$code" = 124 ] || ! grep -q 'KernelLocationException' "$TMP/refuse.log"; then
    tail -n 20 "$TMP/refuse.log" >&2
    fail "$label 时后端没有拒启（退出码 ${code}）"
  fi
  echo "PASS ${label}：拒启"
}
refuse_start "装配缺失" 'rm -rf assembly'
refuse_start "激活指针缺失" 'rm -f assembly/current.json'
refuse_start "装配成员被改" 'for f in assembly/releases/*/routes.json; do echo " " >> "$f"; done'
refuse_start "已登记宿主文件被改" 'echo "// tampered" >> config/app.php'

FINISHED=1
echo "OK [$DB] 生产 Compose 装配端到端通过（数据库服务 ${DB_SERVICE}）"
