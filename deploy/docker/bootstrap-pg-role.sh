#!/bin/sh
# PostgreSQL 角色收口：初始化超级用户只被这个一次性容器使用；
# 常驻业务角色固定为 sandadmin，强制 rolsuper=false，只给业务库和 public schema 所需权限。
# 兼容旧卷：旧部署的 sandadmin 可能还是超级用户；先借它创建独立管理角色，再把它降为业务角色。
set -eu

: "${POSTGRES_PASSWORD:?missing POSTGRES_PASSWORD}"
: "${POSTGRES_APP_PASSWORD:?missing POSTGRES_APP_PASSWORD}"

ADMIN_USER=sandadmin_admin
APP_USER=sandadmin
DB_NAME=${POSTGRES_DB:-sandadmin}
PGHOST=${PGHOST:-127.0.0.1}
PGPORT=${PGPORT:-5432}

psql_admin() {
  PGPASSWORD="$POSTGRES_PASSWORD" psql -h "$PGHOST" -p "$PGPORT" -U "$ADMIN_USER" -v ON_ERROR_STOP=1 "$@"
}

psql_legacy() {
  PGPASSWORD="$POSTGRES_PASSWORD" psql -h "$PGHOST" -p "$PGPORT" -U "$APP_USER" -v ON_ERROR_STOP=1 "$@"
}

legacy_bootstrap=0

echo "== 检查 PostgreSQL 初始化管理角色"
if ! psql_admin -d postgres -Atc 'SELECT 1' >/dev/null 2>&1; then
  echo "管理角色暂不可登录，检查是否存在旧版业务超级用户"
  if ! psql_legacy -d postgres -Atc 'SELECT rolsuper FROM pg_roles WHERE rolname = current_user' 2>/dev/null | grep -qx t; then
    echo "FAIL 既不能用过初始化管理角色登录，也不能用旧版业务超级用户登录；请核对 POSTGRES_PASSWORD 或先恢复备份。" >&2
    exit 1
  fi

  admin_exists=$(psql_legacy -d postgres -Atc "SELECT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = '$ADMIN_USER')")
  if [ "$admin_exists" != "t" ]; then
    echo "检测到旧版数据卷：创建独立初始化管理角色 ${ADMIN_USER}"
    psql_legacy -d postgres -v admin_password="$POSTGRES_PASSWORD" <<'SQL'
CREATE ROLE sandadmin_admin LOGIN SUPERUSER PASSWORD :'admin_password';
SQL
  fi

  legacy_bootstrap=0
  legacy_oid=$(psql_legacy -d postgres -Atc "SELECT oid FROM pg_roles WHERE rolname = '$APP_USER'")
  if [ "$legacy_oid" = "10" ]; then
    # PostgreSQL 不允许摘除“引导超级用户”（oid 10）的 SUPERUSER 属性。
    # 旧 Compose 卷恰恰把业务名 sandadmin 用成了这个角色，所以先改名封存，
    # 再重新创建同名但无特权的新业务角色，并把既有业务对象所有权转过去。
    echo "检测到旧版引导超级用户：封存并重建无特权业务角色"
    psql_admin -d postgres <<'SQL'
ALTER ROLE sandadmin RENAME TO sandadmin_bootstrap_legacy;
SQL
    legacy_bootstrap=1
  else
    psql_admin -d postgres -v app_password="$POSTGRES_APP_PASSWORD" <<'SQL'
ALTER ROLE sandadmin WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS PASSWORD :'app_password';
SQL
  fi
fi

if [ "$(psql_admin -d postgres -Atc 'SELECT rolsuper FROM pg_roles WHERE rolname = current_user')" != "t" ]; then
  echo "FAIL ${ADMIN_USER} 不是初始化超级用户，拒绝继续。" >&2
  exit 1
fi

echo "== 创建或修正业务角色 ${APP_USER}"
app_exists=$(psql_admin -d postgres -Atc "SELECT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = '$APP_USER')")
if [ "$app_exists" != "t" ]; then
  psql_admin -d postgres -v app_password="$POSTGRES_APP_PASSWORD" <<'SQL'
CREATE ROLE sandadmin LOGIN PASSWORD :'app_password';
SQL
fi

# 旧版数据卷里 sandadmin 往往就是建库超级用户；这里统一降级并轮换为独立业务口令。
psql_admin -d postgres -v app_password="$POSTGRES_APP_PASSWORD" <<'SQL'
ALTER ROLE sandadmin WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS PASSWORD :'app_password';
SQL

if [ "$legacy_bootstrap" = "1" ]; then
  echo "== 转移旧版业务对象所有权"
  psql_admin -d "$DB_NAME" <<'SQL'
DO $$
DECLARE
  object_row RECORD;
BEGIN
  FOR object_row IN
    SELECT c.relname, c.relkind, n.nspname
    FROM pg_class c
    JOIN pg_namespace n ON n.oid = c.relnamespace
    WHERE c.relowner = 'sandadmin_bootstrap_legacy'::regrole
      AND n.nspname <> 'information_schema'
      AND n.nspname NOT LIKE 'pg\_%'
      AND c.relkind IN ('r', 'p', 'S', 'v', 'm', 'f')
      AND NOT (
        c.relkind = 'S'
        AND EXISTS (
          SELECT 1
          FROM pg_depend dependency
          JOIN pg_class owner_table ON owner_table.oid = dependency.refobjid
          WHERE dependency.objid = c.oid
            AND owner_table.relkind IN ('r', 'p')
        )
      )
    ORDER BY CASE WHEN c.relkind IN ('r', 'p') THEN 0 ELSE 1 END, c.relname
  LOOP
    CASE object_row.relkind
      WHEN 'S' THEN
        EXECUTE format('ALTER SEQUENCE %I.%I OWNER TO sandadmin', object_row.nspname, object_row.relname);
      WHEN 'v' THEN
        EXECUTE format('ALTER VIEW %I.%I OWNER TO sandadmin', object_row.nspname, object_row.relname);
      WHEN 'm' THEN
        EXECUTE format('ALTER MATERIALIZED VIEW %I.%I OWNER TO sandadmin', object_row.nspname, object_row.relname);
      WHEN 'f' THEN
        EXECUTE format('ALTER FOREIGN TABLE %I.%I OWNER TO sandadmin', object_row.nspname, object_row.relname);
      ELSE
        EXECUTE format('ALTER TABLE %I.%I OWNER TO sandadmin', object_row.nspname, object_row.relname);
    END CASE;
  END LOOP;
END
$$;
ALTER ROLE sandadmin_bootstrap_legacy NOLOGIN;
SQL
fi

echo "== 收敛业务库权限"
psql_admin -d postgres -v db_name="$DB_NAME" <<'SQL'
ALTER DATABASE :"db_name" OWNER TO sandadmin_admin;
SQL
psql_admin -d "$DB_NAME" -v db_name="$DB_NAME" <<'SQL'
REVOKE ALL PRIVILEGES ON DATABASE :"db_name" FROM sandadmin;
GRANT CONNECT, TEMPORARY ON DATABASE :"db_name" TO sandadmin;
REVOKE ALL PRIVILEGES ON SCHEMA public FROM sandadmin;
GRANT USAGE, CREATE ON SCHEMA public TO sandadmin;
SQL

flags=$(psql_admin -d postgres -Atc "SELECT rolsuper::text || '|' || rolcreatedb::text || '|' || rolcreaterole::text || '|' || rolreplication::text || '|' || rolbypassrls::text FROM pg_roles WHERE rolname = '$APP_USER'")
if [ "$flags" != "false|false|false|false|false" ]; then
  echo "FAIL 业务角色仍持有危险权限：$flags" >&2
  exit 1
fi

echo "== 验证业务角色可执行迁移所需 DDL"
if ! PGPASSWORD="$POSTGRES_APP_PASSWORD" psql -h "$PGHOST" -p "$PGPORT" -U "$APP_USER" -d "$DB_NAME" -v ON_ERROR_STOP=1 >/dev/null 2>&1 <<'SQL'
BEGIN;
CREATE TABLE sandadmin_role_bootstrap_check (id integer PRIMARY KEY);
ALTER TABLE sandadmin_role_bootstrap_check ADD COLUMN bootstrap_ok boolean NOT NULL DEFAULT true;
ROLLBACK;
SQL
then
  echo "FAIL 业务角色不能登录或不能在 public schema 执行迁移所需 DDL。" >&2
  exit 1
fi

echo "PASS PostgreSQL 业务角色已收敛为最小权限（rolsuper=false）"
