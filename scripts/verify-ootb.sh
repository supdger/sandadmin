#!/usr/bin/env bash
# 开箱即用体检：静态口径 + 干净临时目录里的 PostgreSQL/MySQL 首次安装全链路。
# 用法：scripts/verify-ootb.sh [--static]
# 默认由本脚本启动并清理受控 Docker 测试数据库；不在开发机上另留容器、数据库或临时目录。
set -euo pipefail

MODE=full
if [ "${1:-}" = "--static" ]; then
  MODE=static
elif [ "${1:-}" != "" ]; then
  echo "用法：$0 [--static]" >&2
  exit 2
fi

ROOT=$(cd "$(dirname "$0")/.." && pwd)
APP_URL=http://127.0.0.1:8791
TMP_ROOT=""
CONTAINER_IDS=()
SERVER_ACTIVE=0

step() {
  printf '\n===== %s =====\n' "$1"
}

fail() {
  printf 'FAIL: %s\n' "$1" >&2
  exit 1
}

cleanup() {
  if [ "$SERVER_ACTIVE" = 1 ] && [ -n "$TMP_ROOT" ] && [ -d "$TMP_ROOT/src/server" ]; then
    (cd "$TMP_ROOT/src/server" && php start.php stop >/dev/null 2>&1) || true
  fi
  for id in "${CONTAINER_IDS[@]:-}"; do
    [ -n "$id" ] && docker rm -f -v "$id" >/dev/null 2>&1 || true
  done
  if [ -n "$TMP_ROOT" ]; then
    rm -rf "$TMP_ROOT"
  fi
}
trap cleanup EXIT

require_cmd() {
  command -v "$1" >/dev/null 2>&1 || fail "缺少命令：$1"
}

json_code_is_ok() {
  python3 - "$1" <<'PY'
import json
import sys

with open(sys.argv[1], encoding='utf-8') as handle:
    payload = json.load(handle)
if payload.get('code') != 'OK':
    raise SystemExit(1)
PY
}

assert_port_free() {
  if php -r '$socket = @fsockopen("127.0.0.1", 8791, $errno, $errstr, 0.2); exit(is_resource($socket) ? 0 : 1);'; then
    fail "8791 已被占用；请先停止现有服务再体检"
  fi
}

wait_port_free() {
  for _ in $(seq 1 30); do
    if ! php -r '$socket = @fsockopen("127.0.0.1", 8791, $errno, $errstr, 0.2); exit(is_resource($socket) ? 0 : 1);'; then
      return 0
    fi
    sleep 1
  done
  fail "8791 未按预期释放"
}

wait_http_live() {
  for _ in $(seq 1 60); do
    code=$(curl -sS -o /dev/null -w '%{http_code}' "$APP_URL/health/live" 2>/dev/null || true)
    [ "$code" = 200 ] && return 0
    sleep 1
  done
  fail "后端没有在 8791 就绪"
}

pull_image() {
  local primary=$1
  local mirror=$2
  if docker image inspect "$primary" >/dev/null 2>&1; then
    echo "$primary"
    return 0
  fi
  if docker pull "$primary" >/dev/null 2>&1; then
    echo "$primary"
    return 0
  fi
  docker pull "$mirror" >/dev/null
  echo "$mirror"
}

start_pg() {
  local image
  image=$(pull_image postgres:17 mirror.gcr.io/library/postgres:17 | tail -1)
  local id
  id=$(docker run -d -e POSTGRES_PASSWORD=ootb_pw -e POSTGRES_DB=sandadmin -p 127.0.0.1::5432 "$image")
  CONTAINER_IDS+=("$id")
  local ready=0
  for _ in $(seq 1 60); do
    if docker exec "$id" pg_isready -U postgres -d sandadmin >/dev/null 2>&1; then
      ready=1
      break
    fi
    sleep 1
  done
  [ "$ready" = 1 ] || fail "PostgreSQL 测试库没有就绪"
  local port
  port=$(docker port "$id" 5432/tcp | awk -F: '{print $NF}' | tail -1)
  echo "$port $id"
}

start_mysql() {
  local image
  image=$(pull_image mysql:8.4 mirror.gcr.io/library/mysql:8.4 | tail -1)
  local id
  id=$(docker run -d -e MYSQL_ROOT_PASSWORD=ootb_pw -e MYSQL_DATABASE=sandadmin -p 127.0.0.1::3306 "$image")
  CONTAINER_IDS+=("$id")
  local ready=0
  for _ in $(seq 1 90); do
    if docker exec "$id" mysqladmin ping -h127.0.0.1 -uroot -pootb_pw >/dev/null 2>&1; then
      ready=1
      break
    fi
    sleep 1
  done
  [ "$ready" = 1 ] || fail "MySQL 测试库没有就绪"
  local port
  port=$(docker port "$id" 3306/tcp | awk -F: '{print $NF}' | tail -1)
  echo "$port $id"
}

stop_server() {
  if [ "$SERVER_ACTIVE" = 1 ]; then
    (cd "$TMP_ROOT/src/server" && php start.php stop >/dev/null 2>&1) || true
    SERVER_ACTIVE=0
  fi
  wait_port_free
}

reset_install_state() {
  stop_server
  rm -rf "$TMP_ROOT/src/server/runtime" "$TMP_ROOT/src/server/.env"
}

write_install_payload() {
  python3 - "$1" "$2" "$3" "$4" "$5" "$6" <<'PY'
import json
import sys

db_type, port, user, password, target, origin = sys.argv[1:7]
payload = {
    'db_type': db_type,
    'db_host': '127.0.0.1',
    'db_port': port,
    'db_name': 'sandadmin',
    'db_user': user,
    'db_password': password,
    'site_origin': origin,
    'admin_username': 'admin',
    'admin_phone': '13800000000',
    'admin_nickname': '系统管理员',
    'admin_password': 'OotbPass12345',
}
with open(target, 'w', encoding='utf-8') as handle:
    json.dump(payload, handle, ensure_ascii=False)
PY
}

assert_generated_env() {
  local env_file=$1
  [ -f "$env_file" ] || fail "安装后缺少 server/.env"
  local mode
  mode=$(stat -c '%a' "$env_file")
  [ "$mode" = 600 ] || fail "server/.env 权限应为 600，当前 $mode"
  python3 - "$env_file" <<'PY'
import re
import sys

text = open(sys.argv[1], encoding='utf-8').read()
for key in ('DB_CURSOR_HMAC_KEY', 'SAND_CRYPTO_KEY'):
    match = re.search(rf'^{key}=["\']?([^"\'\n]+)', text, re.M)
    if not match or len(match.group(1).strip()) < 32:
        raise SystemExit(1)
PY
}

assert_menus_ok() {
  python3 - "$1" <<'PY'
import json
import sys

with open(sys.argv[1], encoding='utf-8') as handle:
    payload = json.load(handle)
data = payload.get('data') or {}
items = data.get('items') if isinstance(data, dict) else None
if payload.get('code') != 'OK' or not isinstance(items, list) or not items:
    raise SystemExit(1)
PY
}

run_install_e2e() {
  local db_type=$1
  local db_port=$2
  local db_user=$3
  local db_password=$4
  local work=$TMP_ROOT/work-$db_type
  mkdir -p "$work"

  step "干净环境首次安装全链路：$db_type"
  reset_install_state
  assert_port_free

  local start_output
  local start_status=0
  start_output=$(cd "$TMP_ROOT/src/server" && php start.php start -d 2>&1) || start_status=$?
  printf '%s\n' "$start_output" | sed -E 's/[0-9a-f]{64}/<redacted>/g' >"$work/start.log"
  [ "$start_status" = 0 ] || fail "后端首次启动失败（输出已隐去令牌，见 start.log）"
  SERVER_ACTIVE=1
  wait_http_live

  [ -f "$TMP_ROOT/src/server/runtime/setup.token" ] || fail "首次启动未生成一次性安装令牌"
  local token
  token=$(tr -d '[:space:]' < "$TMP_ROOT/src/server/runtime/setup.token")
  grep -q "$token" <<<"$start_output" || fail "首次启动终端没有显示一次性安装令牌"
  if grep -q "$token" "$work/start.log"; then
    fail "启动日志不应保存一次性安装令牌"
  fi

  local page
  page=$(curl -sS -o "$work/root.html" -w '%{http_code} %{redirect_url}' "$APP_URL/")
  [ "$page" = "302 $APP_URL/install" ] || fail "未安装态访问 / 没有自动进入安装向导（实际：$page）"
  page=$(curl -sS -o "$work/install.html" -w '%{http_code}' "$APP_URL/install")
  [ "$page" = 200 ] || fail "安装向导页面不可打开（HTTP $page）"
  grep -q '<div id="root">' "$work/install.html" || fail "安装向导页面不是前端应用"

  curl -sS "$APP_URL/api/setup/status" -H 'X-Requested-With: XMLHttpRequest' >"$work/status-before.json"
  json_code_is_ok "$work/status-before.json" || fail "未安装态状态接口异常"
  python3 - "$work/status-before.json" <<'PY'
import json
import sys
payload = json.load(open(sys.argv[1], encoding='utf-8'))
if payload.get('data', {}).get('installed') is not False:
    raise SystemExit(1)
PY

  curl -sS "$APP_URL/api/setup/env-check" -H 'X-Requested-With: XMLHttpRequest' >"$work/env-check.json"
  json_code_is_ok "$work/env-check.json" || fail "环境检查接口异常"
  python3 - "$work/env-check.json" <<'PY'
import json
import sys
payload = json.load(open(sys.argv[1], encoding='utf-8'))
if payload.get('data', {}).get('passed') is not True:
    raise SystemExit(1)
PY

  write_install_payload "$db_type" "$db_port" "$db_user" "$db_password" "$work/install-payload.json" "$APP_URL"
  python3 - "$work/install-payload.json" "$work/test-db-payload.json" <<'PY'
import json
import sys
payload = json.load(open(sys.argv[1], encoding='utf-8'))
subset = {key: payload[key] for key in ('db_type', 'db_host', 'db_port', 'db_name', 'db_user', 'db_password')}
json.dump(subset, open(sys.argv[2], 'w', encoding='utf-8'), ensure_ascii=False)
PY

  curl -sS -X POST "$APP_URL/api/setup/test-db" \
    -H 'Content-Type: application/json' -H 'X-Requested-With: XMLHttpRequest' -H "X-Setup-Token: $token" \
    --data "@$work/test-db-payload.json" >"$work/test-db.json"
  json_code_is_ok "$work/test-db.json" || fail "数据库测试连接失败"

  curl -sS -X POST "$APP_URL/api/setup/install" \
    -H 'Content-Type: application/json' -H 'X-Requested-With: XMLHttpRequest' -H "X-Setup-Token: $token" \
    --data "@$work/install-payload.json" >"$work/install.json"
  json_code_is_ok "$work/install.json" || fail "网页安装接口失败"

  [ -f "$TMP_ROOT/src/server/runtime/install.lock" ] || fail "安装完成后没有自动落锁"
  [ ! -e "$TMP_ROOT/src/server/runtime/setup.token" ] || fail "安装完成后一次性令牌没有删除"
  assert_generated_env "$TMP_ROOT/src/server/.env"

  local locked=0
  for _ in $(seq 1 30); do
    page=$(curl -sS -o /dev/null -w '%{http_code} %{redirect_url}' "$APP_URL/install" 2>/dev/null || true)
    if [ "$page" = "302 $APP_URL/login" ]; then
      locked=1
      break
    fi
    sleep 1
  done
  [ "$locked" = 1 ] || fail "安装后重复访问 /install 没有受到锁定保护（实际：$page）"

  curl -sS "$APP_URL/api/setup/status" -H 'X-Requested-With: XMLHttpRequest' >"$work/status-after.json"
  json_code_is_ok "$work/status-after.json" || fail "安装后状态接口异常"
  python3 - "$work/status-after.json" <<'PY'
import json
import sys
payload = json.load(open(sys.argv[1], encoding='utf-8'))
data = payload.get('data', {})
if data.get('installed') is not True or data.get('lock_exists') is not True:
    raise SystemExit(1)
PY

  curl -sS -X POST "$APP_URL/api/setup/install" \
    -H 'Content-Type: application/json' -H 'X-Requested-With: XMLHttpRequest' \
    --data "@$work/install-payload.json" >"$work/install-repeat.json"
  python3 - "$work/install-repeat.json" <<'PY'
import json
import sys
payload = json.load(open(sys.argv[1], encoding='utf-8'))
if payload.get('code') in (None, 'OK'):
    raise SystemExit(1)
PY

  step "登录并读取真实菜单：$db_type"
  local captcha_ready=0
  for _ in $(seq 1 30); do
    curl -sS -c "$work/cookies.txt" "$APP_URL/api/admin/v1/auth/captcha" \
      -H 'X-Requested-With: XMLHttpRequest' -H "Origin: $APP_URL" >"$work/captcha.json" 2>/dev/null || true
    if json_code_is_ok "$work/captcha.json" 2>/dev/null; then
      captcha_ready=1
      break
    fi
    sleep 1
  done
  if [ "$captcha_ready" != 1 ]; then
    sed -n '1,3p' "$work/captcha.json" >&2 || true
    fail "登录验证码接口失败"
  fi
  python3 - "$work/captcha.json" "$work/captcha-id.txt" <<'PY'
import json
import sys
payload = json.load(open(sys.argv[1], encoding='utf-8'))
open(sys.argv[2], 'w', encoding='utf-8').write(payload['data']['captcha_id'])
PY
  local captcha_id
  captcha_id=$(cat "$work/captcha-id.txt")
  local dsn
  if [ "$db_type" = mysql ]; then
    dsn="mysql:host=127.0.0.1;port=$db_port;dbname=sandadmin;charset=utf8mb4"
  else
    dsn="pgsql:host=127.0.0.1;port=$db_port;dbname=sandadmin"
  fi
  php -r '$pdo = new PDO($argv[1], $argv[2], $argv[3]); $st = $pdo->prepare("SELECT centers_json FROM sand_system_login_captcha WHERE captcha_key = ?"); $st->execute([$argv[4]]); echo (string) $st->fetchColumn();' \
    "$dsn" "$db_user" "$db_password" "$captcha_id" >"$work/centers.json"
  python3 - "$captcha_id" "$work/centers.json" "$work/verify-payload.json" "$work/login-payload.json" <<'PY'
import json
import sys

captcha_id = sys.argv[1]
centers = json.load(open(sys.argv[2], encoding='utf-8'))
json.dump({'captcha_id': captcha_id, 'points': centers}, open(sys.argv[3], 'w', encoding='utf-8'))
json.dump({'username': 'admin', 'password': 'OotbPass12345', 'login_ticket': captcha_id}, open(sys.argv[4], 'w', encoding='utf-8'))
PY

  curl -sS -b "$work/cookies.txt" -c "$work/cookies.txt" -X POST "$APP_URL/api/admin/v1/auth/captcha/verify" \
    -H 'Content-Type: application/json' -H 'X-Requested-With: XMLHttpRequest' -H "Origin: $APP_URL" \
    --data "@$work/verify-payload.json" >"$work/verify.json"
  json_code_is_ok "$work/verify.json" || fail "验证码校验失败"
  curl -sS -b "$work/cookies.txt" -c "$work/cookies.txt" -X POST "$APP_URL/api/admin/v1/auth/login" \
    -H 'Content-Type: application/json' -H 'X-Requested-With: XMLHttpRequest' -H "Origin: $APP_URL" \
    --data "@$work/login-payload.json" >"$work/login.json"
  json_code_is_ok "$work/login.json" || fail "管理员登录失败"
  curl -sS -b "$work/cookies.txt" "$APP_URL/api/admin/v1/me/menus" \
    -H 'X-Requested-With: XMLHttpRequest' -H "Origin: $APP_URL" >"$work/menus.json"
  assert_menus_ok "$work/menus.json" || fail "登录后没有拿到真实菜单数据"

  echo "PASS $db_type：安装、落锁、重复安装保护、登录和菜单链路通过"
}

step "环境模板只含部署差异项"
python3 - "$ROOT/server/.env.example" <<'PY'
import re
import sys

allowed = {
    'APP_ENV', 'APP_DEBUG',
    'DB_TYPE', 'DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD',
    'DB_TLS_MODE', 'DB_TLS_CA', 'DB_TLS_CERT', 'DB_TLS_KEY',
    'DB_CONNECTION_MODE', 'DB_ALLOW_INSECURE_TRANSPORT', 'DB_INSECURE_TRANSPORT_REF',
    'CACHE_MODE', 'REDIS_HOST', 'REDIS_PORT', 'REDIS_PASSWORD', 'REDIS_DB',
    'SANDADMIN_SERVER_PORT', 'SANDADMIN_INSTANCES', 'SAND_SITE_ORIGIN',
    'SAND_IDGEN_ALLOCATION_MODE', 'DB_CURSOR_HMAC_KEY', 'SAND_CRYPTO_KEY',
}
keys = []
for line in open(sys.argv[1], encoding='utf-8'):
    match = re.match(r'^\s*([A-Z][A-Z0-9_]*)\s*=', line)
    if match:
        keys.append(match.group(1))
unknown = [key for key in keys if key not in allowed]
duplicates = sorted({key for key in keys if keys.count(key) > 1})
if unknown or duplicates:
    print('非部署差异项或重复项:', ','.join(unknown + duplicates), file=sys.stderr)
    raise SystemExit(1)
print(f'PASS .env.example（{len(keys)} 项均为部署差异项）')
PY

step "默认端口 8791 三处一致"
grep -Fq "env('SANDADMIN_SERVER_PORT') ?: 8791" "$ROOT/server/config/process.php" || fail "后端默认端口不是 8791"
grep -Fq "http://127.0.0.1:8791" "$ROOT/admin-web/vite.config.ts" || fail "前端开发代理默认不是 8791"
grep -Fq "http://127.0.0.1:8791" "$ROOT/docs/quickstart.md" || fail "快速文档没有使用 8791"
echo "PASS 8791：后端监听、前端代理、安装文档一致"

if [ "$MODE" = static ]; then
  echo "PASS 开箱即用静态体检完成"
  exit 0
fi

require_cmd git
require_cmd php
require_cmd composer
require_cmd pnpm
require_cmd curl
require_cmd python3
require_cmd docker
require_cmd awk

step "准备干净临时源码"
TMP_ROOT=$(mktemp -d /tmp/sandadmin-ootb.XXXXXX)
mkdir -p "$TMP_ROOT/src"
git -C "$ROOT" archive HEAD | tar -x -C "$TMP_ROOT/src"
[ -f "$TMP_ROOT/src/scripts/verify-ootb.sh" ] || fail "临时源码缺少体检脚本（请先提交当前改动再运行完整体检）"

step "按用户路径安装依赖并构建前端"
(cd "$TMP_ROOT/src/server" && composer install --no-dev --optimize-autoloader --no-interaction --quiet)
(cd "$TMP_ROOT/src/admin-web" && pnpm install --frozen-lockfile --silent)
(cd "$TMP_ROOT/src/admin-web" && pnpm build >/dev/null)
[ -f "$TMP_ROOT/src/server/public/index.html" ] || fail "前端构建后 server/public 仍缺少 index.html"
echo "PASS 依赖安装与前端构建；页面已自动并入 server/public"

step "启动受控测试数据库（脚本结束自动删除）"
PG_RESULT=$(start_pg | tail -1)
PG_PORT=${PG_RESULT%% *}
CONTAINER_IDS+=("${PG_RESULT##* }")
MYSQL_RESULT=$(start_mysql | tail -1)
MYSQL_PORT=${MYSQL_RESULT%% *}
CONTAINER_IDS+=("${MYSQL_RESULT##* }")
[ -n "$PG_PORT" ] || fail "PostgreSQL 测试库端口为空"
[ -n "$MYSQL_PORT" ] || fail "MySQL 测试库端口为空"

run_install_e2e pgsql "$PG_PORT" postgres ootb_pw
run_install_e2e mysql "$MYSQL_PORT" root ootb_pw
stop_server

step "开箱即用体检结果"
echo "PASS 全部通过：.env 口径、8791 一致、PostgreSQL/MySQL 首次安装、自动落锁、登录菜单链路"
