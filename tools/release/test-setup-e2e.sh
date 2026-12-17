#!/usr/bin/env bash
# 安装/升级/回滚真库演练：启动临时 PostgreSQL 15、MySQL 8.4、Redis 7.4，
# 同一套 PHPUnit E2E 在两库各跑一遍。重复执行会复用容器，测试自身重建 scratch 库。
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
PG_PORT="${PG_PORT:-55432}"
MYSQL_PORT="${MYSQL_PORT:-53306}"
REDIS_PORT="${REDIS_PORT:-56379}"
PG_CONTAINER=sandadmin-setup-e2e-pg
MYSQL_CONTAINER=sandadmin-setup-e2e-mysql
REDIS_CONTAINER=sandadmin-setup-e2e-redis

if ! docker ps --format '{{.Names}}' | grep -qx "$PG_CONTAINER"; then
    docker rm -f "$PG_CONTAINER" >/dev/null 2>&1 || true
    docker run -d --name "$PG_CONTAINER" \
        -e POSTGRES_PASSWORD=setuppass -e POSTGRES_DB=postgres \
        -p "$PG_PORT:5432" postgres:15 >/dev/null
fi
if ! docker ps --format '{{.Names}}' | grep -qx "$MYSQL_CONTAINER"; then
    docker rm -f "$MYSQL_CONTAINER" >/dev/null 2>&1 || true
    docker run -d --name "$MYSQL_CONTAINER" \
        -e MYSQL_ROOT_PASSWORD=setuppass -e MYSQL_DATABASE=sandadmin \
        -p "$MYSQL_PORT:3306" mysql:8.4 >/dev/null
fi
if ! docker ps --format '{{.Names}}' | grep -qx "$REDIS_CONTAINER"; then
    docker rm -f "$REDIS_CONTAINER" >/dev/null 2>&1 || true
    docker run -d --name "$REDIS_CONTAINER" \
        -p "$REDIS_PORT:6379" redis:7.4-alpine \
        redis-server --requirepass setupredispass >/dev/null
fi

echo "等待 PostgreSQL..."
for _ in $(seq 1 60); do
    if docker exec "$PG_CONTAINER" pg_isready -U postgres -d postgres >/dev/null 2>&1; then
        break
    fi
    sleep 1
done
docker exec "$PG_CONTAINER" pg_isready -U postgres -d postgres >/dev/null

echo "等待 MySQL..."
for _ in $(seq 1 90); do
    if docker exec "$MYSQL_CONTAINER" mysqladmin ping -uroot -psetuppass --silent >/dev/null 2>&1; then
        break
    fi
    sleep 1
done
docker exec "$MYSQL_CONTAINER" mysqladmin ping -uroot -psetuppass --silent >/dev/null

echo "等待 Redis..."
for _ in $(seq 1 30); do
    if docker exec "$REDIS_CONTAINER" redis-cli -a setupredispass --no-auth-warning ping 2>/dev/null | grep -q PONG; then
        break
    fi
    sleep 1
done

# PG 用非 superuser 的库 owner 跑，特意覆盖生产最常见的权限口径。
if ! docker exec "$PG_CONTAINER" psql -U postgres -d postgres -tAc "SELECT 1 FROM pg_roles WHERE rolname='setupowner'" | grep -q 1; then
    docker exec "$PG_CONTAINER" psql -U postgres -d postgres -c "CREATE ROLE setupowner LOGIN PASSWORD 'ownerpass' CREATEDB" >/dev/null
else
    docker exec "$PG_CONTAINER" psql -U postgres -d postgres -c "ALTER ROLE setupowner CREATEDB" >/dev/null
fi
if ! docker exec "$PG_CONTAINER" psql -U postgres -d postgres -tAc "SELECT 1 FROM pg_database WHERE datname='sandadmin_owner'" | grep -q 1; then
    docker exec "$PG_CONTAINER" psql -U postgres -d postgres -c "CREATE DATABASE sandadmin_owner OWNER setupowner" >/dev/null
fi

REDIS_URL="redis://:setupredispass@127.0.0.1:$REDIS_PORT/0"

echo "== PostgreSQL 15：空库安装 → 防重入 → 升级 → 回滚"
(
    cd "$ROOT/server"
    SAND_TEST_SETUP_DSN="pgsql://setupowner:ownerpass@127.0.0.1:$PG_PORT/sandadmin_owner" \
    SAND_TEST_SETUP_REDIS_URL="$REDIS_URL" \
    vendor/bin/phpunit tests/SetupE2E/InstallUpgradeReleaseTest.php --no-coverage
)

echo "== MySQL 8.4：空库安装 → 防重入 → 升级 → 回滚"
(
    cd "$ROOT/server"
    SAND_TEST_SETUP_DSN="mysql://root:setuppass@127.0.0.1:$MYSQL_PORT/sandadmin" \
    SAND_TEST_SETUP_REDIS_URL="$REDIS_URL" \
    vendor/bin/phpunit tests/SetupE2E/InstallUpgradeReleaseTest.php --no-coverage
)

echo "OK 双库安装/升级/回滚演练通过"
