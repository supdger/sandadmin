#!/usr/bin/env bash
# 一键拉起零 Mock 真实全栈。只依赖 Docker Compose 标准能力，兼容 OrbStack。

set -euo pipefail

ROOT_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
RUNTIME_DIR="$ROOT_DIR/tools/dev-stack/.runtime"
DB_TYPE=pgsql
RESET=0

usage() {
  cat <<'TXT'
用法：bash tools/dev-stack/up.sh [--db=pgsql|mysql] [--reset]
  --db=pgsql   默认，使用 PostgreSQL 15
  --db=mysql   使用 MySQL 8.4
  --reset      停止并删除本开发栈数据卷后重建（只影响 sandadmin-fullstack compose 项目）
TXT
}

for arg in "$@"; do
  case "$arg" in
    --db=pgsql|--db=postgresql|--db=postgres)
      DB_TYPE=pgsql
      ;;
    --db=mysql)
      DB_TYPE=mysql
      ;;
    --reset)
      RESET=1
      ;;
    --help|-h)
      usage
      exit 0
      ;;
    *)
      echo "未知参数：$arg" >&2
      usage >&2
      exit 2
      ;;
  esac
done

if ! command -v docker >/dev/null 2>&1; then
  echo "FAIL 未找到 docker 命令；请安装 Docker Engine 或 OrbStack 后重试" >&2
  exit 1
fi
if ! docker compose version >/dev/null 2>&1; then
  echo "FAIL 未找到 docker compose 子命令；请安装 Compose v2（OrbStack 自带兼容实现）" >&2
  exit 1
fi
if ! docker info >/dev/null 2>&1; then
  echo "FAIL Docker 守护进程不可用；请先启动 Docker/OrbStack" >&2
  exit 1
fi

mkdir -p "$RUNTIME_DIR"
ENV_FILE="$RUNTIME_DIR/fullstack-$DB_TYPE.env"
STATE_FILE="$RUNTIME_DIR/current-db"

random_hex() {
  if command -v php >/dev/null 2>&1; then
    php -r 'echo bin2hex(random_bytes(32));'
  else
    openssl rand -hex 32
  fi
}

random_crypto_key() {
  if command -v php >/dev/null 2>&1; then
    php -r 'echo "v1=" . base64_encode(random_bytes(32));'
  else
    printf 'v1=%s' "$(openssl rand -base64 32)"
  fi
}

if [[ ! -f "$ENV_FILE" ]]; then
  HTTP_PORT=${HTTP_PORT:-5173}
  BACKEND_PORT=${BACKEND_PORT:-8787}
  cat > "$ENV_FILE" <<EOF
# 本地开发栈自动生成；不进仓库，不含生产用途密钥。
COMPOSE_PROJECT_NAME=sandadmin-fullstack
HTTP_PORT=$HTTP_PORT
BACKEND_PORT=$BACKEND_PORT
SAND_SITE_ORIGIN=http://localhost:$HTTP_PORT
DB_TYPE=$DB_TYPE
DB_PORT=$( [[ "$DB_TYPE" == "mysql" ]] && printf '3306' || printf '5432' )
DB_NAME=sandadmin
DB_USER=sandadmin
DB_PASSWORD=$(random_hex)
MYSQL_ROOT_PASSWORD=$(random_hex)
REDIS_PASSWORD=$(random_hex)
SAND_SESSION_KEY=$(random_hex)
SAND_CRYPTO_KEY=$(random_crypto_key)
JWT_ACCESS_SECRET_KEY=$(random_hex)
JWT_REFRESH_SECRET_KEY=$(random_hex)
EOF
  chmod 600 "$ENV_FILE"
fi

if [[ -f "$STATE_FILE" ]] && [[ "$(cat "$STATE_FILE")" != "$DB_TYPE" ]] && [[ "$RESET" -ne 1 ]]; then
  echo "FAIL 当前开发栈数据库是 $(cat "$STATE_FILE")，不能直接切到 $DB_TYPE。" >&2
  echo "请先执行 bash tools/dev-stack/down.sh，或确认可删数据后执行：bash tools/dev-stack/up.sh --db=$DB_TYPE --reset" >&2
  exit 1
fi

COMPOSE=(docker compose --project-name sandadmin-fullstack --env-file "$ENV_FILE" -f "$ROOT_DIR/deploy/compose.fullstack.yml")
COMPOSE_FILES_TEXT="--project-name sandadmin-fullstack -f deploy/compose.fullstack.yml"
if [[ "$DB_TYPE" == "mysql" ]]; then
  COMPOSE+=( -f "$ROOT_DIR/deploy/compose.fullstack.mysql.yml" )
  COMPOSE_FILES_TEXT="$COMPOSE_FILES_TEXT -f deploy/compose.fullstack.mysql.yml"
fi

compose_run() {
  "${COMPOSE[@]}" "$@"
}

print_failure_logs() {
  printf "\n---- 最近服务日志（用于定位） ----\n" >&2
  compose_run logs --tail=120 db redis app web >&2 || true
}

fail_step() {
  echo "FAIL $1" >&2
  print_failure_logs
  exit 1
}

wait_healthy() {
  local service=$1
  local timeout=${2:-120}
  local started=$(date +%s)
  while true; do
    local id
    id=$(compose_run ps -q "$service" 2>/dev/null || true)
    if [[ -n "$id" ]]; then
      local health
      health=$(docker inspect -f '{{if .State.Health}}{{.State.Health.Status}}{{else}}{{.State.Status}}{{end}}' "$id" 2>/dev/null || true)
      if [[ "$health" == "healthy" || "$health" == "running" ]]; then
        echo "PASS $service 已就绪"
        return 0
      fi
      if [[ "$health" == "unhealthy" || "$health" == "exited" || "$health" == "dead" ]]; then
        return 1
      fi
    fi
    if (( $(date +%s) - started > timeout )); then
      return 1
    fi
    sleep 2
  done
}

if [[ "$RESET" -eq 1 ]]; then
  echo "== 停止并清空本地开发栈数据卷 =="
  compose_run down -v --remove-orphans >/dev/null 2>&1 || true
fi

echo "== 构建真实全栈镜像（数据库：$DB_TYPE） =="
compose_run build app web || fail_step "镜像构建失败"

echo "== 启动数据库与 Redis =="
compose_run up -d db redis >/dev/null || fail_step "数据库或 Redis 启动失败"
wait_healthy db 180 || fail_step "数据库健康检查失败"
wait_healthy redis 60 || fail_step "Redis 健康检查失败"

echo "== 执行正式迁移 =="
if ! compose_run run --rm --no-deps app php bin/migrate.php up --recovery-point=fullstack-dev; then
  fail_step "正式迁移失败"
fi

echo "== 写入幂等中文演示数据 =="
if ! compose_run run --rm --no-deps app php /app/tools/dev-stack/seed-demo.php; then
  fail_step "演示数据初始化失败"
fi

echo "== 启动 Workerman 后端与零 Mock 前端 =="
compose_run up -d app web >/dev/null || fail_step "后端或前端启动失败"
wait_healthy app 180 || fail_step "Workerman 后端健康检查失败"
wait_healthy web 120 || fail_step "Vite 前端健康检查失败"

HTTP_PORT=$(grep '^HTTP_PORT=' "$ENV_FILE" | cut -d= -f2)
BACKEND_PORT=$(grep '^BACKEND_PORT=' "$ENV_FILE" | cut -d= -f2)
SITE_ORIGIN=$(grep '^SAND_SITE_ORIGIN=' "$ENV_FILE" | cut -d= -f2)

if command -v curl >/dev/null 2>&1; then
  curl -fsS "http://localhost:$BACKEND_PORT/health/live" >/dev/null || fail_step "后端存活探针失败"
  curl -fsS "http://localhost:$BACKEND_PORT/health/ready" >/dev/null || fail_step "后端就绪探针失败"
  curl -fsS "$SITE_ORIGIN/login" >/dev/null || fail_step "前端页面探针失败"
fi

printf '%s\n' "$DB_TYPE" > "$STATE_FILE"

DB_LABEL='PostgreSQL 15'
if [[ "$DB_TYPE" == "mysql" ]]; then
  DB_LABEL='MySQL 8.4'
fi

cat <<EOF

== 真实全栈已就绪 ==
前端地址：$SITE_ORIGIN
后端健康：http://localhost:$BACKEND_PORT/health/ready
数据库：$DB_LABEL（compose 服务名 db）
Redis：compose 服务名 redis
前端 Mock：已强制关闭（VITE_ENABLE_MOCKS=false）

演示账号（已真实落库）：
  超级管理员  admin     / SandDemo#2026
  运维管理员  opsadmin  / OpsDemo#2026
  只读审计员  auditor   / AuditDemo#2026

常用命令：
  重新灌数：bash tools/dev-stack/up.sh --db=$DB_TYPE
  清空重建：bash tools/dev-stack/up.sh --db=$DB_TYPE --reset
  手动清库灌数：docker compose --env-file $ENV_FILE $COMPOSE_FILES_TEXT run --rm --no-deps app php /app/tools/dev-stack/seed-demo.php --reset --env=local
  停止：bash tools/dev-stack/down.sh --db=$DB_TYPE
  停止并删数据卷：bash tools/dev-stack/down.sh --db=$DB_TYPE --volumes

如实提醒：PR #200 基线还没有真实登录/退出接口；以上账号已在库中，当前页面只能走开发一键进入。验收脚本会把这项作为已知缺口检查并写明，不会假装通过。
EOF
