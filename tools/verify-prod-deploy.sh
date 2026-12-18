#!/usr/bin/env bash
set -Eeuo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DB_TYPE="pgsql"
APP_PORT="8791"
ORIGIN="http://127.0.0.1:${APP_PORT}"
CLIENT_IP="198.51.100.23"

usage() {
  echo "用法：tools/verify-prod-deploy.sh --db=pgsql|--db=mysql" >&2
}

while [ "$#" -gt 0 ]; do
  case "$1" in
    --db=pgsql|--db=postgres) DB_TYPE="pgsql" ;;
    --db=mysql) DB_TYPE="mysql" ;;
    -h|--help) usage; exit 0 ;;
    *) usage; echo "未知参数：$1" >&2; exit 2 ;;
  esac
  shift
done

for cmd in php composer pnpm docker curl openssl python3 tar awk sed grep; do
  if ! command -v "$cmd" >/dev/null 2>&1; then
    echo "缺少命令：$cmd" >&2
    exit 2
  fi
done
if ! docker info >/dev/null 2>&1; then
  echo "当前用户不能使用 Docker，无法提供一次性测试数据库" >&2
  exit 2
fi

TMP="$(mktemp -d /tmp/sandadmin-prod-verify-XXXXXX)"
VERSION="prod-verify-$(date +%Y%m%d%H%M%S)-$$"
PKG="sandadmin-${VERSION}"
APP_DIR=""
SERVER_DIR=""
DB_CONTAINER=""
DB_IMAGE=""
REMOVE_DB_IMAGE=0
DB_PORT=""
DB_NAME="sand_verify"
if [ "$DB_TYPE" = "pgsql" ]; then DB_USER="postgres"; else DB_USER="sand"; fi
DB_PASSWORD="Db$(openssl rand -hex 12)"
ADMIN_USER="verify_admin"
ADMIN_PHONE="13900000001"
ADMIN_PASSWORD="Verify$(openssl rand -hex 12)"
DIST_DIR="$ROOT/dist"
DIST_EXISTED=0
[ -d "$DIST_DIR" ] && DIST_EXISTED=1
mkdir -p "$DIST_DIR"
if [ -f "$DIST_DIR/releases.txt" ]; then cp "$DIST_DIR/releases.txt" "$TMP/releases.txt.backup"; fi
if [ -f "$DIST_DIR/previous" ]; then cp "$DIST_DIR/previous" "$TMP/previous.backup"; fi

say() { printf '\n== %s ==\n' "$*"; }
fail() { echo "FAIL $*" >&2; exit 1; }
pass() { echo "PASS $*"; }

restore_dist_metadata() {
  rm -rf "$DIST_DIR/build-$PKG"
  rm -f "$DIST_DIR/${PKG}.tar.gz" "$DIST_DIR/${PKG}.sbom.json" "$DIST_DIR/${PKG}.provenance.json"
  if [ -f "$TMP/releases.txt.backup" ]; then cp "$TMP/releases.txt.backup" "$DIST_DIR/releases.txt"; else rm -f "$DIST_DIR/releases.txt"; fi
  if [ -f "$TMP/previous.backup" ]; then cp "$TMP/previous.backup" "$DIST_DIR/previous"; else rm -f "$DIST_DIR/previous"; fi
  if [ "$DIST_EXISTED" -eq 0 ]; then rmdir "$DIST_DIR" 2>/dev/null || true; fi
}

stop_backend() {
  [ -n "$SERVER_DIR" ] && [ -d "$SERVER_DIR" ] || return 0
  (cd "$SERVER_DIR" && php webman stop >/dev/null 2>&1) || true
  local pid_file="$SERVER_DIR/runtime/webman.pid"
  local pid=""
  [ -f "$pid_file" ] && pid="$(cat "$pid_file" 2>/dev/null || true)"
  if [ -n "$pid" ] && kill -0 "$pid" 2>/dev/null; then
    kill "$pid" 2>/dev/null || true
    for _ in 1 2 3 4 5 6 7 8 9 10; do
      kill -0 "$pid" 2>/dev/null || break
      sleep 0.2
    done
    kill -9 "$pid" 2>/dev/null || true
  fi
  pkill -f "$SERVER_DIR/start.php" 2>/dev/null || true
}

cleanup() {
  local status=$?
  trap - EXIT
  set +e
  stop_backend
  if [ -n "$DB_CONTAINER" ]; then docker rm -f "$DB_CONTAINER" >/dev/null 2>&1; fi
  if [ "$REMOVE_DB_IMAGE" -eq 1 ] && [ -n "$DB_IMAGE" ]; then docker image rm "$DB_IMAGE" >/dev/null 2>&1; fi
  restore_dist_metadata
  rm -rf "$TMP"
  exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

json_check_ok() {
  python3 - "$1" <<'PY'
import json, sys
with open(sys.argv[1], encoding='utf-8') as handle:
    body = json.load(handle)
if body.get('code') != 'OK':
    raise SystemExit('响应 code 不是 OK：' + repr(body))
PY
}

json_check_error() {
  python3 - "$1" <<'PY'
import json, sys
with open(sys.argv[1], encoding='utf-8') as handle:
    body = json.load(handle)
if not isinstance(body.get('code'), str) or body.get('code') == 'OK' or not body.get('message'):
    raise SystemExit('不是可读 JSON 错误：' + repr(body))
PY
}

json_field() {
  python3 - "$1" "$2" <<'PY'
import json, sys
with open(sys.argv[1], encoding='utf-8') as handle:
    value = json.load(handle)
for part in sys.argv[2].split('.'):
    value = value[part]
print(value if not isinstance(value, (dict, list)) else json.dumps(value, ensure_ascii=False))
PY
}

write_env() {
  local port="$1"
  local cursor_key crypto_key
  cursor_key="$(openssl rand -base64 32)"
  crypto_key="$(openssl rand -base64 32)"
  cat > "$SERVER_DIR/.env" <<ENVEOF
APP_ENV="local"
APP_DEBUG="false"
SANDADMIN_SERVER_PORT="${APP_PORT}"
SANDADMIN_WEB_WORKERS="1"
SANDADMIN_TASK_WORKERS="1"
SANDADMIN_CACHE_MAINTENANCE_WORKERS="1"
SANDADMIN_INSTANCES="1"
SAND_SITE_ORIGIN="${ORIGIN}"
SAND_CSRF_HEADER_NAME="X-Requested-With"
SAND_CSRF_HEADER_VALUE="XMLHttpRequest"
SAND_TRUSTED_PROXIES="127.0.0.1"
DB_TYPE="${DB_TYPE}"
DB_HOST="127.0.0.1"
DB_PORT="${port}"
DB_NAME="${DB_NAME}"
DB_USER="${DB_USER}"
DB_PASSWORD='${DB_PASSWORD}'
DB_CURSOR_HMAC_KEY="${cursor_key}"
CACHE_MODE="file"
SESSION_DRIVER="file"
SAND_RATE_LIMIT_DRIVER="db"
SAND_CRYPTO_KEY="v1=${crypto_key}"
ENVEOF
  chmod 600 "$SERVER_DIR/.env"
}

start_backend() {
  (cd "$SERVER_DIR" && php webman start -d >"$TMP/backend-start.log" 2>&1) || {
    cat "$TMP/backend-start.log" >&2
    fail "后端启动命令失败"
  }
  local ready=0
  for _ in $(seq 1 60); do
    # shellcheck disable=SC2016
    if php -r '$port=(int)$argv[1]; $socket=@fsockopen("127.0.0.1", $port, $errno, $error, 0.2); exit(is_resource($socket) ? 0 : 1);' "$APP_PORT" >/dev/null 2>&1; then ready=1; break; fi
    sleep 0.25
  done
  [ "$ready" -eq 1 ] || { cat "$TMP/backend-start.log" >&2; fail "后端 15 秒内未监听 ${APP_PORT}"; }
}

assert_fast_response() {
  local path="$1" expected="$2" out="$3"
  local result status seconds
  result="$(curl -sS --max-time 2 -o "$out" -w '%{http_code} %{time_total}' "${ORIGIN}${path}" 2>/dev/null)" || fail "${path} 2 秒内没有响应"
  status="${result%% *}"
  seconds="${result##* }"
  [ "$status" = "$expected" ] || { cat "$out" >&2; fail "${path} 状态是 ${status}，预期 ${expected}"; }
  awk -v value="$seconds" 'BEGIN{exit !(value <= 2)}' || fail "${path} 响应耗时 ${seconds}s"
}

api_request() {
  local method="$1" path="$2" data="$3" out="$4"
  local args=(
    -sS --max-time 5 -o "$out" -w '%{http_code}' -X "$method"
    -H 'Accept: application/json'
    -H 'Content-Type: application/json'
    -H "Origin: ${ORIGIN}"
    -H 'X-Requested-With: XMLHttpRequest'
    -H "X-Forwarded-For: ${CLIENT_IP}"
    -H "X-Real-IP: ${CLIENT_IP}"
    -b "$TMP/cookies.txt" -c "$TMP/cookies.txt"
  )
  if [ -n "$data" ]; then
    curl "${args[@]}" --data "$data" "${ORIGIN}${path}" 2>/dev/null
  else
    curl "${args[@]}" "${ORIGIN}${path}" 2>/dev/null
  fi
}

write_db_tool() {
  cat > "$TMP/db-tool.php" <<'PHP'
<?php
$type = getenv('VERIFY_DB_TYPE') ?: '';
$host = getenv('VERIFY_DB_HOST') ?: '127.0.0.1';
$port = getenv('VERIFY_DB_PORT') ?: '';
$name = getenv('VERIFY_DB_NAME') ?: '';
$user = getenv('VERIFY_DB_USER') ?: '';
$password = getenv('VERIFY_DB_PASSWORD') ?: '';
$dsn = $type === 'pgsql'
    ? "pgsql:host={$host};port={$port};dbname={$name}"
    : "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";
$pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$mode = $argv[1] ?? 'select1';
if ($mode === 'select1') {
    echo $pdo->query('SELECT 1')->fetchColumn();
    exit(0);
}
if ($mode === 'scalar') {
    $statement = $pdo->query($argv[2] ?? '');
    $value = $statement->fetchColumn();
    echo $value === false ? '' : (string) $value;
    exit(0);
}
fwrite(STDERR, "unknown mode\n");
exit(2);
PHP
}

db_scalar() {
  VERIFY_DB_TYPE="$DB_TYPE" \
  VERIFY_DB_HOST="127.0.0.1" \
  VERIFY_DB_PORT="$DB_PORT" \
  VERIFY_DB_NAME="$DB_NAME" \
  VERIFY_DB_USER="$DB_USER" \
  VERIFY_DB_PASSWORD="$DB_PASSWORD" \
  php "$TMP/db-tool.php" scalar "$1"
}

start_database() {
  if [ "$DB_TYPE" = "pgsql" ]; then
    DB_IMAGE="postgres:15"
  else
    DB_IMAGE="mysql:8.4"
  fi
  if docker image inspect "$DB_IMAGE" >/dev/null 2>&1; then
    REMOVE_DB_IMAGE=0
  else
    REMOVE_DB_IMAGE=1
    docker pull "$DB_IMAGE" >/dev/null
  fi
  if [ "$DB_TYPE" = "pgsql" ]; then
    DB_CONTAINER="$(docker run -d --rm \
      -e POSTGRES_PASSWORD="$DB_PASSWORD" \
      -e POSTGRES_DB="$DB_NAME" \
      -p 127.0.0.1::5432 \
      --mount type=tmpfs,destination=/var/lib/postgresql/data \
      "$DB_IMAGE")"
  else
    DB_CONTAINER="$(docker run -d --rm \
      -e MYSQL_ROOT_PASSWORD="$DB_PASSWORD" \
      -e MYSQL_DATABASE="$DB_NAME" \
      -e MYSQL_USER="$DB_USER" \
      -e MYSQL_PASSWORD="$DB_PASSWORD" \
      -p 127.0.0.1::3306 \
      --mount type=tmpfs,destination=/var/lib/mysql \
      "$DB_IMAGE")"
  fi
  local internal
  if [ "$DB_TYPE" = "pgsql" ]; then internal="5432/tcp"; else internal="3306/tcp"; fi
  DB_PORT="$(docker port "$DB_CONTAINER" "$internal" | head -n 1 | awk -F: '{print $NF}')"
  [ -n "$DB_PORT" ] || fail "没有拿到测试数据库映射端口"
  write_db_tool
  local ready=0
  for _ in $(seq 1 90); do
    if VERIFY_DB_TYPE="$DB_TYPE" VERIFY_DB_HOST=127.0.0.1 VERIFY_DB_PORT="$DB_PORT" VERIFY_DB_NAME="$DB_NAME" VERIFY_DB_USER="$DB_USER" VERIFY_DB_PASSWORD="$DB_PASSWORD" php "$TMP/db-tool.php" select1 >/dev/null 2>&1; then
      ready=1
      break
    fi
    sleep 1
  done
  [ "$ready" -eq 1 ] || { docker logs "$DB_CONTAINER" >&2 2>&1 || true; fail "测试数据库 90 秒内未就绪"; }
  pass "一次性 ${DB_TYPE} 数据库已就绪（127.0.0.1:${DB_PORT}）"
}

verify_package_hygiene() {
  [ -d "$APP_DIR/server" ] || fail "成品包缺少 server/"
  if [ -n "$(find "$APP_DIR" -iname '*sandadmin-artd*' -print -quit)" ]; then fail "成品包混入 sandadmin-artd"; fi
  if [ -n "$(find "$APP_DIR" -type d -name output -print -quit)" ]; then fail "成品包混入 output/"; fi
  if [ -n "$(find "$APP_DIR" -type f \( -name '*.log' -o -name '*.tmp' \) -print -quit)" ]; then fail "成品包混入临时日志"; fi
  if grep -R -I -n -F '../contract' "$APP_DIR" >/dev/null 2>&1; then fail "成品包仍引用上级 ../contract"; fi
  # shellcheck disable=SC2016
  php -r '$f=$argv[1]; $j=json_decode(file_get_contents($f), true); if (!is_array($j)) exit(1); foreach (($j["repositories"] ?? []) as $r) { if (($r["type"] ?? "") === "path") exit(2); } exit(0);' "$APP_DIR/server/composer.json" || fail "成品包 composer.json 不应保留 path 仓库"
  if [ -n "$(find "$APP_DIR/server/vendor" -maxdepth 2 -type d \( -name 'sand-core' -o -name 'sand-package' \) -print -quit 2>/dev/null)" ]; then fail "未发 Packagist 的自定义代码混入 vendor/"; fi
  pass "成品包卫生检查通过"
}

verify_database_failure() {
  say "连库失败不挂死检查"
  write_env "1"
  start_backend
  assert_fast_response "/health/live" "200" "$TMP/live-down.json"
  assert_fast_response "/api/admin/v1/me/menus" "503" "$TMP/api-down.json"
  json_check_error "$TMP/api-down.json" || fail "业务接口断库时不是可读 JSON 错误"
  local pid_file="$SERVER_DIR/runtime/webman.pid" pid=""
  [ -f "$pid_file" ] && pid="$(cat "$pid_file")"
  [ -n "$pid" ] || fail "断库启动后缺少 webman pid"
  sleep 3
  kill -0 "$pid" 2>/dev/null || fail "断库后进程退出，不符合不挂死要求"
  [ "$(cat "$pid_file")" = "$pid" ] || fail "断库后进程反复重启，pid 发生变化"
  pass "断库时 /health/live 2 秒内 200，业务接口 2 秒内返回 JSON 503，进程未反复重启"
  stop_backend
}

run_install_and_login_checks() {
  say "正常初始化与真实账号密码登录闭环"
  write_env "$DB_PORT"
  (cd "$SERVER_DIR" && php webman sand:doctor >"$TMP/doctor.log" 2>&1) || { cat "$TMP/doctor.log" >&2; fail "sand:doctor 失败"; }
  pass "sand:doctor 通过"
  (cd "$SERVER_DIR" && SAND_INSTALL_DB_PASSWORD="$DB_PASSWORD" SAND_INSTALL_ADMIN_PASSWORD="$ADMIN_PASSWORD" php webman sand:install \
    --db-type="$DB_TYPE" --db-host=127.0.0.1 --db-port="$DB_PORT" --db-name="$DB_NAME" --db-user="$DB_USER" \
    --admin-username="$ADMIN_USER" --admin-phone="$ADMIN_PHONE" >"$TMP/install.log" 2>&1) || { cat "$TMP/install.log" >&2; fail "sand:install 失败"; }
  pass "迁移与管理员初始化完成"

  local hash_before
  hash_before="$(db_scalar "SELECT password_hash FROM sand_system_user WHERE username='${ADMIN_USER}' LIMIT 1")"
  [ -n "$hash_before" ] || fail "初始化后查不到管理员"

  start_backend
  assert_fast_response "/health/ready" "200" "$TMP/live-up.json"
  pass "后端就绪"

  local index_out="$TMP/index.html" asset asset_out="$TMP/asset.out"
  curl -fsS --max-time 5 "${ORIGIN}/index.html" -o "$index_out" || fail "index.html 未返回 200"
  asset="$(grep -oE '"/assets/[^"]+"' "$index_out" | head -n 1 | tr -d '"' || true)"
  [ -n "$asset" ] || fail "index.html 中没有 /assets/* 资源"
  local asset_status
  asset_status="$(curl -fsS --max-time 5 -o "$asset_out" -w '%{http_code}' "${ORIGIN}${asset}" 2>/dev/null || true)"
  [ "$asset_status" = "200" ] || fail "静态资源 ${asset} 未返回 200"
  pass "静态前端入口与资源返回 200"

  : > "$TMP/cookies.txt"
  local captcha_out="$TMP/captcha.json" status captcha_id centers points payload verify_out="$TMP/captcha-verify.json" login_out="$TMP/login.json"
  status="$(api_request GET "/api/admin/v1/auth/captcha" "" "$captcha_out")"
  [ "$status" = "200" ] || { cat "$captcha_out" >&2; fail "获取登录验证码状态 ${status}"; }
  json_check_ok "$captcha_out" || fail "验证码响应信封异常"
  captcha_id="$(json_field "$captcha_out" data.captchaId)"
  centers="$(db_scalar "SELECT centers_json FROM sand_system_login_captcha WHERE captcha_key='${captcha_id}' LIMIT 1")"
  [ -n "$centers" ] || fail "测试数据库没有验证码中心点"
  points="$(python3 - "$centers" <<'PY'
import json, sys
centers = json.loads(sys.argv[1])
print(json.dumps([int(item) for item in centers], separators=(',', ':')))
PY
)"
  payload="$(python3 - "$captcha_id" "$points" <<'PY'
import json, sys
print(json.dumps({'captchaId': sys.argv[1], 'points': json.loads(sys.argv[2])}, separators=(',', ':')))
PY
)"
  status="$(api_request POST "/api/admin/v1/auth/captcha/verify" "$payload" "$verify_out")"
  [ "$status" = "200" ] || { cat "$verify_out" >&2; fail "验证码校验状态 ${status}"; }
  json_check_ok "$verify_out" || fail "验证码校验信封异常"

  payload="$(python3 - "$ADMIN_USER" "$ADMIN_PASSWORD" "$captcha_id" <<'PY'
import json, sys
print(json.dumps({'username': sys.argv[1], 'password': sys.argv[2], 'login_ticket': sys.argv[3]}, separators=(',', ':')))
PY
)"
  status="$(api_request POST "/api/admin/v1/auth/login" "$payload" "$login_out")"
  [ "$status" = "200" ] || { cat "$login_out" >&2; fail "真实账号密码登录状态 ${status}"; }
  json_check_ok "$login_out" || fail "登录响应信封异常"
  grep -qi '^[^#]*sandadmin_session[[:space:]]' "$TMP/cookies.txt" || fail "登录后没有拿到 sandadmin_session HttpOnly 会话令牌"
  pass "真实管理员账号密码登录成功，拿到 HttpOnly 会话令牌"

  local me_out="$TMP/auth-me.json"
  status="$(api_request GET "/api/admin/v1/auth/me" "" "$me_out")"
  [ "$status" = "200" ] || { cat "$me_out" >&2; fail "auth/me 状态 ${status}"; }
  json_check_ok "$me_out" || fail "auth/me 响应信封异常"
  [ "$(json_field "$me_out" data.user.username 2>/dev/null || json_field "$me_out" data.username)" = "$ADMIN_USER" ] || fail "auth/me 返回的不是初始化管理员"
  pass "auth/me 返回初始化管理员"

  local endpoint out
  for endpoint in /api/admin/v1/me/menus /api/admin/v1/users /api/admin/v1/roles /api/admin/v1/dicts /api/admin/v1/plugins/installed; do
    out="$TMP/$(echo "$endpoint" | tr '/-' '__').json"
    status="$(api_request GET "$endpoint" "" "$out")"
    [ "$status" = "200" ] || { cat "$out" >&2; fail "${endpoint} 状态 ${status}"; }
    json_check_ok "$out" || fail "${endpoint} 响应信封异常"
  done
  pass "菜单、用户、角色、字典、插件接口返回正常"

  local login_ip
  login_ip="$(db_scalar "SELECT ip FROM sand_system_login_log WHERE username_input='${ADMIN_USER}' AND succeeded=true ORDER BY id DESC LIMIT 1")"
  [ "$login_ip" = "$CLIENT_IP" ] || fail "反向代理头未生效，登录日志 IP 是 ${login_ip:-空}，预期 ${CLIENT_IP}"
  pass "X-Forwarded-For / X-Real-IP 反代场景验证通过"

  say "重复安装保护"
  (cd "$SERVER_DIR" && SAND_INSTALL_DB_PASSWORD="$DB_PASSWORD" SAND_INSTALL_ADMIN_PASSWORD="Changed$(openssl rand -hex 12)" php webman sand:install \
    --db-type="$DB_TYPE" --db-host=127.0.0.1 --db-port="$DB_PORT" --db-name="$DB_NAME" --db-user="$DB_USER" \
    --admin-username="$ADMIN_USER" --admin-phone="$ADMIN_PHONE" >"$TMP/install-again.log" 2>&1) || { cat "$TMP/install-again.log" >&2; fail "重复安装命令失败"; }
  grep -q '跳过且不覆盖密码' "$TMP/install-again.log" || { cat "$TMP/install-again.log" >&2; fail "重复安装没有明确跳过覆盖密码"; }
  [ "$(db_scalar "SELECT password_hash FROM sand_system_user WHERE username='${ADMIN_USER}' LIMIT 1")" = "$hash_before" ] || fail "重复安装覆盖了管理员密码"
  pass "重复安装未覆盖管理员密码或破坏数据"
}

say "构建并解压成品发布包"
(cd "$ROOT" && tools/build-release.sh "$VERSION" >"$TMP/build.log" 2>&1) || { tail -n 120 "$TMP/build.log" >&2; fail "tools/build-release.sh 失败"; }
[ -f "$DIST_DIR/${PKG}.tar.gz" ] || fail "成品包 ${PKG}.tar.gz 未生成"
mkdir "$TMP/unpacked"
tar -xzf "$DIST_DIR/${PKG}.tar.gz" -C "$TMP/unpacked"
APP_DIR="$TMP/unpacked/$PKG"
SERVER_DIR="$APP_DIR/server"
[ -d "$APP_DIR" ] || fail "成品包解压目录形状异常"
verify_package_hygiene

verify_database_failure
start_database
run_install_and_login_checks

stop_backend

say "验证摘要"
echo "PASS db=${DB_TYPE}"
echo "PASS package=${PKG}.tar.gz"
echo "PASS hygiene / broken-db / install / login / reverse-proxy / repeat-install"
echo "PASS 临时目录、测试容器、发布后产物将在退出时清理"
