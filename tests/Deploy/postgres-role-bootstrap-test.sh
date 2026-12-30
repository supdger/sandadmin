#!/usr/bin/env bash
# PostgreSQL Compose 角色收口受控运行测试：只在临时容器内验证，容器结束即删除。
# 覆盖 PostgreSQL 15/17 新装角色初始化、旧版“业务名即引导超级用户”数据卷升级、
# 以及业务最小权限角色执行真实迁移账本。
set -euo pipefail

cd "$(dirname "$0")/../.."
ROOT=$(pwd)
BOOTSTRAP="$ROOT/deploy/docker/bootstrap-pg-role.sh"
ADMIN_PASSWORD=gate_admin_pw
APP_PASSWORD=gate_app_pw
CURRENT_CONTAINER=""
CURRENT_LOG=""

cleanup() {
  if [ -n "$CURRENT_CONTAINER" ]; then
    docker rm -f "$CURRENT_CONTAINER" >/dev/null 2>&1 || true
    CURRENT_CONTAINER=""
  fi
  if [ -n "$CURRENT_LOG" ]; then
    rm -f "$CURRENT_LOG"
    CURRENT_LOG=""
  fi
}
trap cleanup EXIT

require_command() {
  if ! command -v "$1" >/dev/null 2>&1; then
    echo "FAIL 缺少命令：$1" >&2
    exit 1
  fi
}

require_command docker
require_command php
[ -f server/vendor/autoload.php ] || {
  echo "FAIL server/vendor 未安装，无法验证真实迁移执行器" >&2
  exit 1
}

run_bootstrap() {
  local image=$1
  docker run --rm \
    --network "container:$CURRENT_CONTAINER" \
    -v "$BOOTSTRAP:/usr/local/bin/sandadmin-bootstrap-pg-role:ro" \
    -e POSTGRES_DB=sandadmin \
    -e POSTGRES_PASSWORD="$ADMIN_PASSWORD" \
    -e POSTGRES_APP_PASSWORD="$APP_PASSWORD" \
    "$image" sh /usr/local/bin/sandadmin-bootstrap-pg-role >/dev/null
}

run_case() {
  local version=$1 mode=$2 initial_user=$3 image="postgres:${version}-alpine"
  local name="sandadmin-pg-role-${version}-${mode}-$$"
  echo "== PostgreSQL $version / $mode"

  CURRENT_CONTAINER="$name"
  docker run -d --name "$name" \
    -p 127.0.0.1::5432 \
    -e POSTGRES_DB=sandadmin \
    -e POSTGRES_USER="$initial_user" \
    -e POSTGRES_PASSWORD="$ADMIN_PASSWORD" \
    "$image" >/dev/null

  local ready=0 i
  for i in $(seq 1 45); do
    if docker exec "$name" pg_isready -h 127.0.0.1 -U "$initial_user" -d sandadmin >/dev/null 2>&1; then
      ready=1
      break
    fi
    sleep 1
  done
  [ "$ready" = "1" ] || {
    echo "FAIL PostgreSQL $version/$mode 容器未就绪" >&2
    exit 1
  }

  if [ "$mode" = "legacy" ]; then
    docker exec -i -e PGPASSWORD="$ADMIN_PASSWORD" "$name" \
      psql -U "$initial_user" -d sandadmin -v ON_ERROR_STOP=1 >/dev/null <<'SQL'
CREATE TABLE legacy_owned (id bigserial PRIMARY KEY);
CREATE SEQUENCE legacy_manual_seq;
SQL
  fi

  run_bootstrap "$image"
  # 重复运行必须幂等：升级重试不能再初始化、不能破坏已收敛角色。
  run_bootstrap "$image"

  local flags
  flags=$(docker exec -e PGPASSWORD="$ADMIN_PASSWORD" "$name" \
    psql -U sandadmin_admin -d postgres -Atc \
    "SELECT rolsuper::text || '|' || rolcreatedb::text || '|' || rolcreaterole::text || '|' || rolreplication::text || '|' || rolbypassrls::text FROM pg_roles WHERE rolname = 'sandadmin'")
  [ "$flags" = "false|false|false|false|false" ] || {
    echo "FAIL PostgreSQL $version/$mode 业务角色权限未收敛：$flags" >&2
    exit 1
  }

  if [ "$mode" = "legacy" ]; then
    local legacy_login owner_count
    legacy_login=$(docker exec -e PGPASSWORD="$ADMIN_PASSWORD" "$name" \
      psql -U sandadmin_admin -d postgres -Atc \
      "SELECT rolcanlogin::text FROM pg_roles WHERE rolname = 'sandadmin_bootstrap_legacy'")
    owner_count=$(docker exec -e PGPASSWORD="$ADMIN_PASSWORD" "$name" \
      psql -U sandadmin_admin -d sandadmin -Atc \
      "SELECT count(*) FROM pg_class c JOIN pg_roles r ON r.oid = c.relowner JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND c.relname IN ('legacy_owned', 'legacy_owned_id_seq', 'legacy_manual_seq') AND r.rolname = 'sandadmin'")
    [ "$legacy_login" = "false" ] || {
      echo "FAIL PostgreSQL $version/$mode 旧引导超级用户未禁用登录" >&2
      exit 1
    }
    [ "$owner_count" = "3" ] || {
      echo "FAIL PostgreSQL $version/$mode 旧业务对象所有权未迁移（$owner_count/3）" >&2
      exit 1
    }
  fi

  local mapping port recovery
  mapping=$(docker port "$name" 5432/tcp | head -n 1)
  port=${mapping##*:}
  recovery="role-test-pg${version}-${mode}-$(date -u +%Y%m%d%H%M%S)"
  CURRENT_LOG=$(mktemp)
  if ! (
    cd server
    APP_ENV=test php plugin/sandadmin/bin/migrate.php up \
      --dsn="pgsql://sandadmin:${APP_PASSWORD}@127.0.0.1:${port}/sandadmin" \
      --recovery-point="$recovery" >"$CURRENT_LOG" 2>&1
  ); then
    cat "$CURRENT_LOG" >&2
    echo "FAIL PostgreSQL $version/$mode 业务角色真实迁移失败" >&2
    exit 1
  fi
  if ! (
    cd server
    APP_ENV=test php plugin/sandadmin/bin/migrate.php status \
      --dsn="pgsql://sandadmin:${APP_PASSWORD}@127.0.0.1:${port}/sandadmin" >"$CURRENT_LOG" 2>&1
  ); then
    cat "$CURRENT_LOG" >&2
    echo "FAIL PostgreSQL $version/$mode 迁移状态不可读或存在开放意图" >&2
    exit 1
  fi
  if grep -q '待执行：' "$CURRENT_LOG"; then
    cat "$CURRENT_LOG" >&2
    echo "FAIL PostgreSQL $version/$mode 迁移后仍有待执行版本" >&2
    exit 1
  fi
  rm -f "$CURRENT_LOG"
  CURRENT_LOG=""

  docker rm -f "$name" >/dev/null
  CURRENT_CONTAINER=""
  echo "PASS PostgreSQL $version/$mode：rolsuper=false，真实迁移通过"
}

for version in 15 17; do
  run_case "$version" fresh sandadmin_admin
  run_case "$version" legacy sandadmin
done

echo "PASS PostgreSQL 15/17 角色初始化、存量升级接管与真实迁移验证全部通过"
