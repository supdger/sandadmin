#!/usr/bin/env bash
# Webman 常驻内存双库压测编排：Docker 只用于受控测试库，结束即删容器。
# 用法：scripts/bench/run-dual-db.sh [--quick] [--duration=秒] [--concurrency=数] [--port=8791]
# 环境变量：PG_VERSIONS="15 17"（默认 17）、RUN_MYSQL=1、PG_IMAGE/MYSQL_IMAGE 可覆盖镜像。
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/../.." && pwd)
SERVER="$ROOT/server"
PORT=8791
DURATION=0
CONCURRENCY=0
QUICK=0
OUTPUT=""
for arg in "$@"; do
  case "$arg" in
    --quick) QUICK=1 ;;
    --duration=*) DURATION=${arg#--duration=} ;;
    --concurrency=*) CONCURRENCY=${arg#--concurrency=} ;;
    --port=*) PORT=${arg#--port=} ;;
    --output=*) OUTPUT=${arg#--output=} ;;
    --help)
      echo "用法：scripts/bench/run-dual-db.sh [--quick] [--duration=秒] [--concurrency=数] [--port=8791] [--output=目录]"
      exit 0
      ;;
    *) echo "未知参数：$arg" >&2; exit 2 ;;
  esac
done
if [ "$QUICK" = 1 ]; then
  [ "$DURATION" = 0 ] && DURATION=3
  [ "$CONCURRENCY" = 0 ] && CONCURRENCY=6
fi
[ "$DURATION" = 0 ] && DURATION=10
[ "$CONCURRENCY" = 0 ] && CONCURRENCY=12
if [ -z "$OUTPUT" ]; then
  OUTPUT="$SERVER/runtime/bench-dual-db/$(date -u +%Y%m%dT%H%M%SZ)"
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
ADMIN_USERNAME="benchadmin"
PG_VERSIONS=${PG_VERSIONS:-17}
RUN_MYSQL=${RUN_MYSQL:-1}
PG_IMAGE=${PG_IMAGE:-mirror.gcr.io/library/postgres}
MYSQL_IMAGE=${MYSQL_IMAGE:-mirror.gcr.io/library/mysql:8.4}
CONTAINER_LIST="$OUTPUT/.containers"
: >"$CONTAINER_LIST"
RESULTS=()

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

log() { printf '[bench] %s\n' "$*" >&2; }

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

wait_http_ready() {
  local deadline=$((SECONDS + 45))
  while [ $SECONDS -lt $deadline ]; do
    if curl -fsS --max-time 2 "http://127.0.0.1:$PORT/health/ready" >/dev/null 2>&1; then
      return 0
    fi
    sleep 0.3
  done
  echo "Webman 45 秒内未就绪，日志在 $SERVER/runtime/logs" >&2
  return 1
}

start_webman() {
  (cd "$SERVER" && SANDADMIN_SERVER_LISTEN="http://127.0.0.1:$PORT" SANDADMIN_WEB_WORKERS="${SANDADMIN_WEB_WORKERS:-2}" php start.php start -d >"$OUTPUT/webman-start.log" 2>&1)
  wait_http_ready
}

stop_webman() {
  (cd "$SERVER" && php start.php stop >>"$OUTPUT/webman-stop.log" 2>&1) || true
}

install_and_benchmark() {
  local family=$1 version=$2 db_port=$3 db_user=$4 db_name=$5 label=$6
  local target_out="$OUTPUT/$label"
  mkdir -p "$target_out"
  prepare_server_state
  log "初始化 $label"
  (
    cd "$SERVER"
    SAND_INSTALL_DB_PASSWORD="$DB_PASSWORD" \
    SAND_INSTALL_ADMIN_PASSWORD="$ADMIN_PASSWORD" \
    php webman sand:install \
      --db-type="$family" \
      --db-host=127.0.0.1 \
      --db-port="$db_port" \
      --db-name="$db_name" \
      --db-user="$db_user" \
      --db-tls-mode=disable \
      --admin-username="$ADMIN_USERNAME" \
      --admin-phone=13900002222 \
      --admin-nickname="压测管理员" \
      --reconfigure >"$target_out/install.log" 2>&1
  )
  log "启动 Webman（$label，端口 $PORT）"
  start_webman
  local scheme=pgsql
  [ "$family" = mysql ] && scheme=mysql
  local db_url="$scheme://$db_user:$DB_PASSWORD@127.0.0.1:$db_port/$db_name"
  log "执行压测（$label）"
  local quick_arg=()
  [ "$QUICK" = 1 ] && quick_arg=(--quick)
  local code=0
  php "$ROOT/scripts/bench/dual-db-benchmark.php" \
    --base-url="http://127.0.0.1:$PORT" \
    --db-url="$db_url" \
    --admin-username="$ADMIN_USERNAME" \
    --admin-password="$ADMIN_PASSWORD" \
    --out="$target_out" \
    --duration="$DURATION" \
    --concurrency="$CONCURRENCY" \
    "${quick_arg[@]}" >"$target_out/runner.log" 2>&1 || code=$?
  stop_webman
  if [ $code -ne 0 ]; then
    echo "$label 压测失败，详情：$target_out/runner.log" >&2
    return $code
  fi
  RESULTS+=("$label:$target_out")
  log "$label 完成：$target_out/report.md"
}

start_postgres() {
  local version=$1
  local name="sandbench-pg$version-$RUN_ID"
  pull_image "$PG_IMAGE:$version"
  docker run -d --name "$name" \
    -e POSTGRES_PASSWORD="$DB_PASSWORD" \
    -e POSTGRES_DB=sandbench \
    -p 127.0.0.1::5432 \
    "$PG_IMAGE:$version" >/dev/null
  printf '%s\n' "$name" >>"$CONTAINER_LIST"
  local deadline=$((SECONDS + 60))
  while [ $SECONDS -lt $deadline ]; do
    if docker exec "$name" pg_isready -U postgres -d sandbench >/dev/null 2>&1; then
      sleep 3
      if docker exec "$name" pg_isready -U postgres -d sandbench >/dev/null 2>&1; then
        docker port "$name" 5432/tcp | head -1 | awk -F: '{print $NF}'
        return 0
      fi
    fi
    sleep 0.5
  done
  echo "PostgreSQL $version 60 秒内未就绪" >&2
  return 1
}

start_mysql() {
  local name="sandbench-mysql84-$RUN_ID"
  pull_image "$MYSQL_IMAGE"
  docker run -d --name "$name" \
    -e MYSQL_ROOT_PASSWORD="$DB_PASSWORD" \
    -e MYSQL_DATABASE=sandbench \
    -p 127.0.0.1::3306 \
    "$MYSQL_IMAGE" >/dev/null
  printf '%s\n' "$name" >>"$CONTAINER_LIST"
  local deadline=$((SECONDS + 90))
  while [ $SECONDS -lt $deadline ]; do
    if docker exec "$name" mysqladmin ping -uroot -p"$DB_PASSWORD" >/dev/null 2>&1; then
      sleep 3
      if docker exec "$name" mysqladmin ping -uroot -p"$DB_PASSWORD" >/dev/null 2>&1; then
        docker port "$name" 3306/tcp | head -1 | awk -F: '{print $NF}'
        return 0
      fi
    fi
    sleep 1
  done
  echo "MySQL 8.4 90 秒内未就绪" >&2
  return 1
}

for version in $PG_VERSIONS; do
  pg_port=$(start_postgres "$version")
  install_and_benchmark pgsql "$version" "$pg_port" postgres sandbench "postgresql-$version"
  docker rm -f "sandbench-pg$version-$RUN_ID" >/dev/null 2>&1 || true
done

if [ "$RUN_MYSQL" = 1 ]; then
  mysql_port=$(start_mysql)
  install_and_benchmark mysql 8.4 "$mysql_port" root sandbench "mysql-8.4"
  docker rm -f "sandbench-mysql84-$RUN_ID" >/dev/null 2>&1 || true
fi

{
  echo "generated_at=$(date -u +%Y-%m-%dT%H:%M:%SZ)"
  echo "port=$PORT"
  echo "duration=$DURATION"
  echo "concurrency=$CONCURRENCY"
  for row in "${RESULTS[@]:-}"; do
    [ -n "$row" ] && echo "result=$row"
  done
} >"$OUTPUT/run.txt"

echo "压测输出目录：$OUTPUT"
