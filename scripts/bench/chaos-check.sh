#!/usr/bin/env bash
# 稳定性与故障演练：安装并发抢锁、Webman 平滑 reload、数据库断连重连。
# 用法：scripts/bench/chaos-check.sh [--db=pgsql|mysql] [--port=8791] [--output=目录]
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/../.." && pwd)
SERVER="$ROOT/server"
PORT=8791
DB_FAMILY=pgsql
OUTPUT=""
for arg in "$@"; do
  case "$arg" in
    --db=*) DB_FAMILY=${arg#--db=} ;;
    --port=*) PORT=${arg#--port=} ;;
    --output=*) OUTPUT=${arg#--output=} ;;
    --help)
      echo "用法：scripts/bench/chaos-check.sh [--db=pgsql|mysql] [--port=8791] [--output=目录]"
      exit 0
      ;;
    *) echo "未知参数：$arg" >&2; exit 2 ;;
  esac
done
[ "$DB_FAMILY" = pgsql ] || [ "$DB_FAMILY" = mysql ] || { echo "--db 只支持 pgsql/mysql" >&2; exit 2; }
if [ -z "$OUTPUT" ]; then
  OUTPUT="$SERVER/runtime/bench-chaos/$(date -u +%Y%m%dT%H%M%SZ)-$DB_FAMILY"
fi
case "$OUTPUT" in
  /*) ;;
  *) OUTPUT="$PWD/$OUTPUT" ;;
esac
mkdir -p "$OUTPUT"
command -v docker >/dev/null 2>&1 || { echo "缺少 docker" >&2; exit 2; }
command -v openssl >/dev/null 2>&1 || { echo "缺少 openssl" >&2; exit 2; }
[ -f "$SERVER/vendor/autoload.php" ] || { echo "缺少 server/vendor，先执行 cd server && composer install" >&2; exit 2; }
if [ -f "$SERVER/.env" ] && [ ! -f "$SERVER/runtime/.sand-bench-owned" ] && [ "${SAND_BENCH_ALLOW_STATE_RESET:-0}" != 1 ]; then
  echo "server/.env 已存在；为避免误删真实配置，本脚本停止。确认这是专用测试 checkout 后设 SAND_BENCH_ALLOW_STATE_RESET=1。" >&2
  exit 2
fi

RUN_ID=$(openssl rand -hex 4)
DB_PASSWORD=$(openssl rand -hex 16)
ADMIN_PASSWORD="A1$(openssl rand -hex 10)"
ADMIN_USERNAME="chaosadmin"
DB_NAME=sandchaos
CONTAINER=""
CONTAINER_LIST="$OUTPUT/.containers"
: >"$CONTAINER_LIST"
PG_IMAGE=${PG_IMAGE:-mirror.gcr.io/library/postgres:17}
MYSQL_IMAGE=${MYSQL_IMAGE:-mirror.gcr.io/library/mysql:8.4}

cleanup() {
  (cd "$SERVER" && php start.php stop >/dev/null 2>&1) || true
  while IFS= read -r name; do
    [ -n "$name" ] && docker rm -f "$name" >/dev/null 2>&1 || true
  done <"$CONTAINER_LIST"
  if [ -f "$SERVER/runtime/.sand-bench-owned" ]; then
    rm -f "$SERVER/.env" "$SERVER/runtime/install.lock" "$SERVER/runtime/setup.token" "$SERVER/runtime/installing.lock" "$SERVER/runtime/setup-ratelimit.json" "$SERVER/runtime/.sand-bench-owned"
  fi
}
trap cleanup EXIT

log() { printf '[chaos] %s\n' "$*" >&2; }

pull_image() {
  local image=$1
  if docker image inspect "$image" >/dev/null 2>&1; then
    return 0
  fi
  log "拉取测试镜像 $image"
  docker pull "$image" >/dev/null
}

prepare_server_state() {
  (cd "$SERVER" && php start.php stop >/dev/null 2>&1) || true
  mkdir -p "$SERVER/runtime"
  rm -f "$SERVER/.env" "$SERVER/runtime/install.lock" "$SERVER/runtime/setup.token" "$SERVER/runtime/installing.lock" "$SERVER/runtime/setup-ratelimit.json"
  touch "$SERVER/runtime/.sand-bench-owned"
}

start_database() {
  if [ "$DB_FAMILY" = pgsql ]; then
    CONTAINER="sandchaos-pg-$RUN_ID"
    pull_image "$PG_IMAGE"
    docker run -d --name "$CONTAINER" \
      -e POSTGRES_PASSWORD="$DB_PASSWORD" \
      -e POSTGRES_DB="$DB_NAME" \
      -p 127.0.0.1::5432 \
      "$PG_IMAGE" >/dev/null
    printf '%s\n' "$CONTAINER" >>"$CONTAINER_LIST"
    local deadline=$((SECONDS + 60))
    while [ $SECONDS -lt $deadline ]; do
      if docker exec "$CONTAINER" pg_isready -U postgres -d "$DB_NAME" >/dev/null 2>&1; then
        sleep 3
        if docker exec "$CONTAINER" pg_isready -U postgres -d "$DB_NAME" >/dev/null 2>&1; then
          docker port "$CONTAINER" 5432/tcp | head -1 | awk -F: '{print $NF}'
          return 0
        fi
      fi
      sleep 0.5
    done
  else
    CONTAINER="sandchaos-mysql-$RUN_ID"
    pull_image "$MYSQL_IMAGE"
    docker run -d --name "$CONTAINER" \
      -e MYSQL_ROOT_PASSWORD="$DB_PASSWORD" \
      -e MYSQL_DATABASE="$DB_NAME" \
      -p 127.0.0.1::3306 \
      "$MYSQL_IMAGE" >/dev/null
    printf '%s\n' "$CONTAINER" >>"$CONTAINER_LIST"
    local deadline=$((SECONDS + 90))
    while [ $SECONDS -lt $deadline ]; do
      if docker exec "$CONTAINER" mysqladmin ping -uroot -p"$DB_PASSWORD" >/dev/null 2>&1; then
        sleep 3
        if docker exec "$CONTAINER" mysqladmin ping -uroot -p"$DB_PASSWORD" >/dev/null 2>&1; then
          docker port "$CONTAINER" 3306/tcp | head -1 | awk -F: '{print $NF}'
          return 0
        fi
      fi
      sleep 1
    done
  fi
  echo "数据库容器 90 秒内未就绪" >&2
  return 1
}

start_webman_uninstalled() {
  (cd "$SERVER" && SANDADMIN_SERVER_LISTEN="http://127.0.0.1:$PORT" SANDADMIN_WEB_WORKERS="${SANDADMIN_WEB_WORKERS:-2}" php start.php start -d >"$OUTPUT/webman-start.log" 2>&1)
  local deadline=$((SECONDS + 45))
  while [ $SECONDS -lt $deadline ]; do
    if curl -fsS --max-time 2 "http://127.0.0.1:$PORT/health/live" >/dev/null 2>&1 && [ -s "$SERVER/runtime/setup.token" ]; then
      return 0
    fi
    sleep 0.3
  done
  echo "未安装 Webman 45 秒内未存活或未生成 setup.token" >&2
  return 1
}

wait_ready() {
  local deadline=$((SECONDS + 60))
  while [ $SECONDS -lt $deadline ]; do
    if curl -fsS --max-time 2 "http://127.0.0.1:$PORT/health/ready" >/dev/null 2>&1; then
      return 0
    fi
    sleep 0.5
  done
  echo "安装后 Webman 60 秒内未就绪" >&2
  return 1
}

stop_webman() {
  (cd "$SERVER" && php start.php stop >>"$OUTPUT/webman-stop.log" 2>&1) || true
}

DB_PORT=$(start_database)
if [ "$DB_FAMILY" = pgsql ]; then
  DB_USER=postgres
  DB_URL="pgsql://postgres:$DB_PASSWORD@127.0.0.1:$DB_PORT/$DB_NAME"
else
  DB_USER=root
  DB_URL="mysql://root:$DB_PASSWORD@127.0.0.1:$DB_PORT/$DB_NAME"
fi

prepare_server_state
log "启动未安装 Webman"
start_webman_uninstalled
SETUP_TOKEN=$(tr -d '\r\n' <"$SERVER/runtime/setup.token")
log "演练 1/3：首次安装并发抢锁"
php "$ROOT/scripts/bench/chaos-drills.php" \
  --mode=install-race \
  --base-url="http://127.0.0.1:$PORT" \
  --server-root="$SERVER" \
  --out="$OUTPUT/install-race.json" \
  --setup-token="$SETUP_TOKEN" \
  --db-type="$DB_FAMILY" \
  --db-host=127.0.0.1 \
  --db-port="$DB_PORT" \
  --db-name="$DB_NAME" \
  --db-user="$DB_USER" \
  --db-password="$DB_PASSWORD" \
  --db-url="$DB_URL" \
  --admin-username="$ADMIN_USERNAME" \
  --admin-password="$ADMIN_PASSWORD" \
  --concurrency="${CHAOS_INSTALL_CONCURRENCY:-6}" >"$OUTPUT/install-race.log" 2>&1 || install_ok=$?
install_ok=${install_ok:-0}
if [ "$install_ok" -eq 0 ]; then
  wait_ready
  sleep 1
fi

log "演练 2/3：持续请求期间平滑 reload"
php "$ROOT/scripts/bench/chaos-drills.php" \
  --mode=reload \
  --base-url="http://127.0.0.1:$PORT" \
  --server-root="$SERVER" \
  --out="$OUTPUT/reload.json" \
  --db-url="$DB_URL" \
  --admin-username="$ADMIN_USERNAME" \
  --admin-password="$ADMIN_PASSWORD" \
  --duration="${CHAOS_RELOAD_DURATION:-5}" \
  --concurrency="${CHAOS_RELOAD_CONCURRENCY:-6}" >"$OUTPUT/reload.log" 2>&1 || reload_ok=$?
reload_ok=${reload_ok:-0}

log "演练 3/3：数据库断连重连"
php "$ROOT/scripts/bench/chaos-drills.php" \
  --mode=reconnect \
  --base-url="http://127.0.0.1:$PORT" \
  --out="$OUTPUT/reconnect.json" \
  --db-url="$DB_URL" \
  --admin-username="$ADMIN_USERNAME" \
  --admin-password="$ADMIN_PASSWORD" >"$OUTPUT/reconnect.log" 2>&1 || reconnect_ok=$?
reconnect_ok=${reconnect_ok:-0}
stop_webman

overall=PASS
[ $install_ok -eq 0 ] && [ $reload_ok -eq 0 ] && [ $reconnect_ok -eq 0 ] || overall=FAIL
{
  echo "# SandAdmin 稳定性与故障演练报告"
  echo
  echo "- 时间（UTC）：$(date -u +%Y-%m-%dT%H:%M:%SZ)"
  echo "- 数据库：$DB_FAMILY"
  echo "- 首次安装并发抢锁：$([ $install_ok -eq 0 ] && echo PASS || echo FAIL)"
  echo "- 平滑 reload：$([ $reload_ok -eq 0 ] && echo PASS || echo FAIL)"
  echo "- 数据库断连重连：$([ $reconnect_ok -eq 0 ] && echo PASS || echo FAIL)"
  echo "- 总结果：$overall"
  echo
  echo "结构化明细：install-race.json、reload.json、reconnect.json"
} >"$OUTPUT/report.md"

echo "演练输出目录：$OUTPUT"
echo "$overall"
[ "$overall" = PASS ]
