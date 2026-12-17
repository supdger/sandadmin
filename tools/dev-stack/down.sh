#!/usr/bin/env bash
# 停止本地真实全栈；默认保留数据库卷，--volumes 才删除。

set -euo pipefail

ROOT_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
RUNTIME_DIR="$ROOT_DIR/tools/dev-stack/.runtime"
DB_TYPE=pgsql
DB_ARG_SET=0
DELETE_VOLUMES=0

for arg in "$@"; do
  case "$arg" in
    --db=pgsql|--db=postgresql|--db=postgres)
      DB_TYPE=pgsql
      DB_ARG_SET=1
      ;;
    --db=mysql)
      DB_TYPE=mysql
      DB_ARG_SET=1
      ;;
    --volumes|--reset)
      DELETE_VOLUMES=1
      ;;
    --help|-h)
      echo "用法：bash tools/dev-stack/down.sh [--db=pgsql|mysql] [--volumes]"
      exit 0
      ;;
    *)
      echo "未知参数：$arg" >&2
      exit 2
      ;;
  esac
done

if [[ "$DB_ARG_SET" -ne 1 && -f "$RUNTIME_DIR/current-db" ]]; then
  DB_TYPE=$(cat "$RUNTIME_DIR/current-db")
fi
ENV_FILE="$RUNTIME_DIR/fullstack-$DB_TYPE.env"
if [[ ! -f "$ENV_FILE" ]]; then
  mkdir -p "$RUNTIME_DIR"
  cat > "$ENV_FILE" <<'EOF'
COMPOSE_PROJECT_NAME=sandadmin-fullstack
HTTP_PORT=5173
BACKEND_PORT=8787
SAND_SITE_ORIGIN=http://localhost:5173
DB_TYPE=pgsql
DB_PORT=5432
DB_NAME=sandadmin
DB_USER=sandadmin
DB_PASSWORD=unused-for-down
MYSQL_ROOT_PASSWORD=unused-for-down
REDIS_PASSWORD=unused-for-down
SAND_SESSION_KEY=unused-for-down
SAND_CRYPTO_KEY=v1=dW51c2VkLWZvci1kb3duLWR1bW15LWtleS0wMDAwMA==
JWT_ACCESS_SECRET_KEY=unused-for-down
JWT_REFRESH_SECRET_KEY=unused-for-down
EOF
  chmod 600 "$ENV_FILE"
fi

COMPOSE=(docker compose --project-name sandadmin-fullstack --env-file "$ENV_FILE" -f "$ROOT_DIR/deploy/compose.fullstack.yml")
if [[ "$DB_TYPE" == "mysql" ]]; then
  COMPOSE+=( -f "$ROOT_DIR/deploy/compose.fullstack.mysql.yml" )
fi

if [[ "$DELETE_VOLUMES" -eq 1 ]]; then
  "${COMPOSE[@]}" down -v --remove-orphans
  rm -f "$RUNTIME_DIR/current-db"
  echo "PASS 开发栈已停止，数据卷已删除"
else
  "${COMPOSE[@]}" down --remove-orphans
  echo "PASS 开发栈已停止，数据卷已保留"
fi
