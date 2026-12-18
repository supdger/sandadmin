#!/usr/bin/env bash
set -Eeuo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DB_TYPE="pgsql"
APP_PORT="8792"
ORIGIN="http://127.0.0.1:${APP_PORT}"
CLIENT_IP="198.51.100.24"

usage() {
  echo "用法：tools/verify-upgrade-rollback.sh --db=pgsql|--db=mysql" >&2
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

TMP="$(mktemp -d /tmp/sandadmin-upgrade-verify-XXXXXX)"
RUN_ID="$(date +%Y%m%d%H%M%S)-$$"
BASE_VERSION="upgrade-base-${RUN_ID}"
NEW_VERSION="upgrade-new-${RUN_ID}"
BROKEN_VERSION="upgrade-broken-${RUN_ID}"
PKG="sandadmin-${BASE_VERSION}"
DEPLOY_ROOT="$TMP/deploy"
RELEASES_DIR="$DEPLOY_ROOT/releases"
SERVER_DIR=""
DB_CONTAINER=""
DB_IMAGE=""
DB_TLS_IMAGE=""
REMOVE_DB_IMAGE=0
WITNESS_PID=""
WITNESS_PORT=""
DB_PORT=""
DB_NAME="sand_upgrade_verify"
SCRATCH_DB_NAME="sand_upgrade_schema"
if [ "$DB_TYPE" = "pgsql" ]; then DB_USER="postgres"; else DB_USER="sand"; fi
DB_PASSWORD="Db$(openssl rand -hex 12)"
ADMIN_USER="upgrade_admin"
ADMIN_PHONE="13900000002"
ADMIN_PASSWORD="Upgrade$(openssl rand -hex 12)"
BUSINESS_CODE="uv$(openssl rand -hex 8)"
IDGEN_DOMAIN="uv$(openssl rand -hex 4)"
IDGEN_DEPLOYMENT="dep$(openssl rand -hex 4)"
IDGEN_RANGE_START=0
IDGEN_RANGE_END=4
TLS_DIR="$TMP/tls"
MIGRATION_VERSION=""
BUILD_ROOT="$TMP/source"
SOURCE_COMMIT="$(git -C "$ROOT" rev-parse HEAD)"
if ! git clone --quiet "$ROOT" "$BUILD_ROOT" >"$TMP/clone.log" 2>&1 \
  || ! git -C "$BUILD_ROOT" checkout --quiet --detach "$SOURCE_COMMIT" >>"$TMP/clone.log" 2>&1; then
  cat "$TMP/clone.log" >&2
  rm -rf "$TMP"
  echo "创建隔离构建工作区失败" >&2
  exit 2
fi
DIST_DIR="$BUILD_ROOT/dist"

db_connect_host() {
  if [ "$DB_TYPE" = "pgsql" ]; then
    printf 'localhost'
  else
    printf '127.0.0.1'
  fi
}

say() { printf '\n== %s ==\n' "$*"; }
print_failure_diagnostics() {
  [ -f "$TMP/backend-start.log" ] && { echo '--- backend-start.log ---' >&2; tail -n 80 "$TMP/backend-start.log" >&2; }
  [ -f "$TMP/witness.log" ] && { echo '--- witness.log ---' >&2; tail -n 40 "$TMP/witness.log" >&2; }
  if [ -n "$SERVER_DIR" ] && [ -d "$SERVER_DIR/runtime/logs" ]; then
    echo '--- server runtime logs ---' >&2
    find "$SERVER_DIR/runtime/logs" -maxdepth 1 -type f -print0 2>/dev/null | sort -z | while IFS= read -r -d '' file; do
      echo "--- ${file} ---" >&2
      tail -n 60 "$file" >&2 2>/dev/null || true
    done
  fi
}
fail() { echo "FAIL $*" >&2; print_failure_diagnostics; exit 1; }
pass() { echo "PASS $*"; }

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
  if [ -n "$WITNESS_PID" ]; then kill "$WITNESS_PID" >/dev/null 2>&1; fi
  if [ -n "$DB_CONTAINER" ]; then docker rm -f "$DB_CONTAINER" >/dev/null 2>&1; fi
  if [ -n "$DB_TLS_IMAGE" ]; then docker image rm "$DB_TLS_IMAGE" >/dev/null 2>&1; fi
  if [ "$REMOVE_DB_IMAGE" -eq 1 ] && [ -n "$DB_IMAGE" ]; then docker image rm "$DB_IMAGE" >/dev/null 2>&1; fi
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
  local target_dir="$1"
  local cursor_key crypto_key
  cursor_key="$(openssl rand -base64 32)"
  crypto_key="$(openssl rand -base64 32)"
  cat > "$target_dir/.env" <<ENVEOF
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
DB_HOST="$(db_connect_host)"
DB_PORT="${DB_PORT}"
DB_NAME="${DB_NAME}"
DB_USER="${DB_USER}"
DB_PASSWORD='${DB_PASSWORD}'
DB_TLS_MODE="verify-full"
DB_TLS_CA="${TLS_DIR}/ca.pem"
DB_CURSOR_HMAC_KEY="${cursor_key}"
CACHE_MODE="file"
SESSION_DRIVER="file"
SAND_RATE_LIMIT_DRIVER="db"
SAND_CRYPTO_KEY="v1=${crypto_key}"
ENVEOF
  chmod 600 "$target_dir/.env"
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

assert_ready_within() {
  local path="$1" expected="$2" out="$3"
  local result status seconds
  for _ in $(seq 1 40); do
    result="$(curl -sS --max-time 2 -o "$out" -w '%{http_code} %{time_total}' "${ORIGIN}${path}" 2>/dev/null)" || result=""
    if [ -n "$result" ]; then
      status="${result%% *}"
      seconds="${result##* }"
      if [ "$status" = "$expected" ] && awk -v value="$seconds" 'BEGIN{exit !(value <= 2)}'; then
        return 0
      fi
    fi
    sleep 0.5
  done
  [ -s "$out" ] && cat "$out" >&2
  fail "${path} 20 秒内未达到预期状态 ${expected}"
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
$host = getenv('VERIFY_DB_HOST') ?: ($type === 'pgsql' ? 'localhost' : '127.0.0.1');
$port = getenv('VERIFY_DB_PORT') ?: '';
$name = getenv('VERIFY_DB_NAME') ?: '';
$user = getenv('VERIFY_DB_USER') ?: '';
$password = getenv('VERIFY_DB_PASSWORD') ?: '';
$mode = $argv[1] ?? 'select1';
if ($mode === 'createdb') {
    $maintenance = getenv('VERIFY_DB_MAINTENANCE_NAME') ?: ($type === 'pgsql' ? 'postgres' : 'mysql');
    $name = $maintenance;
}
$tlsCa = getenv('VERIFY_DB_TLS_CA') ?: '';
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
if ($type === 'pgsql') {
    $dsn = "pgsql:host={$host};port={$port};dbname={$name}";
    if ($tlsCa !== '') {
        $dsn .= ';sslmode=verify-full;sslrootcert=' . $tlsCa;
    }
} else {
    $dsn = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";
    if ($tlsCa !== '') {
        $sslCaConstant = defined('Pdo\\Mysql::ATTR_SSL_CA') ? constant('Pdo\\Mysql::ATTR_SSL_CA') : PDO::MYSQL_ATTR_SSL_CA;
        $sslVerifyConstant = defined('Pdo\\Mysql::ATTR_SSL_VERIFY_SERVER_CERT') ? constant('Pdo\\Mysql::ATTR_SSL_VERIFY_SERVER_CERT') : PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT;
        $options[$sslCaConstant] = $tlsCa;
        $options[$sslVerifyConstant] = true;
    }
}
$pdo = new PDO($dsn, $user, $password, $options);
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
if ($mode === 'exec') {
    $pdo->exec($argv[2] ?? '');
    exit(0);
}
if ($mode === 'createdb') {
    $database = $argv[2] ?? '';
    if (preg_match('/\A[A-Za-z0-9_]+\z/', $database) !== 1) {
        fwrite(STDERR, "invalid database identifier\n");
        exit(2);
    }
    $quoted = $type === 'pgsql' ? '"' . $database . '"' : '`' . $database . '`';
    $pdo->exec('CREATE DATABASE ' . $quoted);
    exit(0);
}
fwrite(STDERR, "unknown mode\n");
exit(2);
PHP
}

db_env() {
  VERIFY_DB_TYPE="$DB_TYPE" \
  VERIFY_DB_HOST="$(db_connect_host)" \
  VERIFY_DB_PORT="$DB_PORT" \
  VERIFY_DB_NAME="$DB_NAME" \
  VERIFY_DB_USER="$DB_USER" \
  VERIFY_DB_PASSWORD="$DB_PASSWORD" \
  VERIFY_DB_TLS_CA="$TLS_DIR/ca.pem" \
  "$@"
}

db_exec_as() {
  local user="$1" statement="$2"
  VERIFY_DB_TYPE="$DB_TYPE" \
  VERIFY_DB_HOST="$(db_connect_host)" \
  VERIFY_DB_PORT="$DB_PORT" \
  VERIFY_DB_NAME="$DB_NAME" \
  VERIFY_DB_USER="$user" \
  VERIFY_DB_PASSWORD="$DB_PASSWORD" \
  VERIFY_DB_TLS_CA="$TLS_DIR/ca.pem" \
  php "$TMP/db-tool.php" exec "$statement"
}

db_scalar() {
  db_env php "$TMP/db-tool.php" scalar "$1"
}

db_exec() {
  db_env php "$TMP/db-tool.php" exec "$1"
}

db_create_database() {
  local user="$1" maintenance="$2" database="$3"
  VERIFY_DB_TYPE="$DB_TYPE" \
  VERIFY_DB_HOST="$(db_connect_host)" \
  VERIFY_DB_PORT="$DB_PORT" \
  VERIFY_DB_USER="$user" \
  VERIFY_DB_PASSWORD="$DB_PASSWORD" \
  VERIFY_DB_MAINTENANCE_NAME="$maintenance" \
  VERIFY_DB_TLS_CA="$TLS_DIR/ca.pem" \
  php "$TMP/db-tool.php" createdb "$database"
}

kernel_home() {
  local server_dir="$1"
  if [ -d "$server_dir/database/migrations" ]; then
    printf '%s' "$server_dir"
  elif [ -d "$server_dir/plugin/sandadmin/database/migrations" ]; then
    printf '%s' "$server_dir/plugin/sandadmin"
  else
    fail "找不到宿主迁移目录：$server_dir"
  fi
}

migration_cli() {
  local server_dir="$1"
  if [ -f "$server_dir/bin/migrate.php" ]; then
    printf '%s' "$server_dir/bin/migrate.php"
  elif [ -f "$server_dir/plugin/sandadmin/bin/migrate.php" ]; then
    printf '%s' "$server_dir/plugin/sandadmin/bin/migrate.php"
  else
    fail "找不到统一迁移执行器：$server_dir"
  fi
}

make_tls_cert() {
  local name="$1" common_name="$2" purpose="$3"
  local ext_file="$TLS_DIR/${name}-ext.cnf"
  {
    echo '[v3_req]'
    echo 'basicConstraints=CA:FALSE'
    echo 'keyUsage=digitalSignature,keyEncipherment'
    if [ "$purpose" = "server" ]; then
      echo 'extendedKeyUsage=serverAuth'
      echo 'subjectAltName=DNS:localhost,IP:127.0.0.1'
    else
      echo 'extendedKeyUsage=clientAuth'
    fi
  } > "$ext_file"
  openssl req -newkey rsa:2048 -nodes -sha256 \
    -subj "/CN=${common_name}" \
    -keyout "$TLS_DIR/${name}-key.pem" \
    -out "$TLS_DIR/${name}.csr" >/dev/null 2>&1
  openssl x509 -req -sha256 -days 2 \
    -in "$TLS_DIR/${name}.csr" \
    -CA "$TLS_DIR/ca.pem" -CAkey "$TLS_DIR/ca-key.pem" -CAcreateserial \
    -out "$TLS_DIR/${name}-cert.pem" \
    -extfile "$ext_file" -extensions v3_req >/dev/null 2>&1
  chmod 600 "$TLS_DIR/${name}-key.pem"
}

generate_tls_materials() {
  mkdir -p "$TLS_DIR"
  openssl req -x509 -newkey rsa:2048 -nodes -sha256 -days 2 \
    -subj "/CN=sand-upgrade-verify-ca" \
    -keyout "$TLS_DIR/ca-key.pem" \
    -out "$TLS_DIR/ca.pem" >/dev/null 2>&1
  chmod 600 "$TLS_DIR/ca-key.pem"
  make_tls_cert db-server 127.0.0.1 server
  make_tls_cert witness-server 127.0.0.1 server
  make_tls_cert witness-client upgrade-verify client
}

build_db_tls_image() {
  DB_TLS_IMAGE="sand-upgrade-verify-db-${RUN_ID}"
  rm -rf "$TMP/docker-context"
  mkdir -p "$TMP/docker-context/tls"
  cp "$TLS_DIR/ca.pem" "$TLS_DIR/db-server-cert.pem" "$TLS_DIR/db-server-key.pem" "$TMP/docker-context/tls/"
  if [ "$DB_TYPE" = "pgsql" ]; then
    cat > "$TMP/docker-context/Dockerfile.db" <<'DOCKERFILE'
ARG BASE_IMAGE
FROM ${BASE_IMAGE}
COPY tls/ca.pem /etc/sand-verify/ca.pem
COPY tls/db-server-cert.pem /etc/sand-verify/db-server-cert.pem
COPY tls/db-server-key.pem /etc/sand-verify/db-server-key.pem
RUN chown postgres:postgres /etc/sand-verify/db-server-key.pem \
  && chmod 600 /etc/sand-verify/db-server-key.pem \
  && chmod 644 /etc/sand-verify/ca.pem /etc/sand-verify/db-server-cert.pem
DOCKERFILE
  else
    cat > "$TMP/docker-context/Dockerfile.db" <<'DOCKERFILE'
ARG BASE_IMAGE
FROM ${BASE_IMAGE}
COPY tls/ca.pem /etc/sand-verify/ca.pem
COPY tls/db-server-cert.pem /etc/sand-verify/db-server-cert.pem
COPY tls/db-server-key.pem /etc/sand-verify/db-server-key.pem
RUN chown mysql:mysql /etc/sand-verify/db-server-key.pem \
  && chmod 600 /etc/sand-verify/db-server-key.pem \
  && chmod 644 /etc/sand-verify/ca.pem /etc/sand-verify/db-server-cert.pem
DOCKERFILE
  fi
  docker build --quiet --build-arg "BASE_IMAGE=$DB_IMAGE" -t "$DB_TLS_IMAGE" -f "$TMP/docker-context/Dockerfile.db" "$TMP/docker-context" >/dev/null \
    || fail "测试数据库 TLS 镜像构建失败"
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
  build_db_tls_image
  if [ "$DB_TYPE" = "pgsql" ]; then
    DB_CONTAINER="$(docker run -d --rm \
      -e POSTGRES_PASSWORD="$DB_PASSWORD" \
      -e POSTGRES_DB="$DB_NAME" \
      -p 127.0.0.1::5432 \
      --mount type=tmpfs,destination=/var/lib/postgresql/data \
      "$DB_TLS_IMAGE" \
      postgres -c ssl=on \
      -c ssl_cert_file=/etc/sand-verify/db-server-cert.pem \
      -c ssl_key_file=/etc/sand-verify/db-server-key.pem)"
  else
    DB_CONTAINER="$(docker run -d --rm \
      -e MYSQL_ROOT_PASSWORD="$DB_PASSWORD" \
      -e MYSQL_DATABASE="$DB_NAME" \
      -e MYSQL_USER="$DB_USER" \
      -e MYSQL_PASSWORD="$DB_PASSWORD" \
      -p 127.0.0.1::3306 \
      --mount type=tmpfs,destination=/var/lib/mysql \
      "$DB_TLS_IMAGE" \
      mysqld --require-secure-transport=ON \
      --ssl-ca=/etc/sand-verify/ca.pem \
      --ssl-cert=/etc/sand-verify/db-server-cert.pem \
      --ssl-key=/etc/sand-verify/db-server-key.pem)"
  fi
  local internal
  if [ "$DB_TYPE" = "pgsql" ]; then internal="5432/tcp"; else internal="3306/tcp"; fi
  DB_PORT="$(docker port "$DB_CONTAINER" "$internal" | head -n 1 | awk -F: '{print $NF}')"
  [ -n "$DB_PORT" ] || fail "没有拿到测试数据库映射端口"
  write_db_tool
  local ready=0
  for _ in $(seq 1 90); do
    if db_env php "$TMP/db-tool.php" select1 >/dev/null 2>&1; then
      ready=1
      break
    fi
    sleep 1
  done
  [ "$ready" -eq 1 ] || { docker logs "$DB_CONTAINER" >&2 2>&1 || true; fail "测试数据库 90 秒内未就绪"; }
  if [ "$DB_TYPE" = "pgsql" ]; then
    db_create_database postgres postgres "$SCRATCH_DB_NAME"
  else
    db_create_database root mysql "$SCRATCH_DB_NAME"
  fi
  pass "一次性 ${DB_TYPE} 数据库已就绪（127.0.0.1:${DB_PORT}）"
}

database_url() {
  local user="$1" database="$2"
  if [ "$DB_TYPE" = "pgsql" ]; then
    printf 'pgsql://%s:%s@localhost:%s/%s?sslmode=verify-full&sslrootcert=%s&connect_timeout=2' "$user" "$DB_PASSWORD" "$DB_PORT" "$database" "$TLS_DIR/ca.pem"
  else
    printf 'mysql://%s:%s@127.0.0.1:%s/%s?ssl_ca=%s&ssl_verify_server_cert=1&connect_timeout=2' "$user" "$DB_PASSWORD" "$DB_PORT" "$database" "$TLS_DIR/ca.pem"
  fi
}

registry_database_url() {
  if [ "$DB_TYPE" = "pgsql" ]; then
    database_url postgres "$DB_NAME"
  else
    database_url root "$DB_NAME"
  fi
}

write_idgen_target() {
  local dialect schema server_id
  if [ "$DB_TYPE" = "pgsql" ]; then
    dialect="postgres"
    schema="public"
    server_id="$(db_scalar 'SELECT system_identifier::text FROM pg_control_system()')"
  else
    dialect="mysql"
    schema="$DB_NAME"
    server_id="$(db_scalar 'SELECT @@server_uuid')"
  fi
  [ -n "$server_id" ] || fail "读取登记库物理身份失败"
  python3 - "$dialect" "$server_id" "$DB_NAME" "$schema" "$DB_PORT" "$(db_connect_host)" "$TMP/idgen-target.json" "$TMP/idgen-target-digest" <<'PY'
import hashlib, json, sys
payload = {
    'dialect': sys.argv[1],
    'server_id': sys.argv[2],
    'database': sys.argv[3],
    'schema': sys.argv[4],
    'host': sys.argv[6],
    'port': int(sys.argv[5]),
}
with open(sys.argv[7], 'w', encoding='utf-8') as handle:
    json.dump(payload, handle, separators=(',', ':'))
key = '|'.join([
    payload['dialect'],
    payload['server_id'].lower(),
    payload['database'],
    payload['schema'],
    payload['host'].lower(),
    str(payload['port']),
])
with open(sys.argv[8], 'w', encoding='ascii') as handle:
    handle.write('sha256:' + hashlib.sha256(key.encode('utf-8')).hexdigest())
PY
}

start_idgen_witness() {
  python3 - "$TMP/idgen-target.json" "$TMP/witness-config.json" "$IDGEN_DOMAIN" "$IDGEN_DEPLOYMENT" "$IDGEN_RANGE_START" "$IDGEN_RANGE_END" <<'PY'
import json, sys
with open(sys.argv[1], encoding='utf-8') as handle:
    target = json.load(handle)
config = {
    'domain_key': sys.argv[3],
    'deployment_key': sys.argv[4],
    'allocation_mode': 'fixed',
    'range_start': int(sys.argv[5]),
    'range_end': int(sys.argv[6]),
    'target': target,
}
with open(sys.argv[2], 'w', encoding='utf-8') as handle:
    json.dump(config, handle, separators=(',', ':'))
PY
  python3 "$ROOT/tools/verify-idgen-witness.py" \
    --config "$TMP/witness-config.json" \
    --ca "$TLS_DIR/ca.pem" \
    --cert "$TLS_DIR/witness-server-cert.pem" \
    --key "$TLS_DIR/witness-server-key.pem" \
    --port-file "$TMP/witness-port" >"$TMP/witness.log" 2>&1 &
  WITNESS_PID=$!
  local ready=0
  for _ in $(seq 1 50); do
    if ! kill -0 "$WITNESS_PID" >/dev/null 2>&1; then
      cat "$TMP/witness.log" >&2
      fail "一次性 witness 启动失败"
    fi
    if [ -s "$TMP/witness-port" ]; then ready=1; break; fi
    sleep 0.1
  done
  [ "$ready" -eq 1 ] || fail "一次性 witness 5 秒内未就绪"
  WITNESS_PORT="$(cat "$TMP/witness-port")"
  local status
  status="$(curl -sS --max-time 2 \
    --cacert "$TLS_DIR/ca.pem" \
    --cert "$TLS_DIR/witness-client-cert.pem" \
    --key "$TLS_DIR/witness-client-key.pem" \
    -o "$TMP/witness-check.json" -w '%{http_code}' \
    "https://127.0.0.1:${WITNESS_PORT}/v1/idgen/domains/${IDGEN_DOMAIN}" 2>/dev/null)" || fail "witness TLS 握手失败"
  [ "$status" = "200" ] || { cat "$TMP/witness-check.json" >&2; fail "witness 域读取状态 ${status}"; }
}

register_id_nodes() {
  local sql values node
  values=""
  for node in $(seq "$IDGEN_RANGE_START" "$IDGEN_RANGE_END"); do
    [ -z "$values" ] || values+=","
    values+="(${node}, '${IDGEN_DEPLOYMENT}', 'fixed', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
  done
  sql="INSERT INTO sand_system_id_node (node_id, deployment_key, allocation_mode, create_time, update_time) VALUES ${values}"
  db_exec "$sql"
}

configure_idgen() {
  local target_digest evidence
  write_idgen_target
  start_idgen_witness
  register_id_nodes
  target_digest="$(cat "$TMP/idgen-target-digest")"
  evidence="target=${target_digest};domain=${IDGEN_DOMAIN};independent_witness=verify/independent-witness;old_primary_isolation=verify/old-primary-isolation;clean_range=verify/clean-range;approval=verify/production-approval;deployment=${IDGEN_DEPLOYMENT};range=${IDGEN_RANGE_START}-${IDGEN_RANGE_END}"
  cat >> "$SERVER_DIR/.env" <<ENVEOF
SAND_IDGEN_ALLOCATION_MODE="fixed"
SAND_IDGEN_DOMAIN_KEY="${IDGEN_DOMAIN}"
SAND_IDGEN_DEPLOYMENT_KEY="${IDGEN_DEPLOYMENT}"
SAND_IDGEN_NODE_RANGE="${IDGEN_RANGE_START}-${IDGEN_RANGE_END}"
SAND_IDGEN_NODE_ID="0"
SAND_IDGEN_MAX_CLOCK_BACKWARDS_MS="10"
SAND_IDGEN_REGISTRY_URL="$(registry_database_url)"
SAND_IDGEN_WITNESS_URL="https://127.0.0.1:${WITNESS_PORT}"
SAND_IDGEN_WITNESS_CA="${TLS_DIR}/ca.pem"
SAND_IDGEN_WITNESS_CERT="${TLS_DIR}/witness-client-cert.pem"
SAND_IDGEN_WITNESS_KEY="${TLS_DIR}/witness-client-key.pem"
SAND_IDGEN_PRODUCTION_EVIDENCE="${evidence}"
ENVEOF
  pass "一次性 TLS 登记库与 mTLS witness 已就绪"
}

perform_login() {
  local label="$1"
  : > "$TMP/cookies.txt"
  local captcha_out="$TMP/captcha-${label}.json" status captcha_id centers points payload verify_out="$TMP/captcha-verify-${label}.json" login_out="$TMP/login-${label}.json"
  status="$(api_request GET "/api/admin/v1/auth/captcha" "" "$captcha_out")"
  [ "$status" = "200" ] || { cat "$captcha_out" >&2; fail "${label}：获取登录验证码状态 ${status}"; }
  json_check_ok "$captcha_out" || fail "${label}：验证码响应信封异常"
  captcha_id="$(json_field "$captcha_out" data.captcha_id 2>/dev/null || json_field "$captcha_out" data.captchaId 2>/dev/null || true)"
  [ -n "$captcha_id" ] || fail "${label}：验证码响应缺少 captcha_id"
  centers="$(db_scalar "SELECT centers_json FROM sand_system_login_captcha WHERE captcha_key='${captcha_id}' LIMIT 1")"
  [ -n "$centers" ] || fail "${label}：测试数据库没有验证码中心点"
  points="$(python3 - "$centers" <<'PY'
import json, sys
centers = json.loads(sys.argv[1])
print(json.dumps([int(item) for item in centers], separators=(',', ':')))
PY
)"
  payload="$(python3 - "$captcha_id" "$points" <<'PY'
import json, sys
print(json.dumps({'captcha_id': sys.argv[1], 'points': json.loads(sys.argv[2])}, separators=(',', ':')))
PY
)"
  status="$(api_request POST "/api/admin/v1/auth/captcha/verify" "$payload" "$verify_out")"
  [ "$status" = "200" ] || { cat "$verify_out" >&2; fail "${label}：验证码校验状态 ${status}"; }
  json_check_ok "$verify_out" || fail "${label}：验证码校验信封异常"

  payload="$(python3 - "$ADMIN_USER" "$ADMIN_PASSWORD" "$captcha_id" <<'PY'
import json, sys
print(json.dumps({'username': sys.argv[1], 'password': sys.argv[2], 'login_ticket': sys.argv[3]}, separators=(',', ':')))
PY
)"
  status="$(api_request POST "/api/admin/v1/auth/login" "$payload" "$login_out")"
  [ "$status" = "200" ] || { cat "$login_out" >&2; fail "${label}：真实账号密码登录状态 ${status}"; }
  json_check_ok "$login_out" || fail "${label}：登录响应信封异常"
  awk '$1 ~ /^#HttpOnly_/ && $6 == "sandadmin_session" && $7 != "" { found=1 } END { exit(found ? 0 : 1) }' "$TMP/cookies.txt" \
    || fail "${label}：登录后没有拿到 HttpOnly 会话令牌"

  local me_out="$TMP/auth-me-${label}.json"
  status="$(api_request GET "/api/admin/v1/auth/me" "" "$me_out")"
  [ "$status" = "200" ] || { cat "$me_out" >&2; fail "${label}：auth/me 状态 ${status}"; }
  json_check_ok "$me_out" || fail "${label}：auth/me 响应信封异常"
  [ "$(json_field "$me_out" data.user.username 2>/dev/null || json_field "$me_out" data.username)" = "$ADMIN_USER" ] || fail "${label}：auth/me 返回的不是初始管理员"
  pass "${label}：真实管理员账号密码登录成功"
}

switch_current() {
  local version="$1"
  local tmp_link="$DEPLOY_ROOT/.current.new.$$"
  ln -sfn "releases/$version" "$tmp_link"
  # shellcheck disable=SC2016
  php -r 'rename($argv[1], $argv[2]) || exit(1);' "$tmp_link" "$DEPLOY_ROOT/current" || fail "current 切换失败"
}

next_migration_version() {
  local migration_dir="$1"
  local latest number
  latest="$(find "$migration_dir" -maxdepth 1 -type f -name '[0-9][0-9][0-9][0-9]_*.sql' ! -name '*.down.sql' -printf '%f\n' | sort | tail -n 1)"
  [ -n "$latest" ] || fail "迁移目录为空：$migration_dir"
  number=$((10#${latest:0:4} + 1))
  printf '%04d' "$number"
}

inject_upgrade_migration() {
  local release_dir="$1"
  local kernel_dir
  kernel_dir="$(kernel_home "$release_dir/server")"
  local migration_root="$kernel_dir/database/migrations"
  MIGRATION_VERSION="$(next_migration_version "$migration_root")"
  local base="${MIGRATION_VERSION}_create_upgrade_verify"
  cat > "$migration_root/${base}.sql" <<'SQL'
-- sandadmin 1.x 宿主 · 升级验收注入迁移
-- 迁移版本（release_version）：0.0.0-upgrade-verify；兼容标记：compatible
-- PostgreSQL 15+；只在验收临时制品注入，不进仓库迁移序列。
CREATE TABLE sand_tool_upgrade_verify (
    id int GENERATED BY DEFAULT AS IDENTITY,
    note varchar(64) NOT NULL,
    create_time timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_tool_upgrade_verify PRIMARY KEY (id)
);
COMMENT ON TABLE sand_tool_upgrade_verify IS '升级验收临时表';
SQL
  cat > "$migration_root/${base}.down.sql" <<'SQL'
-- sandadmin 1.x 宿主 · 升级验收注入迁移回退
-- 迁移版本（release_version）：0.0.0-upgrade-verify；兼容标记：compatible
DROP TABLE sand_tool_upgrade_verify;
SQL
  cat > "$migration_root/mysql/${base}.sql" <<'SQL'
-- sandadmin 1.x 宿主 · 升级验收注入迁移
-- 迁移版本（release_version）：0.0.0-upgrade-verify；兼容标记：compatible
-- MySQL 8.4+；只在验收临时制品注入，不进仓库迁移序列。
CREATE TABLE sand_tool_upgrade_verify (
    id int unsigned NOT NULL AUTO_INCREMENT,
    note varchar(64) NOT NULL,
    create_time datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_tool_upgrade_verify PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin COMMENT='升级验收临时表';
SQL
  cat > "$migration_root/mysql/${base}.down.sql" <<'SQL'
-- sandadmin 1.x 宿主 · 升级验收注入迁移回退
-- 迁移版本（release_version）：0.0.0-upgrade-verify；兼容标记：compatible
DROP TABLE sand_tool_upgrade_verify;
SQL

  local source_kernel_dir
  source_kernel_dir="$(kernel_home "$BUILD_ROOT/server")"
  local builder_source="$source_kernel_dir/tests/Integration/Infra/Migration/build-reference-schema-contract.php"
  local builder_target="$kernel_dir/tests/Integration/Infra/Migration/build-reference-schema-contract.php"
  [ -f "$builder_source" ] || fail "缺少结构清单生成器：$builder_source"
  mkdir -p "$(dirname "$builder_target")"
  cp "$builder_source" "$builder_target"

  local schema_user schema_url contract_out contract_target
  if [ "$DB_TYPE" = "pgsql" ]; then
    schema_user="postgres"
    contract_target="$migration_root/schema-contract.json"
  else
    schema_user="root"
    contract_target="$migration_root/mysql/schema-contract.json"
  fi
  schema_url="$(database_url "$schema_user" "$SCRATCH_DB_NAME")"
  contract_out="$TMP/schema-contract-candidate.json"
  if [ "$DB_TYPE" = "mysql" ]; then
    db_exec_as root 'SET GLOBAL require_secure_transport=OFF'
  fi
  APP_ENV=test SAND_TEST_SCHEMA_DB_URL="$schema_url" \
    php "$builder_target" --migrations="$migration_root" >"$contract_out" 2>"$TMP/schema-contract.log" || {
      cat "$TMP/schema-contract.log" >&2
      fail "升级包结构清单生成失败"
    }
  if [ "$DB_TYPE" = "mysql" ]; then
    db_exec_as root 'SET GLOBAL require_secure_transport=ON'
  fi
  [ -s "$contract_out" ] || fail "升级包结构清单为空"
  cp "$contract_out" "$contract_target"
  rm -rf "$kernel_dir/tests"
  pass "已注入 ${MIGRATION_VERSION} 增量迁移并生成审定结构清单"
}

run_migration_up() {
  local out="$1"
  local url cli
  url="$(database_url "$DB_USER" "$DB_NAME")"
  cli="$(migration_cli "$SERVER_DIR")"
  (cd "$SERVER_DIR" && php "$cli" up --dsn="$url" --recovery-point="upgrade-verify-${RUN_ID}" >"$out" 2>&1)
}

assert_business_data() {
  local label="$1"
  [ "$(db_scalar "SELECT COUNT(*) FROM sand_system_dict_type WHERE code='${BUSINESS_CODE}'")" = "1" ] || fail "${label}：升级前业务记录丢失"
  pass "${label}：升级前业务记录完整保留"
}

assert_admin_password() {
  local label="$1" expected="$2"
  [ "$(db_scalar "SELECT password_hash FROM sand_system_user WHERE username='${ADMIN_USER}' LIMIT 1")" = "$expected" ] || fail "${label}：管理员密码散列发生变化"
  pass "${label}：管理员密码完整保留"
}

say "构建并解压基础发布包"
(cd "$BUILD_ROOT" && tools/build-release.sh "$BASE_VERSION" >"$TMP/build.log" 2>&1) || { tail -n 120 "$TMP/build.log" >&2; fail "tools/build-release.sh 失败"; }
[ -f "$DIST_DIR/${PKG}.tar.gz" ] || fail "成品包 ${PKG}.tar.gz 未生成"
mkdir "$TMP/unpacked"
tar -xzf "$DIST_DIR/${PKG}.tar.gz" -C "$TMP/unpacked"
[ -d "$TMP/unpacked/$PKG/server" ] || fail "成品包解压目录形状异常"
pass "基础发布包构建完成"

generate_tls_materials
start_database

say "部署旧版并初始化真实数据"
mkdir -p "$RELEASES_DIR"
cp -a "$TMP/unpacked/$PKG" "$RELEASES_DIR/$BASE_VERSION"
ln -s "releases/$BASE_VERSION" "$DEPLOY_ROOT/current"
SERVER_DIR="$DEPLOY_ROOT/current/server"
write_env "$SERVER_DIR"
(cd "$SERVER_DIR" && php webman sand:doctor >"$TMP/doctor.log" 2>&1) || { cat "$TMP/doctor.log" >&2; fail "sand:doctor 失败"; }
(cd "$SERVER_DIR" && SAND_INSTALL_DB_PASSWORD="$DB_PASSWORD" SAND_INSTALL_ADMIN_PASSWORD="$ADMIN_PASSWORD" php webman sand:install \
  --db-type="$DB_TYPE" --db-host="$(db_connect_host)" --db-port="$DB_PORT" --db-name="$DB_NAME" --db-user="$DB_USER" \
  --admin-username="$ADMIN_USER" --admin-phone="$ADMIN_PHONE" >"$TMP/install.log" 2>&1) || { cat "$TMP/install.log" >&2; fail "sand:install 失败"; }
pass "旧版迁移与管理员初始化完成"
PASSWORD_HASH_BEFORE="$(db_scalar "SELECT password_hash FROM sand_system_user WHERE username='${ADMIN_USER}' LIMIT 1")"
[ -n "$PASSWORD_HASH_BEFORE" ] || fail "初始化后查不到管理员"
db_exec "INSERT INTO sand_system_dict_type (code, name, remark) VALUES ('${BUSINESS_CODE}', 'UpgradeVerify', 'upgrade rollback verify')"
assert_business_data "旧版运行前"
configure_idgen

start_backend
assert_ready_within "/health/ready" "200" "$TMP/ready-before.json"
perform_login "升级前"
stop_backend
pass "旧版发布包已带真实数据运行"

say "准备新版发布包并执行增量迁移"
cp -a "$RELEASES_DIR/$BASE_VERSION" "$RELEASES_DIR/$NEW_VERSION"
rm -rf "$RELEASES_DIR/$NEW_VERSION/server/runtime"
mkdir -p "$RELEASES_DIR/$NEW_VERSION/server/runtime"
inject_upgrade_migration "$RELEASES_DIR/$NEW_VERSION"
switch_current "$NEW_VERSION"
SERVER_DIR="$DEPLOY_ROOT/current/server"
run_migration_up "$TMP/migration-up.log" || { cat "$TMP/migration-up.log" >&2; fail "新版增量迁移执行失败"; }
grep -q "host/${MIGRATION_VERSION}" "$TMP/migration-up.log" || { cat "$TMP/migration-up.log" >&2; fail "增量迁移没有执行 ${MIGRATION_VERSION}"; }
run_migration_up "$TMP/migration-up-again.log" || { cat "$TMP/migration-up-again.log" >&2; fail "增量迁移重复执行失败"; }
grep -q '无待执行迁移' "$TMP/migration-up-again.log" || { cat "$TMP/migration-up-again.log" >&2; fail "增量迁移不是幂等收口"; }
[ "$(db_scalar "SELECT COUNT(*) FROM sand_tool_upgrade_verify")" = "0" ] || fail "增量迁移验收表形状异常"
pass "增量迁移执行成功，重复执行为空且幂等"

say "新版平滑重启后核验数据与登录"
start_backend
assert_ready_within "/health/ready" "200" "$TMP/ready-upgraded.json"
assert_business_data "升级后"
assert_admin_password "升级后" "$PASSWORD_HASH_BEFORE"
perform_login "升级后"
stop_backend
pass "版本升级后数据、管理员密码与真实登录均正常"

say "注入损坏配置模拟升级失败并回滚"
cp -a "$RELEASES_DIR/$NEW_VERSION" "$RELEASES_DIR/$BROKEN_VERSION"
rm -rf "$RELEASES_DIR/$BROKEN_VERSION/server/runtime"
mkdir -p "$RELEASES_DIR/$BROKEN_VERSION/server/runtime"
printf '%s\n' '<?php return [' > "$RELEASES_DIR/$BROKEN_VERSION/server/config/database.php"
switch_current "$BROKEN_VERSION"
SERVER_DIR="$DEPLOY_ROOT/current/server"
set +e
(cd "$SERVER_DIR" && php webman start -d >"$TMP/backend-broken.log" 2>&1)
broken_start_code=$?
set -e
broken_listening=0
if [ "$broken_start_code" -eq 0 ]; then
  for _ in $(seq 1 20); do
    # shellcheck disable=SC2016
    if php -r '$port=(int)$argv[1]; $socket=@fsockopen("127.0.0.1", $port, $errno, $error, 0.2); exit(is_resource($socket) ? 0 : 1);' "$APP_PORT" >/dev/null 2>&1; then broken_listening=1; break; fi
    sleep 0.25
  done
fi
[ "$broken_listening" -eq 0 ] || fail "损坏配置的新版仍能监听，失败注入无效"
pass "损坏配置的升级包按预期无法提供服务"
"$ROOT/tools/rollback-release.sh" --root "$DEPLOY_ROOT" "$NEW_VERSION" >"$TMP/rollback.log" 2>&1 || { cat "$TMP/rollback.log" >&2; fail "回滚脚本执行失败"; }
[ "$(readlink "$DEPLOY_ROOT/current")" = "releases/$NEW_VERSION" ] || fail "current 未回滚到升级前可用版本"
SERVER_DIR="$DEPLOY_ROOT/current/server"
start_backend
assert_ready_within "/health/ready" "200" "$TMP/ready-rollback.json"
assert_business_data "回滚后"
assert_admin_password "回滚后" "$PASSWORD_HASH_BEFORE"
perform_login "回滚后"
stop_backend
pass "回滚到升级前可用版本后服务与账号恢复"

say "验证摘要"
echo "PASS db=${DB_TYPE}"
echo "PASS upgrade=${BASE_VERSION} -> ${NEW_VERSION}"
echo "PASS migration=${MIGRATION_VERSION} idempotent"
echo "PASS rollback=${BROKEN_VERSION} -> ${NEW_VERSION}"
echo "PASS 临时目录、测试容器、后台进程将在退出时清理"
